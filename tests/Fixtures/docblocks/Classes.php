<?php

declare(strict_types=1);

namespace Tests\Fixtures\docblocks;

final class ClassWithoutDocblock {}

/** @internal Used by the docblocks test. */
final class ClassWithOnlyInternal {}

/**
 * @internal Used by the docblocks test,
 *           whose second line still belongs to the tag.
 */
final class ClassWithOnlyMultilineInternal {}

/** */
final class ClassWithEmptyDocblock {}

/**
 * Described, with a tag after the description.
 *
 * @internal Used by the docblocks test.
 */
class Methods
{
    /** Constructor with a body and a description. */
    public function __construct(protected int $value)
    {
        $this->value++;
    }

    public function publicWithoutDocblock(): void {}

    protected function protectedWithoutDocblock(): void {}

    public static function staticWithoutDocblock(): void {}

    /** @param int $value Explained, but the method is not. */
    public function onlyTags(int $value): void {}

    /** Described. */
    public function described(): void {}

    /** {@see Methods} may start a description. */
    public function describedWithInlineTag(): void {}

    private function privateWithoutDocblock(): void {}
}

/** Overrides a method, whose description stays in the parent, and adds one. */
final class Child extends Methods
{
    public function described(): void {}

    public function added(): void {}
}

/** The constructor has its own signature, which the parent does not describe. */
final class ConstructorOverParent extends Methods
{
    public function __construct()
    {
        parent::__construct(1);
    }
}

/** Every constructor without statements is exempt. */
final class PromotedConstructor
{
    public function __construct(
        private readonly int $first,
        private readonly int $second = 2,
    ) {
        // Nothing to do.
    }
}

/** The body does something, although it ends with an empty block. */
final class ConstructorWithBody
{
    public function __construct()
    {
        foreach ([] as $_) {
        }
    }
}
