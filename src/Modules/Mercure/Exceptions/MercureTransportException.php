<?php

declare(strict_types=1);

namespace Atria\Modules\Mercure\Exceptions;

/**
 * An update could not be published to the Mercure hub. The original error, if any, is the
 * previous exception. The default exception handler answers it with a 502.
 */
final class MercureTransportException extends \RuntimeException {}
