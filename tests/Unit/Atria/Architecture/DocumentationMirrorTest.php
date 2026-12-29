<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

/**
 * Directories still without a complete translation. Remove only the line of the entry and
 * leave the blank ones, so branches that remove different entries merge without a conflict.
 */
const PENDING_TRANSLATIONS = [

    'modules/',

    'upgrading/',

];

/**
 * Compares files and heading levels; the text is translated, so it is not compared.
 *
 * @return array<string, string> What differs in each file, by path inside the language.
 */
function mirrorProblemsIn(string $repository): array
{
    $languages = ['enUS' => [], 'ptBR' => []];

    foreach (MarkdownDocument::allIn($repository) as $path => $document) {
        if (preg_match('~^docs/(enUS|ptBR)/(.+)$~', $path, $match) === 1) {
            $languages[$match[1]][$match[2]] = $document->headings();
        }
    }

    ['enUS' => $english, 'ptBR' => $portuguese] = $languages;
    $problems = [];

    foreach (array_keys($english + $portuguese) as $path) {
        $problem = match (true) {
            !isset($portuguese[$path]) => 'no such file in ptBR',
            !isset($english[$path]) => 'no such file in enUS',
            default => firstDifferentHeading($english[$path], $portuguese[$path]),
        };

        if ($problem !== null) {
            $problems[$path] = $problem;
        }
    }

    ksort($problems);

    return $problems;
}

/**
 * @param list<array{int, string}> $english
 * @param list<array{int, string}> $portuguese
 */
function firstDifferentHeading(array $english, array $portuguese): ?string
{
    $show = static fn(?array $heading): string => $heading === null
        ? 'missing'
        : sprintf('"%s %s"', str_repeat('#', $heading[0]), $heading[1]);

    for ($index = 0; $index < max(count($english), count($portuguese)); $index++) {
        $inEnglish = $english[$index] ?? null;
        $inPortuguese = $portuguese[$index] ?? null;

        if (($inEnglish[0] ?? null) !== ($inPortuguese[0] ?? null)) {
            return sprintf('heading %d is %s in enUS and %s in ptBR', $index + 1, $show($inEnglish), $show($inPortuguese));
        }
    }

    return null;
}

/**
 * @param array<string, string> $problems
 * @return array<string, string>
 */
function problemsInDirectory(array $problems, string $directory): array
{
    return array_filter(
        $problems,
        static fn(string $path): bool => str_starts_with($path, $directory),
        ARRAY_FILTER_USE_KEY,
    );
}

test('both languages have the same files with the same sections', function () {
    $problems = mirrorProblemsIn(__DIR__ . '/../../../..');

    foreach (PENDING_TRANSLATIONS as $directory) {
        $problems = array_diff_key($problems, problemsInDirectory($problems, $directory));
    }

    expect($problems)->toBe([]);
});

test('a directory already translated is not pending', function () {
    $problems = mirrorProblemsIn(__DIR__ . '/../../../..');
    $translated = array_filter(
        PENDING_TRANSLATIONS,
        static fn(string $directory): bool => problemsInDirectory($problems, $directory) === [],
    );

    expect($translated)->toBeEmpty('Remove from PENDING_TRANSLATIONS: ' . implode(', ', $translated));
});

test('missing files and sections are found in either language', function () {
    expect(mirrorProblemsIn(__DIR__ . '/../../../Fixtures/documentation-mirror'))->toBe([
        'extra-section.md' => 'heading 2 is missing in enUS and "## A mais" in ptBR',
        'guides/missing-section.md' => 'heading 3 is "## Missing at the end" in enUS and missing in ptBR',
        'guides/only-english.md' => 'no such file in ptBR',
        'guides/only-portuguese.md' => 'no such file in enUS',
        'other-level.md' => 'heading 2 is "## Section" in enUS and "### Seção" in ptBR',
    ]);
});
