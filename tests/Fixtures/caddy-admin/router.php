<?php

declare(strict_types=1);

// Router for `php -S` used by TlsTrustTest: stands in for Caddy's admin API.
// The first path segment, when present, chooses a response Caddy would not give.

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$certificate = (string) file_get_contents(__DIR__ . '/root.crt');

$answer = static function (string $rootCertificate): void {
    header('Content-Type: application/json');
    echo json_encode(['id' => 'local', 'name' => 'Caddy Local Authority', 'root_certificate' => $rootCertificate]);
};

switch ($path) {
    case '/pki/ca/local':
        $answer($certificate);
        break;
    case '/error/pki/ca/local':
        http_response_code(404);
        $answer($certificate);
        break;
    case '/redirect/pki/ca/local':
        header('Location: /pki/ca/local', true, 302);
        break;
    case '/html/pki/ca/local':
        echo '<h1>Hello</h1>';
        break;
    case '/no-certificate/pki/ca/local':
        echo '{"id":"local"}';
        break;
    case '/text/pki/ca/local':
        $answer('not a certificate');
        break;
    case '/truncated/pki/ca/local':
        $lines = explode("\n", $certificate);
        array_splice($lines, 3, 1);
        $answer(implode("\n", $lines));
        break;
    case '/other-pem/pki/ca/local':
        $answer("-----BEGIN CERTIFICATE-----\n" . base64_encode('not a certificate') . "\n-----END CERTIFICATE-----\n");
        break;
    case '/two/pki/ca/local':
        $answer($certificate . $certificate);
        break;
    case '/endless/pki/ca/local':
        while (true) {
            echo str_repeat('x', 65536);
            flush();
        }
        // no break
    case '/slow/pki/ca/local':
        while (true) {
            echo ' ';
            flush();
            usleep(200_000);
        }
        // no break
    default:
        http_response_code(404);
}

return true;
