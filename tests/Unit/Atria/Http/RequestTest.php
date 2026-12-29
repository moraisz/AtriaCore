<?php

declare(strict_types=1);

use Atria\Http\Request;
use Atria\Http\UploadedFile;

test('setParams and getParam', function () {
    $request = new Request();
    $request->setParams(['id' => '42', 'slug' => 'hello-world']);

    expect($request->getParam('id'))->toBe('42');
    expect($request->getParam('slug'))->toBe('hello-world');
    expect($request->getParam('missing'))->toBeNull();
    expect($request->getParam('missing', 'default'))->toBe('default');
});

test('getParams returns all params', function () {
    $request = new Request();
    $request->setParams(['a' => '1', 'b' => '2']);

    expect($request->getParams())->toBe(['a' => '1', 'b' => '2']);
});

test('getMethod returns empty string when not set from globals', function () {
    $request = new Request();
    expect($request->getMethod())->toBe('');
});

test('getPath returns empty string when not set from globals', function () {
    $request = new Request();
    expect($request->getPath())->toBe('');
});

test('getHeader resolves HTTP_ prefixed server keys', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('server');
    $prop->setValue($request, ['HTTP_CONTENT_TYPE' => 'application/json', 'HTTP_X_TOKEN' => 'abc']);

    expect($request->getHeader('Content-Type'))->toBe('application/json');
    expect($request->getHeader('X-Token'))->toBe('abc');
    expect($request->getHeader('X-Missing'))->toBeNull();
});

test('isJson detects json content type', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('server');
    $prop->setValue($request, ['HTTP_CONTENT_TYPE' => 'application/json']);

    expect($request->isJson())->toBeTrue();
});

test('isJson returns false for text/html', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('server');
    $prop->setValue($request, ['HTTP_CONTENT_TYPE' => 'text/html']);

    expect($request->isJson())->toBeFalse();
});

test('isJson returns false for missing content type', function () {
    $request = new Request();
    expect($request->isJson())->toBeFalse();
});

test('getQuery returns full array or single value', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('query');
    $prop->setValue($request, ['page' => '2', 'sort' => 'desc']);

    expect($request->getQuery())->toBe(['page' => '2', 'sort' => 'desc']);
    expect($request->getQuery('page'))->toBe('2');
    expect($request->getQuery('missing', 'fallback'))->toBe('fallback');
});

test('query helpers coerce and validate request values', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('query');
    $prop->setValue($request, [
        'page' => '2',
        'active' => 'true',
        'tags' => [' atria ', '', 'php'],
        'empty' => '  ',
        'invalid' => 'two',
    ]);

    expect($request->queryString('page'))->toBe('2');
    expect($request->queryOptionalString('empty'))->toBeNull();
    expect($request->queryBool('active'))->toBeTrue();
    expect($request->queryInt('page', null, 1))->toBe(2);
    expect($request->queryInt('page', null, 3))->toBeNull();
    expect($request->queryInt('invalid'))->toBeNull();
    expect($request->queryStringList('tags'))->toBe(['atria', 'php']);
});

test('normalizes single, multiple, and nested uploaded files', function () {
    $files = [
        'avatar' => [
            'name' => 'avatar.png',
            'type' => 'image/png',
            'tmp_name' => '/tmp/php-avatar',
            'error' => UPLOAD_ERR_OK,
            'size' => 123,
        ],
        'documents' => [
            'name' => ['first.pdf', 'second.pdf'],
            'type' => ['application/pdf', 'application/pdf'],
            'tmp_name' => ['/tmp/php-first', '/tmp/php-second'],
            'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_PARTIAL],
            'size' => [10, 20],
        ],
        'attachments' => [
            'name' => ['identity' => ['front.jpg', 'back.jpg']],
            'type' => ['identity' => ['image/jpeg', 'image/jpeg']],
            'tmp_name' => ['identity' => ['/tmp/php-front', '/tmp/php-back']],
            'error' => ['identity' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK]],
            'size' => ['identity' => [30, 40]],
        ],
    ];

    $originalFiles = $_FILES;
    $_FILES = $files;

    try {
        $request = Request::createFromGlobals();
    } finally {
        $_FILES = $originalFiles;
    }

    $avatar = $request->file('avatar');
    $documents = $request->files('documents');
    $attachments = $request->files('attachments');

    expect($avatar)->toBeInstanceOf(UploadedFile::class)
        ->and($avatar?->getOriginalName())->toBe('avatar.png')
        ->and($avatar?->getClientMediaType())->toBe('image/png')
        ->and($avatar?->getSize())->toBe(123)
        ->and($avatar?->isValid())->toBeTrue()
        ->and($documents[0])->toBeInstanceOf(UploadedFile::class)
        ->and($documents[1]->getError())->toBe(UPLOAD_ERR_PARTIAL)
        ->and($documents[1]->isValid())->toBeFalse()
        ->and($attachments['identity'][0]->getOriginalName())->toBe('front.jpg')
        ->and($request->file('documents'))->toBeNull();
});

