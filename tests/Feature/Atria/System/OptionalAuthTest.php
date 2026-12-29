<?php

declare(strict_types=1);

use Atria\Cli\Output;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Migrator;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\AuthManager;
use Atria\Modules\Auth\Contracts\PasswordHasher;
use Atria\Modules\Auth\Exceptions\AuthNotConfiguredException;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Middlewares\AuthMiddleware;
use Atria\Modules\Auth\Middlewares\GuestMiddleware;
use Atria\Modules\Auth\NativePasswordHasher;
use Atria\System\App;
use Atria\System\Config;
use Atria\System\Container;

/** @return array{int, string} Exit code and output. */
function optionalAuthCommand(string $configPath, string $command): array
{
    $stream = fopen('php://memory', 'w+');
    assert($stream !== false);
    $code = new App($configPath)->handleCommand(['atria', $command], new Output($stream, $stream, false));
    rewind($stream);

    return [$code, (string) stream_get_contents($stream)];
}

function optionalAuthContainer(string $configPath, string $entryPoint): Container
{
    $container = new Container();
    $config = new Config($configPath);

    if ($entryPoint === 'cli') {
        $config->configureCli($container);
    } else {
        $config->configureApp($container, new Router($container));
    }

    return $container;
}

beforeEach(function () {
    putenv('MERCURE_ENABLED=0');

    // The terminal fixture has no config/auth.php, so each test chooses its own.
    $this->root = sys_get_temp_dir() . '/atria-core_optional_auth_' . bin2hex(random_bytes(4));
    $this->configPath = $this->root . '/config';
    mkdir($this->configPath, 0o777, true);

    foreach (glob(dirname(__DIR__, 3) . '/Fixtures/terminal/config/*.php') ?: [] as $file) {
        file_put_contents(
            $this->configPath . '/' . basename($file),
            '<?php return require ' . var_export($file, true) . ';',
        );
    }

    $this->writeAuthConfig = fn(string $config): int|false
        => file_put_contents($this->configPath . '/auth.php', "<?php return {$config};");
});

afterEach(function () {
    putenv('MERCURE_ENABLED');

    array_map('unlink', glob($this->configPath . '/*') ?: []);
    rmdir($this->configPath);
    rmdir($this->root);
});

test('an application without config/auth.php starts without the auth services', function (string $entryPoint) {
    $container = optionalAuthContainer($this->configPath, $entryPoint);

    expect($container->has(AuthConfig::class))->toBeFalse()
        ->and($container->has(AuthManager::class))->toBeFalse();
})->with(['http', 'cli']);

test('without config/auth.php the auth middlewares explain why they do not work', function (string $middleware) {
    $container = optionalAuthContainer($this->configPath, 'http');

    expect(fn() => $container->make($middleware))
        ->toThrow(AuthNotConfiguredException::class, "{$middleware} needs the Auth module, but config/auth.php does not exist.");
})->with([AuthMiddleware::class, GuestMiddleware::class]);

test('config/auth.php turns auth on, with no secret and no required option', function (string $entryPoint) {
    ($this->writeAuthConfig)('[]');

    $container = optionalAuthContainer($this->configPath, $entryPoint);

    expect($container->make(AuthManager::class))->toBeInstanceOf(AuthManager::class)
        ->and($container->make(AuthMiddleware::class))->toBeInstanceOf(AuthMiddleware::class)
        ->and($container->make(GuestMiddleware::class))->toBeInstanceOf(GuestMiddleware::class);
})->with(['http', 'cli']);

test('passwords use the native hasher when the application registers none', function (string $entryPoint) {
    ($this->writeAuthConfig)('[]');

    $container = optionalAuthContainer($this->configPath, $entryPoint);

    expect($container->make(PasswordHasher::class))->toBeInstanceOf(NativePasswordHasher::class);
})->with(['http', 'cli']);

test('registering, entering and changing the password use the hasher the application registers', function () {
    ($this->writeAuthConfig)('[]');
    file_put_contents(
        $this->configPath . '/container.php',
        '<?php return ' . var_export([
            'singletons' => [PasswordHasher::class => ApplicationHasher::class],
            'bindings' => [],
        ], true) . ';',
    );
    $container = optionalAuthContainer($this->configPath, 'cli');
    $container->make(Migrator::class)->run();
    $auth = $container->make(AuthManager::class);
    $hasher = $container->make(PasswordHasher::class);
    $storedHash = static fn(): string => $container->make(QueryBuilder::class)
        ->select(['password_hash'])->from('users')->first()['password_hash'];

    $auth->register('Ana', 'ana@example.com', 'the old password');
    $oldHash = $storedHash();
    expect($oldHash)->toBe('app:' . hash('sha256', 'the old password'));

    $response = new Response();
    $auth->attempt(AuthFixture::request(), $response, 'ana@example.com', 'the old password');
    expect($hasher->checked)->toBe([$oldHash]);

    $request = AuthFixture::request(['login_token' => AuthFixture::token($response)]);
    $auth->changePassword($request, 'the old password', 'the new password');
    expect($hasher->checked)->toBe([$oldHash, $oldHash])
        ->and($storedHash())->toBe('app:' . hash('sha256', 'the new password'));

    expect(fn() => $auth->attempt(AuthFixture::request(), new Response(), 'bob@example.com', 'the new password'))
        ->toThrow(InvalidCredentialsException::class)
        ->and($hasher->checked)->toBe([$oldHash, $oldHash, 'app:unknown user']);
});

test('the auth migrations exist only with config/auth.php', function () {
    $status = fn(): string => optionalAuthCommand($this->configPath, 'migrate:status')[1];

    expect($status())->toContain('0001_create_authors')->not->toContain('create_logins_table');

    ($this->writeAuthConfig)('[]');

    expect($status())->toContain('0001_create_authors')->toContain('create_logins_table');
});

test('a 1.x config/auth.php stops the boot with the migration steps', function (string $entryPoint) {
    ($this->writeAuthConfig)("['driver' => 'off', 'redirect_guest_to' => '/login']");

    expect(fn() => optionalAuthContainer($this->configPath, $entryPoint))
        ->toThrow(InvalidArgumentException::class, 'config/auth.php has options from 1.x');
})->with(['http', 'cli']);

test('configuration errors are reported by the CLI instead of a PHP fatal error', function () {
    ($this->writeAuthConfig)("['secret' => 'old-secret']");

    [$code, $out] = optionalAuthCommand($this->configPath, 'list');

    expect($code)->toBe(1)
        ->and($out)->toContain('Could not load the application configuration: config/auth.php has options from 1.x')
        ->not->toContain('old-secret');
});
