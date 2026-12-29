<?php

declare(strict_types=1);

use Atria\System\Container;
use Atria\Cli\Argument;
use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Commands\KeyGenerateCommand;
use Atria\Cli\Commands\ListCommand;
use Atria\Cli\Definition;
use Atria\Cli\Input;
use Atria\Cli\Option;
use Atria\Cli\Output;
use Atria\Cli\CommandRunner;

final class GreetCommand extends Command
{
    public static function name(): string
    {
        return 'demo:greet';
    }

    public static function description(): string
    {
        return 'Greets someone';
    }

    public static function definition(): Definition
    {
        return new Definition(
            [new Argument('who', 'Who to greet', required: true)],
            [new Option('shout', 'Use capital letters', 's')],
        );
    }

    public function handle(Input $input, Output $output): int
    {
        $text = 'Hello, ' . $input->argument('who');
        $output->line($input->hasOption('shout') ? strtoupper($text) : $text);

        return self::SUCCESS;
    }
}

final class FailingCommand extends Command
{
    public static function name(): string
    {
        return 'demo:fail';
    }

    public static function description(): string
    {
        return 'Always fails';
    }

    public function handle(Input $input, Output $output): int
    {
        throw new RuntimeException('Something broke');
    }
}

/**
 * Runs `atria ...` against an isolated CommandRunner and returns [exit code, stdout, stderr].
 *
 * @param list<string> $args
 * @param list<class-string<Command>> $extra
 * @return array{int, string, string}
 */
function runTerminal(array $args, array $extra = []): array
{
    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');
    $stdin = fopen('php://memory', 'r');
    assert($stdout !== false && $stderr !== false && $stdin !== false);

    $container = new Container();
    $terminal = new CommandRunner(
        $container,
        [ListCommand::class, KeyGenerateCommand::class, GreetCommand::class, FailingCommand::class, ...$extra],
        new Output($stdout, $stderr, false),
        $stdin,
    );
    $container->singleton(CommandRunner::class, static fn(): CommandRunner => $terminal);

    $code = $terminal->run(['atria', ...$args]);

    rewind($stdout);
    rewind($stderr);

    return [$code, (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
}

test('without a command it lists every command, grouped by prefix', function () {
    [$code, $out] = runTerminal([]);

    expect($code)->toBe(0)
        ->and($out)->toContain('Available commands:')
        ->and($out)->toContain(' demo')
        ->and($out)->toContain('demo:greet')
        ->and($out)->toContain('Greets someone')
        ->and($out)->toContain('key:generate');
});

test('runs a command with arguments and options', function () {
    expect(runTerminal(['demo:greet', 'Ana'])[1])->toBe("Hello, Ana\n")
        ->and(runTerminal(['demo:greet', '--shout', 'Ana'])[1])->toBe("HELLO, ANA\n");
});

test('--help shows usage, arguments and options without running the command', function () {
    [$code, $out] = runTerminal(['demo:greet', '--help']);

    expect($code)->toBe(0)
        ->and($out)->toContain('atria demo:greet [options] <who>')
        ->and($out)->toContain('Who to greet')
        ->and($out)->toContain('-s, --shout')
        ->and($out)->toContain('-n, --no-interaction')
        ->and($out)->not->toContain('Hello');
});

test('usage errors exit with code 2 and show the usage', function () {
    [$code, $out, $err] = runTerminal(['demo:greet']);

    expect($code)->toBe(2)
        ->and($err)->toContain('Missing required argument "who".')
        ->and($out)->toContain('Usage: demo:greet [options] <who>');
});

test('unknown commands suggest the closest one, including old space-separated names', function () {
    [$code, $out, $err] = runTerminal(['demo:gret', 'Ana']);
    [, $oldOut] = runTerminal(['demo', 'greet']);

    expect($code)->toBe(2)
        ->and($err)->toContain('Command "demo:gret" is not defined.')
        ->and($out)->toContain('Did you mean "demo:greet"?')
        ->and($oldOut)->toContain('Did you mean "demo:greet"?');
});

test('exceptions become a message and exit code 1, with details only in verbose mode', function () {
    [$code, $out, $err] = runTerminal(['demo:fail']);
    [, $verboseOut] = runTerminal(['demo:fail', '-v']);

    expect($code)->toBe(1)
        ->and($err)->toContain('Something broke')
        ->and($out)->toContain('Run again with -v for details.')
        ->and($verboseOut)->toContain('RuntimeException in ');
});

test('key:generate prints only a 32-byte base64 key', function () {
    [$code, $out] = runTerminal(['key:generate']);

    expect($code)->toBe(0)
        ->and(strlen((string) base64_decode(trim($out), true)))->toBe(32)
        ->and(substr_count($out, "\n"))->toBe(1);
});

test('key:generate names the Mercure keys it is for', function () {
    [, $out] = runTerminal(['key:generate', '--help']);

    expect($out)->toContain('MERCURE_')
        ->not->toContain('APP_KEY');
});

test('only Command subclasses can be registered', function () {
    expect(fn() => new CommandRunner(new Container(), [stdClass::class]))->toThrow(InvalidArgumentException::class);
});