test('uploaded files reject moving files with upload errors', function () {
    $file = new UploadedFile('', '', '', UPLOAD_ERR_NO_FILE, 0);

    expect($file->isValid())->toBeFalse()
        ->and(fn() => $file->moveTo('/tmp/avatar.png'))
        ->toThrow(RuntimeException::class, 'invalid uploaded file');
});

test('getBody returns full array or single value', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, ['name' => 'John', 'email' => 'john@test.com']);

    expect($request->getBody())->toBe(['name' => 'John', 'email' => 'john@test.com']);
    expect($request->getBody('name'))->toBe('John');
    expect($request->getBody('missing'))->toBeNull();
});

test('bodyString returns strings and falls back for non strings', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, ['name' => 'John', 'meta' => ['x' => 'y']]);

    expect($request->bodyString('name'))->toBe('John');
    expect($request->bodyString('missing'))->toBe('');
    expect($request->bodyString('meta', 'fallback'))->toBe('fallback');
});

test('bodyOptionalString trims strings and returns null for empty values', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, ['name' => '  Atria  ', 'empty' => '   ']);

    expect($request->bodyOptionalString('name'))->toBe('Atria');
    expect($request->bodyOptionalString('empty'))->toBeNull();
    expect($request->bodyOptionalString('missing'))->toBeNull();
});

test('bodyBool coerces request values to boolean', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, [
        'enabled' => 'true',
        'disabled' => '0',
        'invalid' => 'nope',
    ]);

    expect($request->bodyBool('enabled'))->toBeTrue();
    expect($request->bodyBool('disabled', true))->toBeFalse();
    expect($request->bodyBool('invalid', true))->toBeTrue();
    expect($request->bodyBool('missing'))->toBeFalse();
});

test('bodyInt validates integers and minimum values', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, [
        'string' => '7',
        'int' => 3,
        'invalid' => 'abc',
        'negative' => '-1',
        'empty' => '',
    ]);

    expect($request->bodyInt('string'))->toBe(7);
    expect($request->bodyInt('int'))->toBe(3);
    expect($request->bodyInt('missing', 9))->toBe(9);
    expect($request->bodyInt('empty', 5))->toBe(5);
    expect($request->bodyInt('invalid'))->toBeNull();
    expect($request->bodyInt('negative', null, 0))->toBeNull();
});

test('bodyStringList normalizes strings and arrays', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('body');
    $prop->setValue($request, [
        'single' => ' users/1 ',
        'many' => [' users/1 ', '', 'orders/2', 10],
    ]);

    expect($request->bodyStringList('single'))->toBe(['users/1']);
    expect($request->bodyStringList('many'))->toBe(['users/1', 'orders/2']);
    expect($request->bodyStringList('missing'))->toBe([]);
});

test('getCookie returns cookie value', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('cookies');
    $prop->setValue($request, ['session_id' => 'abc123']);

    expect($request->getCookie('session_id'))->toBe('abc123');
    expect($request->getCookie('missing'))->toBeNull();
    expect($request->getCookie('missing', 'default'))->toBe('default');
});

test('isSecure detects secure requests from standard server values', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('server');
    $prop->setValue($request, ['HTTPS' => 'on']);

    expect($request->isSecure())->toBeTrue();

    $prop->setValue($request, ['REQUEST_SCHEME' => 'https']);

    expect($request->isSecure())->toBeTrue();
});

test('isSecure detects secure requests behind a proxy', function () {
    $request = new Request();

    $ref = new ReflectionClass($request);
    $prop = $ref->getProperty('server');
    $prop->setValue($request, ['HTTP_X_FORWARDED_PROTO' => 'https, http']);

    expect($request->isSecure())->toBeTrue();
});

test('getClientIp returns the address the server resolved and ignores forwarded headers', function () {
    $original = $_SERVER;

    try {
        $_SERVER = [
            'REMOTE_ADDR' => '203.0.113.7',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.1',
            'HTTP_FORWARDED' => 'for=198.51.100.1',
            'HTTP_CLIENT_IP' => '198.51.100.1',
        ];

        expect(Request::createFromGlobals()->getClientIp())->toBe('203.0.113.7');

        unset($_SERVER['REMOTE_ADDR']);

        expect(Request::createFromGlobals()->getClientIp())->toBe('');
    } finally {
        $_SERVER = $original;
    }
});
