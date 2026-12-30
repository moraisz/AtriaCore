<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Input;
use Atria\Cli\Output;

/**
 * Prints a new random key. It is not saved anywhere: the developer copies it to the environment.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class KeyGenerateCommand extends Command
{
    public static function name(): string
    {
        return 'key:generate';
    }

    public static function description(): string
    {
        return 'Print a new random key (32 bytes, base64), for example for MERCURE_PUBLISHER_JWT_KEY';
    }

    /**
     * Only the key goes to stdout, so `atria key:generate` can be piped.
     */
    public function handle(Input $input, Output $output): int
    {
        $output->line(base64_encode(random_bytes(32)));

        return self::SUCCESS;
    }
}
