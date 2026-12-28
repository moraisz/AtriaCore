<?php

declare(strict_types=1);

use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

const ATTEMPT_WINDOW = 900;

test('the sixth failure with the same email and IP is refused, even with the right password', function () {
    $auth = new AuthFixture(new CountingHasher());
    $userId = $auth->addUser();
    $auth->fail(5);

    expect($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class)
        ->and($auth->refusal()?->getStatusCode())->toBe(429)
        ->and($auth->refusal('ANA@example.com'))->toBeInstanceOf(TooManyAttemptsException::class)
        ->and($auth->userIdFor($auth->enter(ip: '192.0.2.2')))->toBe($userId);
});

test('above the limit the password is not checked', function () {
    $hasher = new CountingHasher();
    $auth = new AuthFixture($hasher);
    $auth->addUser();
    $auth->fail(5);

    $auth->refusal();

    expect($hasher->checks)->toBe(5);
});

test('an unknown email has the same limit as a known one', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->fail(5, 'nobody@example.com');

    expect($auth->refusal('nobody@example.com'))->toBeInstanceOf(TooManyAttemptsException::class);
});

test('50 failures with different emails refuse the IP until the window ends', function () {
    $auth = new AuthFixture(new CountingHasher());
    $userId = $auth->addUser();
    foreach (range(1, 50) as $number) {
        $auth->fail(1, "user{$number}@example.com");
    }

    expect($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class)
        ->and($auth->userIdFor($auth->enter(ip: '192.0.2.2')))->toBe($userId);

    $auth->now += ATTEMPT_WINDOW - 1;
    expect($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class);

    $auth->now += 1;
    expect($auth->userIdFor($auth->enter()))->toBe($userId);
});

test('the refusal says how long until the next attempt, and refused attempts do not extend it', function () {
    $auth = new AuthFixture(new CountingHasher());
    $userId = $auth->addUser();
    $auth->fail(1);
    $auth->now += 100;
    $auth->fail(4);

    expect($auth->refusal()?->retryAfter)->toBe(800);

    $auth->now += 799;
    expect($auth->refusal()?->retryAfter)->toBe(1);

    $auth->now += 1;
    $auth->fail(1);
    expect($auth->refusal()?->retryAfter)->toBe(100);

    $auth->now += 100;
    expect($auth->userIdFor($auth->enter()))->toBe($userId);
});

test('addresses of the same client share the limits', function (string $first, string $second, string $other) {
    $auth = new AuthFixture(new CountingHasher(), config: new AuthConfig(attemptsPerIp: 6));
    $userId = $auth->addUser();
    $auth->fail(5, ip: $first);

    expect($auth->refusal(ip: $second))->toBeInstanceOf(TooManyAttemptsException::class);

    // The email of the sixth failure is another one, so only the IP is over its limit
    $auth->fail(1, 'bob@example.com', $second);
    expect($auth->refusal('carol@example.com', $first))->toBeInstanceOf(TooManyAttemptsException::class)
        ->and($auth->userIdFor($auth->enter(ip: $other)))->toBe($userId);
})->with([
    'IPv6 in the same /64' => ['2001:db8:1:2::1', '2001:db8:1:2:ffff:ffff:ffff:ffff', '2001:db8:1:3::1'],
    'IPv6 with a zone' => ['fe80::1%eth0', 'fe80::2', 'fe80:0:0:1::1'],
    'IPv4-mapped IPv6 and its IPv4' => ['::ffff:192.0.2.1', '192.0.2.1', '::ffff:192.0.2.2'],
]);

test('entering clears the failures of the email and IP', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->addUser();
    $auth->fail(4);
    $auth->enter();

    $auth->fail(5);

    expect($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class);
});

test('entering neither counts for the IP nor clears its failures', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->addUser();
    foreach (range(1, 49) as $number) {
        $auth->fail(1, "user{$number}@example.com");
    }

    foreach (range(1, 3) as $ignored) {
        expect($auth->enter())->not->toBe('');
    }

    $auth->fail(1, 'user50@example.com');
    expect($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class);
});

test('the limits and the window are configurable', function () {
    $auth = new AuthFixture(new CountingHasher(), config: new AuthConfig(attemptsPerEmail: 2, attemptsPerIp: 3, attemptsWindow: 60));
    $auth->addUser();
    $auth->fail(2);

    expect($auth->refusal()?->retryAfter)->toBe(60);

    $auth->fail(1, 'bob@example.com');
    expect($auth->refusal('carol@example.com')?->retryAfter)->toBe(60);

    $auth->now += 60;
    expect($auth->enter())->not->toBe('');
});

test('the database stores only hashes of the email and the IP', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->fail(1, 'Ana@Example.com');

    $rows = $auth->query()->select(['*'])->from('login_attempts')->orderBy('id')->execute();

    expect($rows)->toHaveCount(2)
        ->and(implode(' ', array_merge(...array_map(array_values(...), $rows))))
        ->not->toContain('192.0.2.1')
        ->not->toMatch('/example/i')
        ->and(array_column($rows, 'key_hash'))->each->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_column($rows, 'key_hash'))->toContain(hash('sha256', '192.0.2.1'));
});

test('attempts outside the window are deleted by later ones', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->fail(3, 'bob@example.com');
    $auth->now += ATTEMPT_WINDOW;

    $auth->fail(1);

    expect($auth->query()->select(['id'])->from('login_attempts')->execute())->toHaveCount(2);
});

test('the message says how long to wait', function (int $seconds, string $message) {
    expect(new TooManyAttemptsException($seconds)->getMessage())->toBe($message);
})->with([
    [1, 'Too many attempts. Try again in 1 minute.'],
    [60, 'Too many attempts. Try again in 1 minute.'],
    [61, 'Too many attempts. Try again in 2 minutes.'],
    [900, 'Too many attempts. Try again in 15 minutes.'],
]);
