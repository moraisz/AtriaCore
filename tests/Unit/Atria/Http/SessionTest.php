<?php

declare(strict_types=1);

use Atria\Http\Session;

beforeEach(function () {
    // Session ini settings cannot change while a session left by another test is open.
    new Session()->close();

    $this->originalIni = [
        'session.save_path' => (string) ini_get('session.save_path'),
        'session.use_cookies' => (string) ini_get('session.use_cookies'),
        'session.use_strict_mode' => (string) ini_get('session.use_strict_mode'),
        'session.cookie_httponly' => (string) ini_get('session.cookie_httponly'),
        'session.cookie_secure' => (string) ini_get('session.cookie_secure'),
        'session.cookie_samesite' => (string) ini_get('session.cookie_samesite'),
    ];
    $this->originalServer = $_SERVER;
    // PHP's own defaults, as without a php.ini
    ini_set('session.use_strict_mode', '0');
    ini_set('session.cookie_httponly', '0');
    ini_set('session.cookie_secure', '0');
    ini_set('session.cookie_samesite', '');
    $this->savePath = sys_get_temp_dir() . '/atria-session-' . bin2hex(random_bytes(4));
    mkdir($this->savePath);
    ini_set('session.save_path', $this->savePath);
    ini_set('session.use_cookies', '1');
    $_COOKIE = [];
    new Session()->close();
});

afterEach(function () {
    new Session()->close();
    $_COOKIE = [];
    session_id('');
    $_SERVER = $this->originalServer;

    foreach ($this->originalIni as $key => $value) {
        ini_set($key, $value);
    }

    foreach (glob($this->savePath . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->savePath);
});

/**
 * Stores the values in a new session, closes it and sends its cookie, like a
 * returning visitor.
 *
 * @param array<string, mixed> $values
 */
function returningVisitor(array $values): string
{
    $session = new Session();
    foreach ($values as $key => $value) {
        $session->put($key, $value);
    }

    $id = session_id();
    $session->close();

    $_COOKIE[session_name()] = $id;
    session_id($id);

    return $id;
}

/**
 * @return list<string>
 */
function sessionFiles(string $savePath): array
{
    return glob($savePath . '/sess_*') ?: [];
}

test('reads without a session cookie never start a session', function () {
    $session = new Session();

    expect($session->get('user', 'guest'))->toBe('guest')
        ->and($session->pull('error'))->toBeNull()
        ->and($session->isStarted())->toBeFalse();

    $session->close();

    expect(sessionFiles($this->savePath))->toBe([]);
});

test('writes start a session even without a cookie', function () {
    $session = new Session();
    $session->put('user', 'ana');

    expect($session->isStarted())->toBeTrue()
        ->and($session->get('user'))->toBe('ana');
});

test('reads of an existing session release its lock right away', function () {
    returningVisitor(['user' => 'ana']);
    $session = new Session();

    expect($session->get('user'))->toBe('ana')
        ->and($session->isStarted())->toBeFalse();
});

test('a write after a read reopens the session and keeps stored values', function () {
    returningVisitor(['user' => 'ana', 'theme' => 'dark']);
    $session = new Session();

    $session->get('user');
    $session->put('theme', 'light');
    $session->close();

    returningVisitor([]);
    $reader = new Session();

    expect($reader->get('user'))->toBe('ana')
        ->and($reader->get('theme'))->toBe('light');
});

test('pull only locks the session when the key exists', function () {
    returningVisitor(['error' => 'Invalid credentials']);
    $session = new Session();

    expect($session->pull('missing', 'none'))->toBe('none')
        ->and($session->isStarted())->toBeFalse()
        ->and($session->pull('error'))->toBe('Invalid credentials')
        ->and($session->isStarted())->toBeTrue();

    $session->close();
    returningVisitor([]);

    expect(new Session()->get('error'))->toBeNull();
});

test('close forgets data loaded read-only', function () {
    returningVisitor(['user' => 'ana']);
    $session = new Session();
    $session->get('user');

    $session->close();
    $_COOKIE = [];

    expect($session->get('user'))->toBeNull()
        ->and($_SESSION)->toBe([]);
});

test('without cookie-based sessions a read uses the id set elsewhere', function () {
    $id = returningVisitor(['user' => 'ana']);
    $_COOKIE = [];
    ini_set('session.use_cookies', '0');
    session_id($id);

    expect(new Session()->get('user'))->toBe('ana');
});

test('without a php.ini the session cookie is HttpOnly and SameSite=Lax', function () {
    new Session()->put('user', 'ana');

    expect(session_get_cookie_params())->toMatchArray(['httponly' => true, 'samesite' => 'Lax', 'secure' => false]);
});

test('the session cookie is Secure only in the requests that arrive over HTTPS', function () {
    // The same process answers all of them, as a worker does.
    foreach (['on' => true, 'off' => false] as $https => $secure) {
        $_SERVER['HTTPS'] = $https;
        $session = new Session();
        $session->put('user', 'ana');

        expect(session_get_cookie_params()['secure'])->toBe($secure);
        $session->close();
    }
});

test('a stricter php.ini is respected', function () {
    ini_set('session.cookie_secure', '1');
    ini_set('session.cookie_samesite', 'Strict');

    new Session()->put('user', 'ana');

    expect(session_get_cookie_params())->toMatchArray(['httponly' => true, 'samesite' => 'Strict', 'secure' => true]);
});

test('a session id that the server did not create is not accepted', function () {
    $id = str_repeat('a', 32);
    $_COOKIE[session_name()] = $id;
    session_id($id);

    new Session()->put('user', 'ana');

    expect(session_id())->not->toBe($id)
        ->and(sessionFiles($this->savePath))->toHaveCount(1);
});

test('reads with the cookie of a missing session create no session', function (string $id) {
    $_COOKIE[session_name()] = $id;
    session_id('');
    $session = new Session();

    expect($session->get('user', 'guest'))->toBe('guest')
        ->and($session->pull('error'))->toBeNull()
        ->and(session_id())->toBe('')
        ->and(sessionFiles($this->savePath))->toBe([]);
})->with(['expired' => str_repeat('a', 32), 'invalid' => '../../etc/passwd']);

test('reads find sessions stored in nested directories', function () {
    foreach (str_split('0123456789abcdefghijklmnopqrstuvwxyz') as $directory) {
        mkdir($this->savePath . '/' . $directory);
    }
    ini_set('session.save_path', '1;0600;' . $this->savePath);

    returningVisitor(['user' => 'ana']);

    expect(new Session()->get('user'))->toBe('ana');

    foreach (glob($this->savePath . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
        array_map(unlink(...), glob($directory . '/*') ?: []);
        rmdir($directory);
    }
});
