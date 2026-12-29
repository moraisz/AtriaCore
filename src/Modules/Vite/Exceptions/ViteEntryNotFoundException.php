<?php

declare(strict_types=1);

namespace Atria\Modules\Vite\Exceptions;

/**
 * An entry is not in the manifest of the build: its path is wrong or the build is older than it.
 */
final class ViteEntryNotFoundException extends \RuntimeException {}
