<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

/** The file search that the architecture tests share. */
final class FilesIn
{
    /**
     * The files with the extension in a directory and its subdirectories.
     *
     * @return list<string> Paths that start with the given directory.
     */
    public static function directory(string $directory, string $extension): array
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );
        $paths = [];

        foreach ($files as $file) {
            if ($file->getExtension() === $extension) {
                $paths[] = $file->getPathname();
            }
        }

        return $paths;
    }
}
