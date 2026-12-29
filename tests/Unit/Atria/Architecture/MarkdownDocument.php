<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

/**
 * Headings and links of a Markdown file, as GitHub shows them. Code is not read as either.
 */
final class MarkdownDocument
{
    /** The Markdown without its fenced code blocks. */
    private readonly string $text;

    public function __construct(string $markdown)
    {
        $this->text = (string) preg_replace('/^ *(`{3,}|~{3,})[^\n]*\n.*?(?:^ *\1[`~]*[ \t]*$|\z)/ms', '', $markdown);
    }

    /**
     * The README and every document of docs/, by path relative to the repository.
     *
     * @return array<string, self>
     */
    public static function allIn(string $repository): array
    {
        $paths = ['README.md'];

        foreach (FilesIn::directory("{$repository}/docs", 'md') as $file) {
            $paths[] = substr($file, strlen($repository) + 1);
        }

        sort($paths);

        return array_combine($paths, array_map(
            static fn(string $path): self => self::read("{$repository}/{$path}"),
            $paths,
        ));
    }

    /**
     * @return list<string> One line for each broken link, with its document and the reason.
     */
    public static function brokenLinksIn(string $repository): array
    {
        $documents = self::allIn($repository);
        $broken = [];

        foreach ($documents as $path => $document) {
            foreach ($document->links() as $link) {
                $reason = self::problemWith($link, $path, $repository, $documents);

                if ($reason !== null) {
                    $broken[] = "{$path}: {$link} ({$reason})";
                }
            }
        }

        return $broken;
    }

    /**
     * @return list<array{int, string}> Level and Markdown text of each heading.
     */
    public function headings(): array
    {
        preg_match_all('/^ {0,3}(#{1,6})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/m', $this->text, $matches, PREG_SET_ORDER);

        return array_map(static fn(array $match): array => [strlen($match[1]), $match[2]], $matches);
    }

    /**
     * @return list<string>
     */
    public function anchors(): array
    {
        $anchors = [];

        foreach ($this->headings() as [, $heading]) {
            $text = (string) preg_replace('/\[([^]]*)]\([^)]*\)/', '$1', $heading);
            $slug = (string) preg_replace('/[^\p{L}\p{M}\p{N}\p{Pc} -]/u', '', mb_strtolower($text));
            $slug = str_replace(' ', '-', $slug);
            $anchor = $slug;

            for ($repeated = 1; in_array($anchor, $anchors, true); $repeated++) {
                $anchor = "{$slug}-{$repeated}";
            }

            $anchors[] = $anchor;
        }

        return $anchors;
    }

    /**
     * The targets of the links and images, in Markdown or HTML.
     *
     * @return list<string>
     */
    private function links(): array
    {
        $text = (string) preg_replace('/(?<!`)(`+)(?!`)(?:(?!\n\s*\n).)+?(?<!`)\1(?!`)/s', '', $this->text);
        preg_match_all(
            '/]\(\s*<?(?<inline>[^)\s>]+)|^ {0,3}\[[^]]+]:\s*<?(?<reference>[^\s>]+)'
            . '|\b(?:src|href)=(?<quote>["\'])(?<html>(?:(?!\k<quote>).)+)\k<quote>/im',
            $text,
            $matches,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );

        return array_map(
            static fn(array $match): string => (string) ($match['inline'] ?? $match['reference'] ?? $match['html']),
            $matches,
        );
    }

    /**
     * @param array<string, self> $documents
     */
    private static function problemWith(string $link, string $from, string $repository, array $documents): ?string
    {
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $link) === 1) {
            return null;
        }

        [$file, $anchor] = array_map(rawurldecode(...), explode('#', $link, 2)) + [1 => ''];
        $target = $file === '' ? $from : self::resolve($file, dirname($from));

        if ($target === null) {
            return 'outside the repository';
        }

        if (!file_exists("{$repository}/{$target}")) {
            return 'no such file';
        }

        if ($anchor === '' || pathinfo($target, PATHINFO_EXTENSION) !== 'md') {
            return null;
        }

        $document = $documents[$target] ?? self::read("{$repository}/{$target}");

        return in_array($anchor, $document->anchors(), true) ? null : 'no such heading';
    }

    private static function read(string $file): self
    {
        return new self((string) file_get_contents($file));
    }

    /**
     * The path relative to the repository, or null when it leaves the repository.
     */
    private static function resolve(string $path, string $directory): ?string
    {
        $segments = [];

        foreach (explode('/', str_starts_with($path, '/') ? $path : "{$directory}/{$path}") as $segment) {
            if ($segment === '..') {
                if ($segments === []) {
                    return null;
                }

                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }
}
