<?php

declare(strict_types=1);

use Atria\Cli\Output;
use Atria\System\App;

/*
 * Runs `atria tls:trust` in a temporary application against a local `php -S`
 * server that stands in for Caddy's admin API (tests/Fixtures/caddy-admin).
 */

/**
 * A local port nothing listens on.
 */
function unusedAdminPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    assert($socket !== false);
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, (int) strrpos($name, ':') + 1);
}

/**
 * @return array{int, string, string} Exit code, stdout and stderr.
 */
function tlsTrust(string $root, string ...$args): array
{
    $stdout = fopen('php://memory', 'w+');
    $stderr = fopen('php://memory', 'w+');
    assert($stdout !== false && $stderr !== false);

    // Failures the command silences with @ are expected and must not show up as test warnings.
    set_error_handler(static fn(): bool => (error_reporting() & E_WARNING) === 0, E_WARNING);

    try {
        $code = new App($root . '/config')->handleCommand(['atria', 'tls:trust', ...$args], new Output($stdout, $stderr, false));
    } finally {
        restore_error_handler();
    }

    return [$code, (string) stream_get_contents($stdout, offset: 0), (string) stream_get_contents($stderr, offset: 0)];
}

beforeAll(function () {
    $port = unusedAdminPort();
    // The server answers one request at a time. With output buffering, as in php.ini-production,
    // the endless answers would not notice that the client left and would block the next tests.
    $process = proc_open(
        [PHP_BINARY, '-d', 'output_buffering=0', '-S', "127.0.0.1:{$port}", dirname(__DIR__, 3) . '/Fixtures/caddy-admin/router.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    assert($process !== false);
    $GLOBALS['caddyAdmin'] = ['process' => $process, 'address' => "http://127.0.0.1:{$port}"];

    for ($i = 0; $i < 100; $i++) {
        $connection = @fsockopen('127.0.0.1', $port);

        if ($connection !== false) {
            fclose($connection);

            return;
        }

        usleep(20_000);
    }

    throw new RuntimeException('The test HTTP server did not start.');
});

afterAll(function () {
    proc_terminate($GLOBALS['caddyAdmin']['process']);
    proc_close($GLOBALS['caddyAdmin']['process']);
    unset($GLOBALS['caddyAdmin']);
});

beforeEach(function () {
    putenv('AUTH_DRIVER=off');
    putenv('MERCURE_ENABLED=0');

    $this->address = $GLOBALS['caddyAdmin']['address'];
    $this->root = sys_get_temp_dir() . '/atria-tls-trust-' . bin2hex(random_bytes(4));
    $this->certificate = $this->root . '/storage/tls/local-ca.crt';
    mkdir($this->root . '/config', recursive: true);

    foreach ((array) glob(dirname(__DIR__, 3) . '/Fixtures/terminal/config/*.php') as $file) {
        file_put_contents(
            $this->root . '/config/' . basename((string) $file),
            '<?php return require ' . var_export($file, true) . ';',
        );
    }
});

afterEach(function () {
    putenv('AUTH_DRIVER');
    putenv('MERCURE_ENABLED');

    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );

    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }

    rmdir($this->root);
});

test('saves the local CA in the application and prints its path', function () {
    [$code, $out, $err] = tlsTrust($this->root, "--address={$this->address}");

    expect($err)->toBe('')
        ->and($code)->toBe(0)
        ->and($out)->toContain($this->certificate)
        ->and(file_get_contents($this->certificate))
        ->toBe(file_get_contents(dirname(__DIR__, 3) . '/Fixtures/caddy-admin/root.crt'));
});

test('fails without saving anything when the answer is not a certificate', function (string $scenario, string $message) {
    [$code, $out, $err] = tlsTrust($this->root, "--address={$this->address}/{$scenario}");

    expect($code)->toBe(1)
        ->and($out)->not->toContain('sudo')
        ->and($err)->toContain($message)
        ->and(file_exists($this->root . '/storage'))->toBeFalse();
})->with([
    'HTTP error' => ['error', 'answered with HTTP 404'],
    'redirect' => ['redirect', 'answered with HTTP 302'],
    'not JSON' => ['html', 'did not return a certificate'],
    'JSON without the certificate' => ['no-certificate', 'did not return a certificate'],
    'text instead of PEM' => ['text', 'did not return a certificate'],
    'truncated certificate' => ['truncated', 'did not return a certificate'],
    'PEM with other content' => ['other-pem', 'did not return a certificate'],
    'more than one certificate' => ['two', 'did not return a certificate'],
    'endless answer' => ['endless', 'did not return a certificate'],
]);

