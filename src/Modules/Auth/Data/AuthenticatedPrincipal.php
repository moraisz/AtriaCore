<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Data;

/** The authenticated user, with the data that the `users` table had when it was read. */
final readonly class AuthenticatedPrincipal
{
    public function __construct(
        public int $id,
        public string $email,
        public ?string $name = null,
    ) {}
}
