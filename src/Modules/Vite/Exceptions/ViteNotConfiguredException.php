<?php

declare(strict_types=1);

namespace Atria\Modules\Vite\Exceptions;

/** A view asks for Vite tags, but the application has no config/vite.php. */
final class ViteNotConfiguredException extends \RuntimeException {}
