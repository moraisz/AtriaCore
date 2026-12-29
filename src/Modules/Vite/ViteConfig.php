<?php

declare(strict_types=1);

namespace Atria\Modules\Vite;

use InvalidArgumentException;

/** The checked options of config/vite.php, whose existence turns the Vite module on. */
final readonly class ViteConfig
{
    /**
     * Checks that no path is empty, but not whether the files exist.
     *
     * @param array<int, string> $entryPaths Entries that ViteManager::tags() loads, as in the manifest.
     *                                       The list can be empty.
     * @param string $basePath URL prefix of the assets. It is joined to their paths as it is, so it
     *                         must end with a slash.
     * @param string $buildDir Directory where Vite writes the build and the `hot` file is.
     * @throws InvalidArgumentException When a path is empty.
     */
    public function __construct(
        public array $entryPaths,
        public string $basePath,
        public string $buildDir,
    ) {
        if ($this->basePath === '' || $this->buildDir === '') {
            throw new InvalidArgumentException('Vite base path and build directory must be non-empty.');
        }

        foreach ($this->entryPaths as $entryPath) {
            if ($entryPath === '') {
                throw new InvalidArgumentException('Vite entry paths must be non-empty strings.');
            }
        }
    }

    /**
     * Creates the configuration from the contents of config/vite.php: `entry_path`, `base_path` and
     * `build_dir`, all required.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When an option is missing or has the wrong type, or a path is empty.
     */
    public static function fromArray(array $config): self
    {
        $entryPaths = $config['entry_path'] ?? null;
        $basePath = $config['base_path'] ?? null;
        $buildDir = $config['build_dir'] ?? null;

        if (!is_array($entryPaths) || array_filter($entryPaths, 'is_string') !== $entryPaths) {
            throw new InvalidArgumentException('Vite config entry_path must be an array of strings.');
        }

        if (!is_string($basePath) || !is_string($buildDir)) {
            throw new InvalidArgumentException('Vite config base_path and build_dir must be strings.');
        }

        /** @var array<int, string> $entryPaths */
        return new self(array_values($entryPaths), $basePath, $buildDir);
    }

    /**
     * The file that exists while the Vite dev server runs, with the server's address.
     *
     * @internal Called by ViteManager.
     */
    public function hotFile(): string
    {
        return $this->buildDir . '/hot';
    }

    /**
     * The file where the build maps each entry to its generated files.
     *
     * @internal Called by ViteManager.
     */
    public function manifestFile(): string
    {
        return $this->buildDir . '/.vite/manifest.json';
    }
}
