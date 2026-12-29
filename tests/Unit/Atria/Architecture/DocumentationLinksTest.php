<?php

declare(strict_types=1);

namespace Tests\Unit\Atria\Architecture;

test('every relative link of the documentation points to an existing file and heading', function () {
    $repository = __DIR__ . '/../../../..';

    expect(MarkdownDocument::allIn($repository))->not->toBeEmpty()
        ->and(MarkdownDocument::brokenLinksIn($repository))->toBe([]);
});

test('broken links and anchors are found', function () {
    expect(MarkdownDocument::brokenLinksIn(__DIR__ . '/../../../Fixtures/documentation'))->toBe([
        'README.md: ../architecture/Nested/Deeper (outside the repository)',
        'README.md: docs/missing.png (no such file)',
        'README.md: CHANGELOG.md#missing (no such heading)',
        'README.md: docs/missing-single.md (no such file)',
        'README.md: docs/missing-case.png (no such file)',
        'docs/guides/guide.md: missing.md (no such file)',
        'docs/guides/guide.md: ../other.md#missing (no such heading)',
        'docs/guides/guide.md: #not-a-heading (no such heading)',
        'docs/guides/guide.md: ../other.md#configuracao-do-config-e-more (no such heading)',
        'docs/guides/guide.md: ../other.md#a-comment (no such heading)',
        'docs/guides/guide.md: missing-code.md (no such file)',
        'docs/guides/guide.md: missing-reference.md (no such file)',
    ]);
});

test('headings have the anchors that GitHub gives them', function (string $heading, string $anchor) {
    expect(new MarkdownDocument("## {$heading}\n")->anchors())->toBe([$anchor]);
})->with([
    'code' => ['1. Replace `config/auth.php`', '1-replace-configauthphp'],
    'accents' => ['Ações e Configuração', 'ações-e-configuração'],
    'underscores and hyphens' => ['The `max_lifetime` key - optional', 'the-max_lifetime-key---optional'],
    'link' => ['See [the guide](guide.md)', 'see-the-guide'],
    'closing hashes' => ['Overview ##', 'overview'],
]);

test('headings know their level and repeated ones get a numbered anchor', function () {
    $document = new MarkdownDocument("# A\n\n## B\n\n```bash\n# comment\n```\n\n### B\n");

    expect($document->headings())->toBe([[1, 'A'], [2, 'B'], [3, 'B']])
        ->and($document->anchors())->toBe(['a', 'b', 'b-1']);
});
