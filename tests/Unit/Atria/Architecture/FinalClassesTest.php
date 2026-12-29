<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Auth\Exceptions\AuthenticationException;
use Tests\Fixtures\architecture\Nested\Deeper\OpenService;
use Tests\Fixtures\architecture\Nested\Deeper\SecondOpenService;

/** Namespaces under Atria\ where the rule already applies, with everything below them. */
const CLOSED_NAMESPACES = ['Async', 'Cli', 'Helpers', 'Http', 'Modules', 'System'];

/** Concrete classes that exist to be specialized (docs/01-architecture.md). */
const OPEN_CLASSES = [HttpException::class, AuthenticationException::class];

/**
 * The classes declared in the files of a directory and its subdirectories, whatever
 * their names are.
 *
 * @return list<\ReflectionClass<object>>
 */
function classesDeclaredIn(string $directory): array
{
    $directory = realpath($directory) ?: throw new \InvalidArgumentException("{$directory} does not exist.");
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
    );

    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            require_once $file->getPathname();
        }
    }

    return array_values(array_filter(
        array_map(static fn(string $class): \ReflectionClass => new \ReflectionClass($class), get_declared_classes()),
        static fn(\ReflectionClass $class): bool => str_starts_with((string) $class->getFileName(), $directory . DIRECTORY_SEPARATOR),
    ));
}

/**
 * @return list<class-string>
 */
function openConcreteClassesIn(string $directory): array
{
    $open = array_filter(
        classesDeclaredIn($directory),
        static fn(\ReflectionClass $class): bool => !$class->isFinal() && !$class->isAbstract() && !$class->isAnonymous(),
    );
    $names = array_map(static fn(\ReflectionClass $class): string => $class->getName(), $open);
    sort($names);

    return $names;
}

test('every concrete class is final', function (string $namespace) {
    $directory = __DIR__ . '/../../../../src/' . $namespace;
    $violations = array_diff(openConcreteClassesIn($directory), OPEN_CLASSES);

    expect(classesDeclaredIn($directory))->not->toBeEmpty()
        ->and($violations)->toBeEmpty(
            'Every concrete class of the Core must be final, so mark as final: ' . implode(', ', $violations)
            . '. Only a class that applications are meant to extend may stay open, declared in OPEN_CLASSES.',
        );
})->with(CLOSED_NAMESPACES);

test('the declared exceptions are open', function (string $class) {
    expect(new \ReflectionClass($class)->isFinal())->toBeFalse("{$class} is final: remove it from OPEN_CLASSES.");
})->with(OPEN_CLASSES);

test('open classes are found in nested directories and beside other classes', function () {
    expect(openConcreteClassesIn(__DIR__ . '/../../../Fixtures/architecture'))
        ->toBe([OpenService::class, SecondOpenService::class]);
});
