<?php

declare(strict_types=1);

namespace Atria\Http;

final class Request
{
    /** @var array<string, string> */
    private array $params = [];

    /** @var array<string, mixed> */
    private array $query = [];

    /** @var array<string, mixed> */
    private array $body = [];

    /** @var array<string, mixed> */
    private array $server = [];

    /** @var array<string, string> */
    private array $cookies = [];

    /** @var array<string, mixed> */
    private array $attributes = [];

    /** @var array<string, UploadedFile|array<mixed>> */
    private array $files = [];

    private string $method = '';
    private string $path = '';

    public static function createFromGlobals(): self
    {
        $request = new self();

        /** @var array<string, mixed> $_SERVER */
        $request->server = $_SERVER;

        /** @var array<string, mixed> $_GET */
        $request->query = $_GET;

        /** @var array<string, string> $_COOKIE */
        $request->cookies = $_COOKIE;

        /** @var array<string, mixed> $_FILES */
        $request->files = self::normalizeFiles($_FILES);

        $serverReqMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $request->method = is_string($serverReqMethod) ? $serverReqMethod : 'GET';

        $serverReqUri = $_SERVER['REQUEST_URI'] ?? null;
        $requestUri = is_string($serverReqUri) ? $serverReqUri : '/';
        $parsedUrl = parse_url($requestUri, PHP_URL_PATH);
        $request->path = is_string($parsedUrl) ? $parsedUrl : '/';

        $serverContentType = $_SERVER['CONTENT_TYPE'] ?? null;
        $contentType = is_string($serverContentType) ? $serverContentType : '';

        if (str_contains($contentType, 'application/json')) {
            $json = file_get_contents('php://input');
            $decoded = $json !== false ? json_decode($json, true) : null;

            /** @var array<string, mixed> $body */
            $body = is_array($decoded) ? $decoded : [];

            $request->body = $body;
        } elseif ($request->method === 'POST') {
            /** @var array<string, mixed> $body */
            $body = $_POST;

            $request->body = $body;
        } else {
            $json = file_get_contents('php://input');
            $decoded = $json !== false ? json_decode($json, true) : null;

            /** @var array<string, mixed> $body */
            $body = is_array($decoded) ? $decoded : [];

            $request->body = $body;
        }

        return $request;
    }

    /**
     * @internal Called by Router with the parameters of the matched route.
     * @param array<string, string> $params
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    /**
     * @return array<string, string>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    public function getParam(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    public function setAttribute(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function getAttribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function getQuery(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->query;
        }
        return $this->query[$key] ?? $default;
    }

    public function queryString(string $key, string $default = ''): string
    {
        $value = $this->getQuery($key, $default);

        return is_string($value) ? $value : $default;
    }

    public function queryOptionalString(string $key): ?string
    {
        $value = trim($this->queryString($key));

        return $value !== '' ? $value : null;
    }

    public function queryBool(string $key, bool $default = false): bool
    {
        $value = $this->getQuery($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public function queryInt(string $key, ?int $default = null, ?int $min = null): ?int
    {
        return $this->valueAsInt($this->getQuery($key), $default, $min);
    }

    /** @return array<int, string> */
    public function queryStringList(string $key): array
    {
        return $this->valueAsStringList($this->getQuery($key));
    }

    public function file(string $key): ?UploadedFile
    {
        $file = $this->files[$key] ?? null;

        return $file instanceof UploadedFile ? $file : null;
    }

    /**
     * @return array<mixed>
     */
    public function files(string $key): array
    {
        $files = $this->files[$key] ?? null;

        return is_array($files) ? $files : [];
    }

    /**
     * @return array<string, UploadedFile|array<mixed>>
     */
    public function allFiles(): array
    {
        return $this->files;
    }

