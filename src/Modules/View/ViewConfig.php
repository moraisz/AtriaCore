<?php

declare(strict_types=1);

namespace Atria\Modules\View;

use InvalidArgumentException;

/** The checked options of config/view.php. */
final readonly class ViewConfig
{
    /**
     * Does not check whether the directory exists: rendering a view does.
     *
     * @param string $viewsPath Directory of the views; names of views are relative to it.
     * @throws InvalidArgumentException When the path is empty.
     */
    public function __construct(public string $viewsPath)
    {
        if ($this->viewsPath === '') {
            throw new InvalidArgumentException('View path must be non-empty.');
        }
    }

    /**
     * Creates the configuration from the contents of config/view.php, whose only option is `views`.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When `views` is missing, empty or not a string.
     */
    public static function fromArray(array $config): self
    {
        $viewsPath = $config['views'] ?? null;

        if (!is_string($viewsPath)) {
            throw new InvalidArgumentException('View config views must be a string.');
        }

        return new self($viewsPath);
    }
}
