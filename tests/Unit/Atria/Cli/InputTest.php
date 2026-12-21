<?php

declare(strict_types=1);

use Atria\Cli\Argument;
use Atria\Cli\Definition;
use Atria\Cli\Exceptions\InvalidInputException;
use Atria\Cli\Input;
use Atria\Cli\Option;

function inputDefinition(): Definition
{
    return new Definition(
        [new Argument('name', required: true), new Argument('path', default: 'app')],
        [
            new Option('force', shortcut: 'f'),
            new Option('quiet', shortcut: 'q'),
            new Option('steps', shortcut: 's', acceptsValue: true, default: '1'),
        ],
    );
}

test('parses arguments, flags and option values in every form', function (array $tokens, array $expected) {
    $input = Input::parse(inputDefinition(), $tokens);

    expect([
        'name' => $input->argument('name'),
        'path' => $input->argument('path'),
        'force' => $input->option('force'),
        'quiet' => $input->option('quiet'),
        'steps' => $input->option('steps'),
    ])->toBe($expected);
})->with([
    'defaults' => [['users'], ['name' => 'users', 'path' => 'app', 'force' => false, 'quiet' => false, 'steps' => '1']],
    'long flag and inline value' => [['users', '--force', '--steps=3'], ['name' => 'users', 'path' => 'app', 'force' => true, 'quiet' => false, 'steps' => '3']],
    'value as next token' => [['--steps', '4', 'users', 'src'], ['name' => 'users', 'path' => 'src', 'force' => false, 'quiet' => false, 'steps' => '4']],
    'grouped short flags' => [['-fq', 'users'], ['name' => 'users', 'path' => 'app', 'force' => true, 'quiet' => true, 'steps' => '1']],
    'short value attached' => [['-s5', 'users'], ['name' => 'users', 'path' => 'app', 'force' => false, 'quiet' => false, 'steps' => '5']],
    'short value as next token' => [['-s', '6', 'users'], ['name' => 'users', 'path' => 'app', 'force' => false, 'quiet' => false, 'steps' => '6']],
    'double dash ends options' => [['--', '--force'], ['name' => '--force', 'path' => 'app', 'force' => false, 'quiet' => false, 'steps' => '1']],
]);

test('hasOption tells given flags apart from defaults', function () {
    $input = Input::parse(inputDefinition(), ['users', '--force']);

    expect($input->hasOption('force'))->toBeTrue()
        ->and($input->hasOption('quiet'))->toBeFalse()
        ->and($input->hasOption('steps'))->toBeTrue();
});

test('rejects input that does not match the definition', function (array $tokens, string $message) {
    expect(fn() => Input::parse(inputDefinition(), $tokens))->toThrow(InvalidInputException::class, $message);
})->with([
    'unknown long option' => [['users', '--nope'], 'The "--nope" option does not exist.'],
    'unknown short option' => [['users', '-x'], 'The "-x" option does not exist.'],
    'flag with a value' => [['users', '--force=yes'], 'does not accept a value'],
    'missing value' => [['users', '--steps'], 'requires a value'],
    'missing argument' => [[], 'Missing required argument "name".'],
    'too many arguments' => [['a', 'b', 'c'], 'Too many arguments, unexpected "c".'],
]);

test('a required argument cannot follow an optional one', function () {
    expect(fn() => new Definition([new Argument('a'), new Argument('b', required: true)]))
        ->toThrow(LogicException::class);
});

test('usage lists options and arguments', function () {
    expect(inputDefinition()->usage('make:thing'))->toBe('make:thing [options] <name> [<path>]');
});
