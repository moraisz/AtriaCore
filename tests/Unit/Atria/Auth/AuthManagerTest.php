<?php

declare(strict_types=1);

use Atria\Database\Exceptions\QueryException;
use Atria\Http\Response;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\Data\AuthenticatedPrincipal;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\PasswordWork;

const AUTH_MINUTE = 60;
const AUTH_DAY = 86400;

test('entering with the right password authenticates the next requests', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $response = new Response();

    $user = $auth->manager->attempt(AuthFixture::request(), $response, 'ana@example.com', 'secret');
    $request = AuthFixture::request(['login_token' => AuthFixture::token($response)]);

    expect($user)->toEqual(new AuthenticatedPrincipal($userId, 'ana@example.com', 'Ana'))
        ->and($auth->manager->authenticate($request))->toEqual($user);
});

test('the cookie lasts as long as the login can and is out of reach of scripts and other sites', function () {
    $auth = new AuthFixture();
    $auth->now = gmmktime(12, 0, 0, 1, 1, 2027);
    $auth->addUser();
    $response = new Response();

    $auth->manager->attempt(AuthFixture::request(), $response, 'ana@example.com', 'secret');

    expect($response->getCookies())->toHaveCount(1)
        ->and($response->getCookies()[0])
        ->toMatch('/^login_token=[0-9a-f]{64}; Expires=Sun, 31 Jan 2027 12:00:00 GMT; Path=\/; Secure; HttpOnly; SameSite=Lax$/');
});

test('the database stores only the hash of the token', function () {
    $auth = new AuthFixture();
    $auth->addUser();

    $token = $auth->enter();
    $row = $auth->query()->select(['*'])->from('logins')->first();

    expect($row['token_hash'] ?? null)->toBe(hash('sha256', $token))
        ->and($row)->not->toContain($token);
});

test('wrong credentials are refused without creating a login', function (string $email, string $password) {
    $auth = new AuthFixture();
    $auth->addUser();
    $response = new Response();

    expect(fn() => $auth->manager->attempt(AuthFixture::request(), $response, $email, $password))
        ->toThrow(InvalidCredentialsException::class, 'Invalid credentials.');
    expect($response->getCookies())->toBe([])
        ->and($auth->query()->select(['id'])->from('logins')->exists())->toBeFalse();
})->with([
    'wrong password' => ['ana@example.com', 'wrong'],
    'unknown email' => ['bob@example.com', 'secret'],
]);

test('a login that is not committed sends no cookie', function () {
    $auth = new AuthFixture();
    $auth->addUser();
    // A deferred foreign key is only checked by the COMMIT
    $auth->query()->statement('CREATE TABLE audit (login_id INTEGER REFERENCES users(id) DEFERRABLE INITIALLY DEFERRED)');
    $auth->query()->statement('CREATE TRIGGER audit AFTER INSERT ON logins BEGIN INSERT INTO audit VALUES (-1); END');
    $response = new Response();

    expect(fn() => $auth->manager->attempt(AuthFixture::request(), $response, 'ana@example.com', 'secret'))
        ->toThrow(QueryException::class)
        ->and($response->getCookies())->toBe([]);
});

test('a wrong password costs the same work for an unknown email and for an account up to the current bcrypt cost', function (?string $storedHash) {
    $auth = new AuthFixture();
    if ($storedHash !== null) {
        $auth->query()->insertInto('users', ['email', 'password_hash'])->values(['ana@example.com', $storedHash])->execute();
    }

    PasswordWork::$rounds = 0;

    expect(fn() => $auth->enter(password: 'wrong'))->toThrow(InvalidCredentialsException::class)
        ->and(PasswordWork::$rounds)->toBe(4096)
        // What new passwords cost
        ->and(password_get_info(password_hash('secret', PASSWORD_DEFAULT))['options'])->toBe(['cost' => 12]);
})->with([
    'unknown email' => [null],
    'cost 4' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4])],
    'cost 10' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 10])],
    'cost 10, written by another language' => [str_replace('$2y$', '$2b$', password_hash('secret', PASSWORD_BCRYPT, ['cost' => 10]))],
    'cost 12' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 12])],
]);

test('entering replaces a hash that does not have the current algorithm and cost', function (string $storedHash) {
    $auth = new AuthFixture();
    $auth->query()->insertInto('users', ['email', 'password_hash'])->values(['ana@example.com', $storedHash])->execute();

    $auth->enter();
    $hash = $auth->query()->select(['password_hash'])->from('users')->first()['password_hash'] ?? '';

    expect($hash)->toStartWith('$2y$12$')
        ->and($auth->enter())->not->toBe('');
})->with([
    'cheaper' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 4])],
    'costlier' => [password_hash('secret', PASSWORD_BCRYPT, ['cost' => 13])],
    // PHP can be compiled without Argon2
    ...(defined('PASSWORD_ARGON2ID') ? ['Argon2' => [password_hash('secret', PASSWORD_ARGON2ID)]] : []),
]);

test('the same cookie keeps working in parallel requests', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $token = $auth->enter();
    $auth->now += AUTH_DAY;

    expect([$auth->userIdFor($token), $auth->userIdFor($token), $auth->userIdFor($token)])
        ->toBe([$userId, $userId, $userId]);
});

