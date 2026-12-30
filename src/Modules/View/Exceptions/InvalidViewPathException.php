<?php

declare(strict_types=1);

namespace Atria\Modules\View\Exceptions;

/**
 * The name of a view or layout leads to a file outside the views directory, such as
 * "../config/auth".
 */
final class InvalidViewPathException extends \InvalidArgumentException {}
