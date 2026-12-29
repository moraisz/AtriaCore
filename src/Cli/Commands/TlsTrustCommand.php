<?php

declare(strict_types=1);

namespace Atria\Cli\Commands;

use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Definition;
use Atria\Cli\Input;
use Atria\Cli\Option;
use Atria\Cli\Output;
use RuntimeException;

/**
 * Saves the root certificate of Caddy's local CA in the application and prints
 * how to trust it. The system is never changed: the developer runs the commands.
 *
 * @internal Registered by Config; run it through `atria`.
 */
final class TlsTrustCommand extends Command
{
    private const DEFAULT_ADDRESS = 'http://127.0.0.1:2019';
    private const CERTIFICATE_PATH = 'storage/tls/local-ca.crt';
    private const TIMEOUT = 5;
    private const MAX_BYTES = 65536;
    private const DER_SEQUENCE = 0x30;
    private const DER_BIT_STRING = 0x03;

    public function __construct(private readonly string $rootPath) {}

    public static function name(): string
    {
        return 'tls:trust';
    }

    public static function description(): string
    {
        return 'Save the local HTTPS certificate authority and show how to trust it';
    }

    public static function definition(): Definition
    {
        return new Definition(options: [
            new Option('address', "Address of Caddy's admin API", acceptsValue: true, default: self::DEFAULT_ADDRESS),
        ]);
    }

    public function handle(Input $input, Output $output): int
    {
        $address = $input->option('address');

        // Also keeps the HTTP wrapper from opening files or receiving extra headers.
        if (!is_string($address) || preg_match('~^http://[^/\s?#@][^\s?#@]*\z~i', $address) !== 1) {
            throw new RuntimeException('--address must be an http:// URL, such as ' . self::DEFAULT_ADDRESS . '.');
        }

        $address = rtrim($address, '/');
        $certificate = self::certificate($this->fetch($address));

        if ($certificate === null) {
            throw new RuntimeException("{$address} did not return a certificate. Is it Caddy's admin API?");
        }

        $path = $this->rootPath . '/' . self::CERTIFICATE_PATH;
        $this->save($path, self::pem($certificate));

        $output->success("Local CA saved to {$path}");
        $this->instructions($output, 'atria-local-ca-' . substr(hash('sha256', $certificate), 0, 8));

        return self::SUCCESS;
    }