    public function getBody(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->body;
        }
        return $this->body[$key] ?? $default;
    }

    public function bodyString(string $key, string $default = ''): string
    {
        $value = $this->getBody($key, $default);

        return is_string($value) ? $value : $default;
    }

    public function bodyOptionalString(string $key): ?string
    {
        $value = trim($this->bodyString($key));

        return $value !== '' ? $value : null;
    }

    public function bodyBool(string $key, bool $default = false): bool
    {
        $value = $this->getBody($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public function bodyInt(string $key, ?int $default = null, ?int $min = null): ?int
    {
        return $this->valueAsInt($this->getBody($key), $default, $min);
    }

    /**
     * @return array<int, string>
     */
    public function bodyStringList(string $key): array
    {
        return $this->valueAsStringList($this->getBody($key));
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getHeader(string $name): ?string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $this->server[$key] ?? null;
        return is_string($value) ? $value : null;
    }

    public function getCookie(string $name, ?string $default = null): ?string
    {
        $value = $this->cookies[$name] ?? null;
        return is_string($value) ? $value : $default;
    }

    public function isSecure(): bool
    {
        return self::isSecureConnection($this->server);
    }

    /**
     * Whether these server variables, as in $_SERVER, describe an HTTPS request.
     *
     * @internal Used by isSecure() and Session.
     * @param array<mixed> $server
     */
    public static function isSecureConnection(array $server): bool
    {
        $https = $server['HTTPS'] ?? null;

        if ($https === '1') {
            return true;
        }

        if (is_string($https) && $https !== '' && strtolower($https) !== 'off') {
            return true;
        }

        $requestScheme = $server['REQUEST_SCHEME'] ?? null;

        if (is_string($requestScheme) && strtolower($requestScheme) === 'https') {
            return true;
        }

        $forwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;

        if (is_string($forwardedProto) && strtolower(trim(explode(',', $forwardedProto)[0])) === 'https') {
            return true;
        }

        $serverPort = $server['SERVER_PORT'] ?? null;

        return $serverPort === '443' || $serverPort === 443;
    }

    public function isJson(): bool
    {
        return str_contains($this->getHeader('Content-Type') ?? '', 'application/json');
    }

    /**
     * Whether the client names HTML in its Accept header, as browsers do when they
     * open a page. The wildcard that API clients send does not count.
     */
    public function acceptsHtml(): bool
    {
        return stripos($this->getHeader('Accept') ?? '', 'text/html') !== false;
    }

    /**
     * The protocol of the request, such as "HTTP/2.0", or an empty string.
     */
    public function getProtocol(): string
    {
        $protocol = $this->server['SERVER_PROTOCOL'] ?? null;

        return is_string($protocol) ? $protocol : '';
    }

    /**
     * The IP address of the client, or an empty string outside an HTTP request. The
     * server resolves it, also behind a trusted proxy: forwarded headers are not read.
     */
    public function getClientIp(): string
    {
        $address = $this->server['REMOTE_ADDR'] ?? null;

        return is_string($address) ? $address : '';
    }

    private function valueAsInt(mixed $value, ?int $default, ?int $min): ?int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value)) {
            $int = filter_var($value, FILTER_VALIDATE_INT);

            if ($int === false) {
                return null;
            }
        } else {
            return null;
        }

        return $min !== null && $int < $min ? null : $int;
    }

    /** @return array<int, string> */
    private function valueAsStringList(mixed $value): array
    {
        $items = is_array($value) ? $value : [$value];

        return array_values(array_filter(array_map(
            static fn(mixed $item): string => is_string($item) ? trim($item) : '',
            $items,
        ), static fn(string $item): bool => $item !== ''));
    }

    /**
     * @param array<string, mixed> $files
     * @return array<string, UploadedFile|array<mixed>>
     */
    private static function normalizeFiles(array $files): array
    {
        $normalized = [];

        foreach ($files as $key => $file) {
            if (is_array($file)) {
                $normalized[$key] = self::normalizeFile($file);
            }
        }

        return $normalized;
    }

    /**
     * @param array<mixed> $file
     * @return UploadedFile|array<mixed>
     */
    private static function normalizeFile(array $file): UploadedFile|array
    {
        $name = $file['name'] ?? null;
        $type = $file['type'] ?? null;
        $temporaryPath = $file['tmp_name'] ?? null;
        $error = $file['error'] ?? null;
        $size = $file['size'] ?? null;

        if (is_array($name)) {
            return self::normalizeFileTree($name, $type, $temporaryPath, $error, $size);
        }

        return new UploadedFile(
            is_string($name) ? $name : '',
            is_string($type) ? $type : '',
            is_string($temporaryPath) ? $temporaryPath : '',
            is_int($error) ? $error : UPLOAD_ERR_NO_FILE,
            is_int($size) ? $size : 0,
        );
    }

    /**
     * @param array<mixed> $names
     * @return array<mixed>
     */
    private static function normalizeFileTree(
        array $names,
        mixed $types,
        mixed $temporaryPaths,
        mixed $errors,
        mixed $sizes,
    ): array {
        $files = [];

        foreach ($names as $key => $name) {
            $type = is_array($types) ? ($types[$key] ?? null) : null;
            $temporaryPath = is_array($temporaryPaths) ? ($temporaryPaths[$key] ?? null) : null;
            $error = is_array($errors) ? ($errors[$key] ?? null) : null;
            $size = is_array($sizes) ? ($sizes[$key] ?? null) : null;

            if (is_array($name)) {
                $files[$key] = self::normalizeFileTree(
                    $name,
                    $type,
                    $temporaryPath,
                    $error,
                    $size,
                );

                continue;
            }

            $files[$key] = new UploadedFile(
                is_string($name) ? $name : '',
                is_string($type) ? $type : '',
                is_string($temporaryPath) ? $temporaryPath : '',
                is_int($error) ? $error : UPLOAD_ERR_NO_FILE,
                is_int($size) ? $size : 0,
            );
        }

        return $files;
    }
}
