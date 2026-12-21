<?php

declare(strict_types=1);

use Atria\Cli\Signals;

test('the first Ctrl+C marks the run as interrupted', function () {
    $notified = 0;
    $signals = new Signals(function () use (&$notified): void {
        $notified++;
    });
    $signals->listen();

    try {
        posix_kill(getmypid(), SIGINT);

        expect($signals->interrupted())->toBeTrue()
            ->and($notified)->toBe(1);
    } finally {
        $signals->restore();
    }
});

test('a second Ctrl+C exits with code 130', function () {
    $exitCode = null;
    $signals = new Signals(exit: function (int $code) use (&$exitCode): never {
        $exitCode = $code;
        throw new RuntimeException('exited');
    });
    $signals->listen();

    try {
        posix_kill(getmypid(), SIGINT);
        posix_kill(getmypid(), SIGINT);
    } catch (RuntimeException) {
        // The injected exit stops the handler like exit() would.
    } finally {
        $signals->restore();
    }

    expect($exitCode)->toBe(130);
});

test('without listening nothing is intercepted', function () {
    expect(new Signals()->interrupted())->toBeFalse();
});
