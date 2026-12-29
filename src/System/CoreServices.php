<?php

declare(strict_types=1);

namespace Atria\System;

use Atria\Async\EventLoop;
use Atria\Cli\Commands\TlsTrustCommand;
use Atria\Cli\CommandRunner;
use Atria\Cli\Output;
use Atria\Database\Contracts\DatabaseConnection;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Migrator;
use Atria\Database\Schema\Schema;
use Atria\Http\Client\HttpClient;
use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\EarlyHints;
use Atria\Http\Session;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\AuthManager;
use Atria\Modules\Auth\Contracts\PasswordHasher;
use Atria\Modules\Auth\Middlewares\AuthMiddleware;
use Atria\Modules\Auth\Middlewares\GuestMiddleware;
use Atria\Modules\Mercure\MercureConfig;
use Atria\Modules\Mercure\MercureManager;
use Atria\Modules\Mercure\MercurePublisher;
use Atria\Modules\View\ViewConfig;
use Atria\Modules\View\ViewManager;
use Atria\Modules\Vite\ViteConfig;
use Atria\Modules\Vite\ViteManager;
use Atria\System\Contracts\WorkerRuntime;

/**
 * What the application may register in config/container.php over the Core.
 *
 * @internal Used by Config.
 */
final class CoreServices
{
    /** The Core registers its own with registerDefault(), only when the application did not. */
    private const REPLACEABLE = [
        ExceptionHandler::class,
        PasswordHasher::class,
        DatabaseConnection::class,
        QueryBuilder::class,
    ];

    /**
     * Every other service that App or Config registers, including those of modules and
     * entry points that are not active, so a module turned on later replaces nothing.
     */
    private const FIXED = [
        AuthConfig::class,
        AuthManager::class,
        AuthMiddleware::class,
        CommandRunner::class,
        Config::class,
        Container::class,
        EarlyHints::class,
        EventLoop::class,
        GuestMiddleware::class,
        HttpClient::class,
        MercureConfig::class,
        MercureManager::class,
        MercurePublisher::class,
        Migrator::class,
        Output::class,
        Schema::class,
        Session::class,
        TlsTrustCommand::class,
        ViewConfig::class,
        ViewManager::class,
        ViteConfig::class,
        ViteManager::class,
        WorkerRuntime::class,
    ];

    /**
     * Registers the Core's implementation of a replaceable contract, unless the application
     * registered its own.
     *
     * @param class-string $contract
     * @param bool $shared Whether every resolution returns the same instance.
     * @throws \LogicException When the contract is not replaceable.
     */
    public static function registerDefault(
        Container $container,
        string $contract,
        callable|string $default,
        bool $shared = false,
    ): void {
        if (!in_array($contract, self::REPLACEABLE, true)) {
            throw new \LogicException("{$contract} is not one of the contracts that the application can replace.");
        }

        if ($container->has($contract)) {
            return;
        }

        if ($shared) {
            $container->singleton($contract, $default);
        } else {
            $container->bind($contract, $default);
        }
    }

    /**
     * Refuses a service of config/container.php that belongs to the Core and has no replacement.
     *
     * @throws \InvalidArgumentException When the application cannot register the service.
     */
    public static function assertReplaceable(string $service): void
    {
        if (in_array($service, self::FIXED, true)) {
            throw new \InvalidArgumentException(
                "config/container.php cannot register {$service}, which belongs to the Core. "
                . 'The application can replace only these contracts: ' . implode(', ', self::REPLACEABLE) . '.',
            );
        }
    }
}
