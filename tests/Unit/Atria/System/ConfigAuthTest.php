<?php

declare(strict_types=1);

use Atria\Cli\CommandRunner;
use Atria\Http\Session;
use Atria\Modules\Mercure\MercureConfig;
use Atria\Modules\Mercure\MercureManager;
use Atria\Modules\Mercure\MercurePublisher;
use Atria\Modules\Vite\ViteConfig;
use Atria\Modules\Vite\ViteManager;
use Atria\Modules\View\ViewConfig;
use Atria\Modules\View\ViewManager;
use Atria\System\Config;
use Atria\System\Container;
use Atria\Http\Router;

function atriaConfigPath(): string
{
    return dirname(__DIR__, 3) . '/Fixtures/config';
}

beforeEach(function () {
    putenv('DB_CONNECTION=pgsql');
    putenv('MERCURE_ENABLED=1');
    putenv('MERCURE_SUBSCRIBER_JWT_KEY=test-mercure-secret');
});

afterEach(function () {
    putenv('DB_CONNECTION');
    putenv('MERCURE_ENABLED');
    putenv('MERCURE_SUBSCRIBER_JWT_KEY');
});

test('configureCli registers typed Mercure services', function () {
    $container = new Container();
    $config = new Config(atriaConfigPath());

    $config->configureCli($container);

    expect($container->has(MercureConfig::class))->toBeTrue();
    expect($container->has(MercureManager::class))->toBeTrue();
    expect($container->has(MercurePublisher::class))->toBeTrue();
    expect($container->make(MercureConfig::class))->toBeInstanceOf(MercureConfig::class);
    expect($container->make(MercureManager::class))->toBeInstanceOf(MercureManager::class);
    expect($container->make(MercurePublisher::class))->toBeInstanceOf(MercurePublisher::class);
});

test('configureApp refuses a weak Mercure subscriber key only when Mercure is enabled', function () {
    $configure = function (): void {
        $container = new Container();
        new Config(atriaConfigPath())->configureApp($container, new Router($container));
    };

    putenv('MERCURE_SUBSCRIBER_JWT_KEY=CHANGE-ME-MERCURE-SUBSCRIBE');
    expect($configure)->toThrow(RuntimeException::class, 'atria key:generate');

    putenv('MERCURE_ENABLED=0');
    expect($configure)->not->toThrow(RuntimeException::class);
});

test('configureCli runs with a weak Mercure subscriber key, so key:generate can replace it', function () {
    putenv('MERCURE_SUBSCRIBER_JWT_KEY=');
    $container = new Container();

    new Config(atriaConfigPath())->configureCli($container);

    expect($container->has(CommandRunner::class))->toBeTrue();
});

test('configureCli registers typed session, view, and Vite services', function () {
    $container = new Container();
    new Config(atriaConfigPath())->configureCli($container);

    expect($container->make(Session::class))->toBeInstanceOf(Session::class)
        ->and($container->make(ViewConfig::class))->toBeInstanceOf(ViewConfig::class)
        ->and($container->make(ViewConfig::class)->viewsPath)->toBe(atriaConfigPath() . '/../views')
        ->and($container->make(ViewManager::class))->toBeInstanceOf(ViewManager::class)
        ->and($container->make(ViteConfig::class))->toBeInstanceOf(ViteConfig::class)
        ->and($container->make(ViteConfig::class)->basePath)->toBe('/build/')
        ->and($container->make(ViteManager::class))->toBeInstanceOf(ViteManager::class);
});
