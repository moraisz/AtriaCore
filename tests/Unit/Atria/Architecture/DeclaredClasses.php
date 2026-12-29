<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

/** The reflection that the architecture tests of the source code start from. */
final class DeclaredClasses
{
    /**
     * The classes, interfaces, traits and enums declared in the files of a directory and
     * its subdirectories, whatever their names are.
     *
     * @return list<\ReflectionClass<object>>
     */
    public static function in(string $directory): array
    {
        $directory = realpath($directory) ?: throw new \InvalidArgumentException("{$directory} does not exist.");
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if ($file->getExtension() === 'php') {
                require_once $file->getPathname();
            }
        }

        return array_values(array_filter(
            array_map(
                static fn(string $class): \ReflectionClass => new \ReflectionClass($class),
                [...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()],
            ),
            static fn(\ReflectionClass $class): bool => str_starts_with((string) $class->getFileName(), $directory . DIRECTORY_SEPARATOR),
        ));
    }
}
