<?php

declare(strict_types=1);

use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Session;
use Atria\System\Container;
use Atria\System\CoreServices;

test('a default is registered only when the application registered nothing', function () {
    $empty = new Container();
    CoreServices::registerDefault($empty, ExceptionHandler::class, HttpExceptionHandler::class);

    $configured = new Container();
    $configured->singleton(ExceptionHandler::class, stdClass::class);
    CoreServices::registerDefault($configured, ExceptionHandler::class, HttpExceptionHandler::class);

    expect($empty->make(ExceptionHandler::class))->toBeInstanceOf(HttpExceptionHandler::class)
        ->and($configured->make(ExceptionHandler::class))->toBeInstanceOf(stdClass::class);
});

test('a service that the application cannot replace has no default', function () {
    $container = new Container();

    expect(fn() => CoreServices::registerDefault($container, Session::class, Session::class))
        ->toThrow(LogicException::class, Session::class)
        ->and($container->has(Session::class))->toBeFalse();
});
