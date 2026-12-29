<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Exceptions;

/** A route uses AuthMiddleware or GuestMiddleware, but the application has no config/auth.php. */
final class AuthNotConfiguredException extends \RuntimeException {}