test('gives up on a server that never finishes answering', function () {
    $start = microtime(true);
    [$code, , $err] = tlsTrust($this->root, "--address={$this->address}/slow");

    expect($code)->toBe(1)
        ->and($err)->toContain('did not finish answering')
        ->and(microtime(true) - $start)->toBeLessThan(10.0)
        ->and(file_exists($this->root . '/storage'))->toBeFalse();
});

test('says how to start the server when it is unreachable', function () {
    $address = 'http://127.0.0.1:' . unusedAdminPort();
    [$code, , $err] = tlsTrust($this->root, "--address={$address}");

    expect($code)->toBe(1)
        ->and($err)->toContain("Could not reach Caddy's admin API at {$address}")
        ->and($err)->toContain('Start the application')
        ->and(file_exists($this->root . '/storage'))->toBeFalse();
});

test('rejects an address that is not an HTTP URL', function (string $address) {
    [$code, , $err] = tlsTrust($this->root, "--address={$address}");

    expect($code)->toBe(1)
        ->and($err)->toContain('must be an http:// URL')
        ->and(file_exists($this->root . '/storage'))->toBeFalse();
})->with(['127.0.0.1:2019', 'file:///etc', 'http://', "http://127.0.0.1\r\nX-Injected: 1", '']);

test('a failure keeps the certificate saved before, and a success replaces it', function () {
    mkdir(dirname($this->certificate), recursive: true);
    file_put_contents($this->certificate, 'previous');

    tlsTrust($this->root, "--address={$this->address}/html");
    expect(file_get_contents($this->certificate))->toBe('previous');

    tlsTrust($this->root, "--address={$this->address}");
    expect(file_get_contents($this->certificate))->toStartWith('-----BEGIN CERTIFICATE-----')
        ->and(scandir(dirname($this->certificate)))->toBe(['.', '..', 'local-ca.crt']);
});

test('fails clearly when the certificate cannot be written', function () {
    file_put_contents($this->root . '/storage', 'a file where the directory should be');
    [$code, $out, $err] = tlsTrust($this->root, "--address={$this->address}");

    expect($code)->toBe(1)
        ->and($out)->not->toContain('sudo')
        ->and($err)->toContain("Could not write {$this->certificate}");
});

test('shows the commands for each system, naming the CA by its fingerprint', function () {
    [, $out] = tlsTrust($this->root, "--address={$this->address}");

    $fingerprint = hash('sha256', (string) base64_decode((string) preg_replace(
        '/-----.*?-----|\s/',
        '',
        (string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/caddy-admin/root.crt'),
    ), true));
    $name = 'atria-local-ca-' . substr($fingerprint, 0, 8);

    expect($out)
        ->toContain("sudo cp storage/tls/local-ca.crt /usr/local/share/ca-certificates/{$name}.crt && sudo update-ca-certificates")
        ->toContain("sudo cp storage/tls/local-ca.crt /etc/pki/ca-trust/source/anchors/{$name}.crt && sudo update-ca-trust")
        ->toContain('sudo trust anchor --store storage/tls/local-ca.crt')
        ->toContain('sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain storage/tls/local-ca.crt')
        ->toContain('certutil -user -addstore Root storage\tls\local-ca.crt')
        ->toContain("certutil -d sql:\$HOME/.pki/nssdb -A -t \"C,,\" -n {$name} -i storage/tls/local-ca.crt")
        ->toContain('Firefox');
});

test('is listed and has help', function () {
    [$code, $out] = tlsTrust($this->root, '--help');

    expect($code)->toBe(0)
        ->and($out)->toContain('atria tls:trust [options]')
        ->and($out)->toContain('--address=ADDRESS')
        ->and($out)->toContain('[default: http://127.0.0.1:2019]');
});
