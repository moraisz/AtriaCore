<?php

declare(strict_types=1);

use Atria\Helpers\Env;

test('get returns value when set', function () {
    putenv('ATRIA_CORE_TEST_FOO=bar');
    expect(Env::get('ATRIA_CORE_TEST_FOO'))->toBe('bar');
    putenv('ATRIA_CORE_TEST_FOO');
});

test('get returns default when not set', function () {
    putenv('ATRIA_CORE_TEST_MISSING');
    expect(Env::get('ATRIA_CORE_TEST_MISSING', 'fallback'))->toBe('fallback');
});

test('get returns null default when omitted', function () {
    putenv('ATRIA_CORE_TEST_UNSET');
    expect(Env::get('ATRIA_CORE_TEST_UNSET'))->toBeNull();
});

test('get returns string for numeric-looking env values', function () {
    putenv('ATRIA_CORE_TEST_NUM=42');
    expect(Env::get('ATRIA_CORE_TEST_NUM'))->toBe('42');
    putenv('ATRIA_CORE_TEST_NUM');
});

test('get returns empty string', function () {
    putenv('ATRIA_CORE_TEST_EMPTY=');
    expect(Env::get('ATRIA_CORE_TEST_EMPTY'))->toBe('');
    putenv('ATRIA_CORE_TEST_EMPTY');
});

test('int returns the default when the variable is not set', function () {
    putenv('ATRIA_CORE_TEST_INT');

    expect(Env::int('ATRIA_CORE_TEST_INT', 1000))->toBe(1000)
        ->and(Env::int('ATRIA_CORE_TEST_INT'))->toBeNull();
});

test('int returns a valid value as an integer', function (string $value, int $expected) {
    putenv("ATRIA_CORE_TEST_INT={$value}");

    try {
        expect(Env::int('ATRIA_CORE_TEST_INT', 7))->toBe($expected);
    } finally {
        putenv('ATRIA_CORE_TEST_INT');
    }
})->with([
    'positive' => ['42', 42],
    'zero' => ['0', 0],
    'negative' => ['-5', -5],
]);

test('int rejects an invalid value and names only the variable', function (string $value) {
    putenv("ATRIA_CORE_TEST_INT={$value}");

    try {
        expect(fn() => Env::int('ATRIA_CORE_TEST_INT', 7))->toThrow(
            new InvalidArgumentException('Environment variable ATRIA_CORE_TEST_INT must be an integer.'),
        );
    } finally {
        putenv('ATRIA_CORE_TEST_INT');
    }
})->with([
    'text' => ['s3cret'],
    'number with a suffix' => ['60s'],
    'decimal' => ['1.5'],
    'out of range' => ['9223372036854775808'],
    'empty string' => [''],
]);

test('bool returns the default when the variable is not set', function () {
    putenv('ATRIA_CORE_TEST_BOOL');

    expect(Env::bool('ATRIA_CORE_TEST_BOOL', true))->toBeTrue()
        ->and(Env::bool('ATRIA_CORE_TEST_BOOL', false))->toBeFalse()
        ->and(Env::bool('ATRIA_CORE_TEST_BOOL'))->toBeNull();
});

test('bool returns a valid value as a boolean', function (string $value, bool $expected) {
    putenv("ATRIA_CORE_TEST_BOOL={$value}");

    try {
        expect(Env::bool('ATRIA_CORE_TEST_BOOL', !$expected))->toBe($expected);
    } finally {
        putenv('ATRIA_CORE_TEST_BOOL');
    }
})->with([
    'true' => ['true', true],
    '1' => ['1', true],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'uppercase' => ['TRUE', true],
    'false' => ['false', false],
    '0' => ['0', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'empty string' => ['', false],
]);

test('bool rejects an invalid value and names only the variable', function (string $value) {
    putenv("ATRIA_CORE_TEST_BOOL={$value}");

    try {
        expect(fn() => Env::bool('ATRIA_CORE_TEST_BOOL', true))->toThrow(
            new InvalidArgumentException('Environment variable ATRIA_CORE_TEST_BOOL must be a boolean.'),
        );
    } finally {
        putenv('ATRIA_CORE_TEST_BOOL');
    }
})->with([
    'text' => ['s3cret'],
    'typo' => ['ture'],
    'other number' => ['2'],
]);