test('each entry has its own token, and leaving ends only that login', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $phone = $auth->enter();
    $laptop = $auth->enter();
    $response = new Response();

    $auth->manager->logout(AuthFixture::request(['login_token' => $phone]), $response);

    expect($laptop)->not->toBe($phone)
        ->and($auth->userIdFor($phone))->toBeNull()
        ->and($auth->userIdFor($laptop))->toBe($userId)
        ->and($response->getCookies()[0])->toStartWith('login_token=; Expires=')
        ->and($response->getCookies()[0])->toContain('Secure; HttpOnly; SameSite=Lax');
});

test('the login of a deleted user is refused', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $token = $auth->enter();

    $auth->query()->deleteFrom('users')->where('id', '=', $userId)->execute();

    expect($auth->userIdFor($token))->toBeNull();
});

test('an unknown token is refused', function (string $token) {
    $auth = new AuthFixture();
    $auth->addUser();
    $auth->enter();

    expect($auth->userIdFor($token))->toBeNull();
})->with(['', 'forged', str_repeat('0', 64)]);

test('a login ends after 7 days without use', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $used = $auth->enter();
    $unused = $auth->enter();

    $auth->now += 7 * AUTH_DAY - 1;
    expect($auth->userIdFor($used))->toBe($userId);

    $auth->now += 1;
    expect($auth->userIdFor($unused))->toBeNull()
        ->and($auth->userIdFor($used))->toBe($userId);
});

test('a login in use ends after 30 days', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $token = $auth->enter();

    for ($day = 1; $day < 30; $day++) {
        $auth->now += AUTH_DAY;
        expect($auth->userIdFor($token))->toBe($userId);
    }

    $auth->now += AUTH_DAY - 1;
    expect($auth->userIdFor($token))->toBe($userId);

    $auth->now += 1;
    expect($auth->userIdFor($token))->toBeNull();
});

test('the last use is written at most once every 5 minutes', function () {
    $auth = new AuthFixture();
    $auth->addUser();
    $token = $auth->enter();
    $lastUse = function () use ($auth, $token): mixed {
        $auth->userIdFor($token);

        return $auth->query()->select(['last_used_at'])->from('logins')->first()['last_used_at'] ?? null;
    };
    $entered = $lastUse();

    $auth->now += 5 * AUTH_MINUTE - 1;
    expect($lastUse())->toBe($entered);

    $auth->now += 1;
    $updated = $lastUse();
    expect($updated)->toBe(gmdate('Y-m-d H:i:s', $auth->now));

    $auth->now += 5 * AUTH_MINUTE - 1;
    expect($lastUse())->toBe($updated);
});

test('the validity does not depend on the PHP time zone', function (string $entry, string $use) {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $default = date_default_timezone_get();

    try {
        date_default_timezone_set($entry);
        $token = $auth->enter();

        date_default_timezone_set($use);
        $auth->now += 7 * AUTH_DAY - 1;
        $other = $auth->enter();
        expect($auth->userIdFor($token))->toBe($userId);

        $auth->now += 7 * AUTH_DAY;
        expect($auth->userIdFor($token))->toBeNull()
            ->and($auth->userIdFor($other))->toBeNull();
    } finally {
        date_default_timezone_set($default);
    }
})->with([
    'to the west' => ['Pacific/Kiritimati', 'Pacific/Pago_Pago'],
    'to the east' => ['Pacific/Pago_Pago', 'Pacific/Kiritimati'],
]);

test('the login limits come from the configuration', function () {
    $auth = new AuthFixture(config: new AuthConfig(loginIdleSeconds: 3600, loginMaxSeconds: 5400));
    $auth->now = gmmktime(12, 0, 0, 1, 1, 2027);
    $userId = $auth->addUser();
    $response = new Response();
    $auth->manager->attempt(AuthFixture::request(), $response, 'ana@example.com', 'secret');
    $token = AuthFixture::token($response);

    expect($response->getCookies()[0])->toContain('Expires=Fri, 01 Jan 2027 13:30:00 GMT');

    $unused = $auth->enter();
    $auth->now += 3599;
    expect($auth->userIdFor($token))->toBe($userId);

    $auth->now += 1;
    expect($auth->userIdFor($unused))->toBeNull()
        ->and($auth->userIdFor($token))->toBe($userId);

    $auth->now += 1800;
    expect($auth->userIdFor($token))->toBeNull();
});

test('entering deletes the expired logins of that user only', function () {
    $auth = new AuthFixture();
    $ana = $auth->addUser();
    $bob = $auth->addUser('bob@example.com');
    $auth->enter();
    $auth->enter('bob@example.com');

    $auth->now += 7 * AUTH_DAY;
    $current = $auth->enter();
    $auth->enter();

    $owners = array_column($auth->query()->select(['user_id'])->from('logins')->orderBy('id')->execute(), 'user_id');
    expect(array_map(intval(...), $owners))->toBe([$bob, $ana, $ana])
        ->and($auth->userIdFor($current))->toBe($ana);
});

test('login creates a login for a user the application already verified', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $response = new Response();

    $auth->manager->login(new AuthenticatedPrincipal($userId, 'ana@example.com', 'Ana'), AuthFixture::request(), $response);

    expect($auth->userIdFor(AuthFixture::token($response)))->toBe($userId);
});
