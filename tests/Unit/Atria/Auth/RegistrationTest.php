<?php

declare(strict_types=1);

use Atria\Database\Exceptions\QueryException;
use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\Data\AuthenticatedPrincipal;

/** The message of the refusal, or null when the user was created. */
function registrationError(AuthFixture $auth, string $name, string $email, string $password): ?string
{
    try {
        $auth->manager->register($name, $email, $password);
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($auth->query()->select(['id'])->from('users')->where('email', '=', $email)->exists())->toBeFalse();

        return $e->getMessage();
    }

    return null;
}

test('a registered user can enter, and registering alone creates no login', function () {
    $auth = new AuthFixture();

    $user = $auth->manager->register('Ana', 'ana@example.com', 'twelve chars');

    expect($user)->toEqual(new AuthenticatedPrincipal(1, 'ana@example.com', 'Ana'))
        ->and($auth->query()->select(['id'])->from('logins')->exists())->toBeFalse()
        ->and($auth->userIdFor($auth->enter(password: 'twelve chars')))->toBe(1);
});

test('a password outside the limits is refused with the limit in the message', function (string $password, ?string $message) {
    expect(registrationError(new AuthFixture(), 'Ana', 'ana@example.com', $password))->toBe($message);
})->with([
    'empty' => ['', 'The password must have at least 12 characters.'],
    '11 characters' => ['elevenchars', 'The password must have at least 12 characters.'],
    '12 characters' => ['twelve chars', null],
    '72 bytes' => [str_repeat('a', 72), null],
    '73 bytes' => [str_repeat('a', 73), 'The password must have at most 72 bytes; accented letters and symbols take more than one.'],
    '37 accented letters' => [str_repeat('é', 37), 'The password must have at most 72 bytes; accented letters and symbols take more than one.'],
    'null byte' => ["twelve\0chars", 'The password must not have null characters.'],
]);

test('the minimum length is configurable', function () {
    $auth = new AuthFixture(config: new AuthConfig(passwordMinLength: 5));

    expect(registrationError($auth, 'Ana', 'ana@example.com', 'four'))->toBe('The password must have at least 5 characters.')
        ->and(registrationError($auth, 'Ana', 'ana@example.com', 'five5'))->toBeNull();
});

test('an accented letter counts as one character with mbstring and by its bytes without it', function (string $disabled, string $accepted) {
    // 11 characters in 12 bytes. Composer's autoload would bring a mbstring polyfill of the
    // development dependencies
    $process = proc_open([PHP_BINARY, '-d', "disable_functions={$disabled}", '-r', '
        spl_autoload_register(fn($class) => require "src/" . strtr(substr($class, 6), "\\\\", "/") . ".php");
        try {
            (new Atria\Modules\Auth\PasswordRule(12))->check("senhas são!");
            echo "accepted";
        } catch (Atria\Modules\Auth\Exceptions\InvalidPasswordException) {
            echo "refused";
        }
    '], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 4));
    assert(is_resource($process));
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    expect($output)->toBe($accepted);
})->with([
    'with mbstring' => ['', 'refused'],
    'without mbstring' => ['mb_strlen', 'accepted'],
]);

test('an email that is invalid or does not fit the column is refused', function (string $email, ?string $message) {
    expect(registrationError(new AuthFixture(), 'Ana', $email, 'twelve chars'))->toBe($message);
})->with([
    'empty' => ['', 'The email address is invalid.'],
    'without a domain' => ['ana', 'The email address is invalid.'],
    'with spaces around' => [' ana@example.com ', 'The email address is invalid.'],
    '100 characters' => [str_repeat('a', 40) . '@' . str_repeat('b', 55) . '.com', null],
    '101 characters' => [str_repeat('a', 40) . '@' . str_repeat('b', 56) . '.com', 'The email address must have at most 100 characters.'],
]);

test('a name that does not fit the column is refused', function (string $name, ?string $message) {
    expect(registrationError(new AuthFixture(), $name, 'ana@example.com', 'twelve chars'))->toBe($message);
})->with([
    '100 accented letters' => [str_repeat('é', 100), null],
    '101 characters' => [str_repeat('a', 101), 'The name must be valid text of at most 100 characters.'],
    'invalid UTF-8' => ["Ana\xFF", 'The name must be valid text of at most 100 characters.'],
    'null byte' => ["Ana\0", 'The name must be valid text of at most 100 characters.'],
]);

test('an email that already has an account is refused and the account stays as it was', function () {
    $auth = new AuthFixture();
    $auth->manager->register('Ana', 'ana@example.com', 'twelve chars');

    expect(fn() => $auth->manager->register('Eve', 'ana@example.com', 'another password'))
        ->toThrow(HttpException::class, 'This email address already has an account.')
        ->and($auth->query()->select(['name'])->from('users')->execute())->toBe([['name' => 'Ana']])
        ->and($auth->enter(password: 'twelve chars'))->not->toBe('');
});

test('a database error other than the repeated email is not reported as one', function () {
    $auth = new AuthFixture();
    $auth->query()->statement(
        "CREATE TRIGGER refuse BEFORE INSERT ON users BEGIN SELECT RAISE(ABORT, 'refused'); END",
    );

    expect(fn() => $auth->manager->register('Ana', 'ana@example.com', 'twelve chars'))
        ->toThrow(QueryException::class);
});
