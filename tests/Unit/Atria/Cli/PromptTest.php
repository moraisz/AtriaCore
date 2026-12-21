<?php

declare(strict_types=1);

use Atria\Cli\Output;
use Atria\Cli\Prompt;

function promptOutput(): Output
{
    $stream = fopen('php://memory', 'w+');
    assert($stream !== false);

    return new Output($stream, $stream, false);
}

/**
 * @param list<string|false> $answers
 */
function scriptedPrompt(array $answers, bool $interactive = true): Prompt
{
    return new Prompt(promptOutput(), $interactive, function () use (&$answers): string|false {
        return array_shift($answers) ?? false;
    });
}

test('confirm reads yes and no answers', function (string $answer, bool $expected) {
    expect(scriptedPrompt([$answer])->confirm('Continue?'))->toBe($expected);
})->with([
    ['y', true],
    ['YES', true],
    ['sim', true],
    ['n', false],
    ['no', false],
]);

test('an empty answer or end of input takes the default', function () {
    expect(scriptedPrompt([''])->confirm('Continue?', true))->toBeTrue()
        ->and(scriptedPrompt([false])->confirm('Continue?', true))->toBeTrue()
        ->and(scriptedPrompt([''])->confirm('Continue?'))->toBeFalse();
});

test('asks again after an invalid answer', function () {
    expect(scriptedPrompt(['maybe', 'y'])->confirm('Continue?'))->toBeTrue();
});

test('non-interactive prompts return the default without reading', function () {
    $prompt = new Prompt(promptOutput(), false, function (): never {
        throw new LogicException('must not read');
    });

    expect($prompt->confirm('Continue?', true))->toBeTrue()
        ->and($prompt->confirm('Continue?'))->toBeFalse();
});
