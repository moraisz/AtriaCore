<?php

declare(strict_types=1);

namespace Atria\Cli\Exceptions;

use InvalidArgumentException;

/**
 * The command line does not match the command's definition (exit code 2).
 */
class InvalidInputException extends InvalidArgumentException {}
