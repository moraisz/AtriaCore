<?php

declare(strict_types=1);

namespace Tests\Fixtures\docblocks\Nested;

interface ContractWithoutDocblock
{
    public function withoutDocblock(): void;
}

/** Implements a contract, whose description stays there. */
final class Implementation implements ContractWithoutDocblock, \Countable
{
    public function withoutDocblock(): void {}

    public function count(): int
    {
        return 0;
    }
}

trait TraitWithoutDocblock
{
    protected function withoutDocblock(): void {}
}

/** The method of the trait is reported only in the trait. */
final class TraitUser
{
    use TraitWithoutDocblock;
}

enum EnumWithoutDocblock: string
{
    case One = 'one';

    public function withoutDocblock(): void {}
}

return new class {
    public function anonymous(): void {}
};
