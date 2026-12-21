<?php

declare(strict_types=1);

// Loaded here (not by autoloading) so bin/atria, running in its own process, sees it too.
require_once __DIR__ . '/../TerminalFixtureCommand.php';

return [\TerminalFixtureCommand::class];
