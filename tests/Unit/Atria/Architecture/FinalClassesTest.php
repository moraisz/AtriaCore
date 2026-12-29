<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Auth\Exceptions\AuthenticationException;
use Tests\Fixtures\architecture\Nested\Deeper\OpenService;
use Tests\Fixtures\architecture\Nested\Deeper\SecondOpenService;

/** Concrete classes that exist to be specialized (docs/enUS/01-architecture.md). */
const OPEN_CLASSES = [HttpException::class, AuthenticationException::class];

/**
 * @return list<class-string>
 */
function openConcreteClassesIn(string $directory): array
{
    $open = array_filter(
        DeclaredClasses::in($directory),
        static fn(\ReflectionClass $class): bool => !$class->isFinal() && !$class->isAbstract()
            && !$class->isInterface() && !$class->isTrait() && !$class->isAnonymous(),
    );
    $names = array_map(static fn(\ReflectionClass $class): string => $class->getName(), $open);
    sort($names);

    return $names;
}

test('every concrete class is final', function () {
    $directory = __DIR__ . '/../../../../src';
    $violations = array_diff(openConcreteClassesIn($directory), OPEN_CLASSES);

    expect(DeclaredClasses::in($directory))->not->toBeEmpty()
        ->and($violations)->toBeEmpty(
            'Every concrete class of the Core must be final, so mark as final: ' . implode(', ', $violations)
            . '. Only a class that applications are meant to extend may stay open, declared in OPEN_CLASSES.',
        );
});

test('the declared exceptions are open', function (string $class) {
    expect(new \ReflectionClass($class)->isFinal())->toBeFalse("{$class} is final: remove it from OPEN_CLASSES.");
})->with(OPEN_CLASSES);

test('open classes are found in nested directories and beside other classes', function () {
    expect(openConcreteClassesIn(__DIR__ . '/../../../Fixtures/architecture'))
        ->toBe([OpenService::class, SecondOpenService::class]);
});
