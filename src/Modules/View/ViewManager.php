<?php

declare(strict_types=1);

namespace Atria\Modules\View;

use Atria\Modules\Vite\Exceptions\ViteNotConfiguredException;
use Atria\Modules\Vite\ViteManager;
use Atria\Modules\View\Exceptions\InvalidViewPathException;
use Atria\Modules\View\Exceptions\ViewNotFoundException;

/**
 * Renders the PHP files of the views directory. In them, `$this` is the ViewManager, so a view
 * calls `$this->extends()`, `$this->section()` or `$this->e()`.
 *
 * Names of views are paths relative to the directory, without the .php extension. Nothing is
 * escaped by itself: pass what comes from users through e().
 */
final class ViewManager
{
    private ?string $layout = null;
    /** @var array<string, string> */
    private array $sections = [];
    private ?string $currentSection = null;
    /** @var array<string, mixed> */
    private array $data = [];

    /** @internal Created by Config. */
    public function __construct(
        private readonly ViewConfig $config,
        private readonly ?ViteManager $viteManager = null,
    ) {}

    /**
     * Renders the view, and then its layout if it called extends(), and returns the HTML.
     *
     * Each key of the data is a variable in the view and in the layout. The keys `data` and
     * `viewName` are ignored, because those variables already exist. Calling it inside a view
     * discards the layout and sections of that view: use include() there.
     *
     * @param array<string, mixed> $data
     * @throws ViewNotFoundException When the view or the layout does not exist.
     * @throws InvalidViewPathException When one of them is outside the views directory.
     */
    public function render(string $viewName, array $data = []): string
    {
        $this->reset();
        $this->data = $data;
        extract($data, EXTR_SKIP);

        ob_start();
        try {
            include $this->resolvePath($viewName);
            $viewContent = ob_get_clean();
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }

        $viewContent = $viewContent !== false ? $viewContent : '';

        if ($this->layout === null) {
            return $viewContent;
        }

        extract($this->data, EXTR_SKIP);
        ob_start();
        try {
            include $this->resolvePath($this->layout);
            $layoutContent = ob_get_clean();

            return $layoutContent !== false ? $layoutContent : '';
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }
    }

    /**
     * Chooses the layout of the view, which shows the sections with yield(). What the view writes
     * outside a section is not shown by yield(). A layout cannot have a layout of its own.
     */
    public function extends(string $layout): void
    {
        $this->layout = $layout;
    }

    /**
     * Starts to capture what the view writes, until endSection(), for the layout to show.
     *
     * @throws \LogicException When another section is open: they cannot be nested.
     */
    public function section(string $name): void
    {
        if ($this->currentSection !== null) {
            throw new \LogicException("Cannot open section '{$name}': section '{$this->currentSection}' is still open.");
        }

        $this->currentSection = $name;
        ob_start();
    }

    /**
     * Ends the open section and stores its content, over that of an earlier one with the same name.
     *
     * @throws \LogicException When no section is open.
     */
    public function endSection(): void
    {
        if ($this->currentSection === null) {
            throw new \LogicException('endSection() called without an open section.');
        }

        $content = ob_get_clean();
        $this->sections[$this->currentSection] = $content !== false ? $content : '';
        $this->currentSection = null;
    }

    /**
     * Returns the HTML of a section, for the layout to echo, or the default when the view did not
     * define it. Neither is escaped.
     */
    public function yield(string $section, string $default = ''): string
    {
        return $this->sections[$section] ?? $default;
    }

    /** The name given to extends() in the current or last render(), or null when there was none. */
    public function getLayout(): ?string
    {
        return $this->layout;
    }

    /**
     * Escapes a value to show it in HTML, as text or inside a quoted attribute. True becomes "1";
     * false, null, arrays and objects become an empty string.
     */
    public function e(mixed $value): string
    {
        return htmlspecialchars(match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? '1' : '',
            default => '',
        }, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Writes another view in place. It receives only the data given here, not the variables of the
     * view that includes it. The keys `data` and `component` are ignored.
     *
     * @param array<string, mixed> $data
     * @throws ViewNotFoundException When the view does not exist.
     * @throws InvalidViewPathException When it is outside the views directory.
     */
    public function include(string $component, array $data = []): void
    {
        ob_start();
        try {
            extract($data, EXTR_SKIP);
            include $this->resolvePath($component);
            echo ob_get_clean();
        } catch (\Throwable $exception) {
            ob_end_clean();
            throw $exception;
        }
    }

    /**
     * The HTML tags of every entry of config/vite.php. See ViteManager::tags().
     *
     * @throws ViteNotConfiguredException when the application has no config/vite.php
     */
    public function viteTags(): string
    {
        return $this->vite()->tags();
    }

    /**
     * The HTML tags of the given entries only. See ViteManager::tagsFor().
     *
     * @param array<int, string>|string $entries
     * @throws ViteNotConfiguredException when the application has no config/vite.php
     */
    public function viteTagsFor(array|string $entries, bool $includeDevClient = false): string
    {
        return $this->vite()->tagsFor($entries, $includeDevClient);
    }

    private function vite(): ViteManager
    {
        return $this->viteManager ?? throw new ViteNotConfiguredException(
            'Vite is not configured. Create config/vite.php to enable it, or remove viteTags()/viteTagsFor() from your views.',
        );
    }

    private function resolvePath(string $name): string
    {
        $realPath = realpath($this->config->viewsPath . '/' . $name . '.php');
        $realBase = realpath($this->config->viewsPath);

        if ($realPath === false || $realBase === false) {
            throw new ViewNotFoundException("View not found: '{$name}'.");
        }

        if (!str_starts_with($realPath, $realBase . DIRECTORY_SEPARATOR)) {
            throw new InvalidViewPathException("View '{$name}' is outside the allowed views directory.");
        }

        return $realPath;
    }

    private function reset(): void
    {
        $this->sections = [];
        $this->currentSection = null;
        $this->layout = null;
        $this->data = [];
    }
}
