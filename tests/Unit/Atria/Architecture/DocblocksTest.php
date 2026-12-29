<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

use Tests\Fixtures\docblocks\Child;
use Tests\Fixtures\docblocks\ClassWithEmptyDocblock;
use Tests\Fixtures\docblocks\ClassWithOnlyInternal;
use Tests\Fixtures\docblocks\ClassWithOnlyMultilineInternal;
use Tests\Fixtures\docblocks\ClassWithoutDocblock;
use Tests\Fixtures\docblocks\ConstructorOverParent;
use Tests\Fixtures\docblocks\ConstructorWithBody;
use Tests\Fixtures\docblocks\Methods;
use Tests\Fixtures\docblocks\Nested\ContractWithoutDocblock;
use Tests\Fixtures\docblocks\Nested\EnumWithoutDocblock;
use Tests\Fixtures\docblocks\Nested\TraitWithoutDocblock;

/**
 * Namespaces still without every description. Remove only the line of the entry and leave
 * the blank ones, so branches that remove different entries merge without a conflict.
 */
const PENDING_DOCBLOCKS = [
    'Atria\Http',

    'Atria\Database',

    'Atria\Modules',

    'Atria\Cli',
];

/**
 * Whether the docblock says something before its first tag: an @internal line says who
 * uses the element, not what it does.
 */
function hasDescription(string|false $docblock): bool
{
    $lines = preg_split('/\R/', substr((string) $docblock, 3, -2)) ?: [];
    $text = trim(implode("\n", preg_replace('/^\s*\*?\s*/', '', $lines) ?? []));

    return $text !== '' && !str_starts_with($text, '@');
}

/** Whether the body of the method has no statement; comments do not count. */
function hasEmptyBody(\ReflectionMethod $method): bool
{
    $start = (int) $method->getStartLine();
    $lines = array_slice(file((string) $method->getFileName()) ?: [], $start - 1, (int) $method->getEndLine() - $start + 1);
    $code = array_filter(
        \PhpToken::tokenize('<?php ' . implode('', $lines)),
        static fn(\PhpToken $token): bool => !$token->isIgnorable(),
    );

    return array_column(array_slice($code, -2), 'text') === ['{', '}'];
}

function needsDescription(\ReflectionMethod $method, \ReflectionClass $class): bool
{
    // Those of a parent or a trait are checked where they are written
    $isWrittenInClass = $method->class === $class->getName()
        && $method->getFileName() === $class->getFileName()
        && $method->getStartLine() >= $class->getStartLine()
        && $method->getEndLine() <= $class->getEndLine();

    return $isWrittenInClass
        && !$method->isPrivate()
        && !$method->hasPrototype()
        && !($method->isConstructor() && hasEmptyBody($method));
}

/**
 * @return list<string> `Class` or `Class::method()`
 */
function missingDescriptionsIn(string $directory): array
{
    $missing = [];

    foreach (DeclaredClasses::in($directory) as $class) {
        if ($class->isAnonymous()) {
            continue;
        }

        if (!hasDescription($class->getDocComment())) {
            $missing[] = $class->getName();
        }

        foreach ($class->getMethods() as $method) {
            if (needsDescription($method, $class) && !hasDescription($method->getDocComment())) {
                $missing[] = "{$class->getName()}::{$method->getName()}()";
            }
        }
    }

    sort($missing);

    return $missing;
}

/**
 * @param list<string> $missing
 * @return list<string>
 */
function missingInNamespace(array $missing, string $namespace): array
{
    return array_values(array_filter(
        $missing,
        static fn(string $name): bool => str_starts_with($name, $namespace . '\\'),
    ));
}

test('every class and every public or protected method has a description', function () {
    $missing = missingDescriptionsIn(__DIR__ . '/../../../../src');

    foreach (PENDING_DOCBLOCKS as $namespace) {
        $missing = array_diff($missing, missingInNamespace($missing, $namespace));
    }

    expect($missing)->toBeEmpty(
        "Say in the docblock, before any tag, what each of these does:\n" . implode("\n", $missing),
    );
});

test('a namespace with every description is not pending', function () {
    $missing = missingDescriptionsIn(__DIR__ . '/../../../../src');
    $complete = array_filter(
        PENDING_DOCBLOCKS,
        static fn(string $namespace): bool => missingInNamespace($missing, $namespace) === [],
    );

    expect($complete)->toBeEmpty('Remove from PENDING_DOCBLOCKS: ' . implode(', ', $complete));
});

test('missing descriptions are found in every kind of class and method', function () {
    $expected = [
        ClassWithoutDocblock::class,
        ClassWithOnlyInternal::class,
        ClassWithOnlyMultilineInternal::class,
        ClassWithEmptyDocblock::class,
        Methods::class . '::publicWithoutDocblock()',
        Methods::class . '::protectedWithoutDocblock()',
        Methods::class . '::staticWithoutDocblock()',
        Methods::class . '::onlyTags()',
        Child::class . '::added()',
        ConstructorOverParent::class . '::__construct()',
        ConstructorWithBody::class . '::__construct()',
        ContractWithoutDocblock::class,
        ContractWithoutDocblock::class . '::withoutDocblock()',
        TraitWithoutDocblock::class,
        TraitWithoutDocblock::class . '::withoutDocblock()',
        EnumWithoutDocblock::class,
        EnumWithoutDocblock::class . '::withoutDocblock()',
    ];
    sort($expected);

    expect(missingDescriptionsIn(__DIR__ . '/../../../Fixtures/docblocks'))->toBe($expected);
});
