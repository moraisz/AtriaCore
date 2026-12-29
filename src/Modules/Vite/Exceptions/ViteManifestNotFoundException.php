<?php

declare(strict_types=1);

namespace Atria\Modules\Vite\Exceptions;

/** The front end was not built, and the Vite dev server is not running either. */
final class ViteManifestNotFoundException extends \RuntimeException {}