    /**
     * Uses PHP streams because the Core does not require ext-curl.
     */
    private function fetch(string $address): string
    {
        $deadline = microtime(true) + self::TIMEOUT;
        $stream = @fopen($address . '/pki/ca/local', 'r', false, stream_context_create(['http' => [
            'timeout' => self::TIMEOUT,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]));

        if ($stream === false) {
            throw new RuntimeException(
                "Could not reach Caddy's admin API at {$address}. Start the application, "
                . 'run the command inside its container or use --address.',
            );
        }

        try {
            $headers = stream_get_meta_data($stream)['wrapper_data'] ?? null;
            $statusLine = is_array($headers) && is_string($headers[0] ?? null) ? $headers[0] : '';
            $status = explode(' ', $statusLine)[1] ?? '';

            if ($status !== '200') {
                throw new RuntimeException("{$address} answered with HTTP {$status} instead of the local CA.");
            }

            $body = '';

            // The timeout above applies to each read, so the total is checked here.
            while (!feof($stream) && strlen($body) < self::MAX_BYTES) {
                $chunk = fread($stream, 8192);

                if ($chunk === false || stream_get_meta_data($stream)['timed_out'] || microtime(true) > $deadline) {
                    throw new RuntimeException("{$address} did not finish answering in " . self::TIMEOUT . ' seconds.');
                }

                $body .= $chunk;
            }

            return $body;
        } finally {
            fclose($stream);
        }
    }

    /**
     * The certificate (DER) in Caddy's answer, or null when there is not exactly one.
     */
    private static function certificate(string $body): ?string
    {
        $data = json_decode($body, true);
        $pem = is_array($data) ? $data['root_certificate'] ?? null : null;

        if (
            !is_string($pem)
            || preg_match('/^-----BEGIN CERTIFICATE-----([A-Za-z0-9+\/=\s]+)-----END CERTIFICATE-----$/', trim($pem), $match) !== 1
        ) {
            return null;
        }

        $der = base64_decode($match[1], true);

        if ($der === false || !self::isCertificate($der)) {
            return null;
        }

        // ext-openssl is optional: it also checks the contents when present.
        if (function_exists('openssl_x509_read') && @openssl_x509_read(self::pem($der)) === false) {
            return null;
        }

        return $der;
    }

    /**
     * Whether the bytes have the outer structure of an X.509 certificate: one
     * SEQUENCE with the signed data, the algorithm and the signature, and nothing else.
     */
    private static function isCertificate(string $der): bool
    {
        $outer = self::derElements($der);

        return $outer !== null
            && array_column($outer, 0) === [self::DER_SEQUENCE]
            && array_column(self::derElements($outer[0][1]) ?? [], 0)
                === [self::DER_SEQUENCE, self::DER_SEQUENCE, self::DER_BIT_STRING];
    }

    /**
     * @return list<array{int, string}>|null Tag and content of each element; null when a length does not match.
     */
    private static function derElements(string $bytes): ?array
    {
        $elements = [];
        $position = 0;
        $end = strlen($bytes);

        while ($position < $end) {
            $tag = ord($bytes[$position]);
            $length = ord($bytes[$position + 1] ?? "\xff");
            $position += 2;

            // Long form: the low bits tell how many bytes hold the length.
            if ($length > 0x7f) {
                $size = $length & 0x7f;

                if ($size < 1 || $size > 4 || $position + $size > $end) {
                    return null;
                }

                $length = (int) hexdec(bin2hex(substr($bytes, $position, $size)));
                $position += $size;
            }

            if ($position + $length > $end) {
                return null;
            }

            $elements[] = [$tag, substr($bytes, $position, $length)];
            $position += $length;
        }

        return $elements;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    /**
     * Writes beside the destination and renames, so a failure never leaves a partial file.
     */
    private function save(string $path, string $contents): void
    {
        $directory = dirname($path);
        $temporary = $path . '.tmp';

        if (
            (!is_dir($directory) && !@mkdir($directory, recursive: true) && !is_dir($directory))
            || @file_put_contents($temporary, $contents) !== strlen($contents)
            || !@rename($temporary, $path)
        ) {
            @unlink($temporary);

            throw new RuntimeException("Could not write {$path}. Check the permissions of the directory.");
        }
    }

    /**
     * Every system is shown because the command may run in a container, where the
     * developer's own system is unknown. Paths are relative to the application
     * root, which is the same directory on both sides.
     *
     * @param string $name Differs for each CA, so trusting one application does not replace another.
     */
    private function instructions(Output $output, string $name): void
    {
        $path = self::CERTIFICATE_PATH;
        $commands = [
            'Linux: Debian, Ubuntu' => "sudo cp {$path} /usr/local/share/ca-certificates/{$name}.crt && sudo update-ca-certificates",
            'Linux: Fedora, RHEL' => "sudo cp {$path} /etc/pki/ca-trust/source/anchors/{$name}.crt && sudo update-ca-trust",
            'Linux: Arch' => "sudo trust anchor --store {$path}",
            'macOS' => "sudo security add-trusted-cert -d -r trustRoot -k /Library/Keychains/System.keychain {$path}",
            'Windows' => 'certutil -user -addstore Root ' . str_replace('/', '\\', $path),
        ];

        $output->newLine();
        $output->line('Nothing was installed. To trust this CA, run the command for your system on the machine');
        $output->line("where the browser runs, not in the container, from the application's root directory:");

        foreach ($commands as $system => $command) {
            $output->newLine();
            $output->line($output->style($system, 'yellow'));
            $output->line('  ' . $command);
        }

        $output->newLine();
        $output->line($output->style('Browsers on Linux', 'yellow'));
        $output->line('  Chromium, Chrome and Firefox may ignore the system and use their own stores.');
        $output->line('  Chromium and Chrome (certutil comes from libnss3-tools, nss-tools or nss):');
        $output->line("  certutil -d sql:\$HOME/.pki/nssdb -A -t \"C,,\" -n {$name} -i {$path}");
        $output->line('  Firefox: Settings > Privacy & Security > View Certificates > Authorities > Import');
        $output->newLine();
        $output->line('Restart the browser afterwards.');
    }
}
