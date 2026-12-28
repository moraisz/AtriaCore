<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Mercure\Exceptions\MercureTransportException;

final class HttpExceptionHandler
{
    private readonly Session $session;

    public function __construct(?Session $session = null)
    {
        $this->session = $session ?? new Session();
    }

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        if ($exception instanceof MercureTransportException) {
            return new Response()->json([
                'error' => $exception->getMessage(),
            ], 502);
        }

        if (
            $exception instanceof HttpException
            && $request?->getMethod() === 'POST'
            && !$request->isJson()
        ) {
            $this->session->put('error', $exception->getMessage());
            return new Response()->redirect($this->redirectPath($request));
        }

        $statusCode = $exception instanceof HttpException ? $exception->getStatusCode() : 500;

        return new Response()->json([
            'error' => $statusCode === 500 ? 'Internal Server Error' : $exception->getMessage(),
        ], $statusCode);
    }

    private function redirectPath(Request $request): string
    {
        $refererPath = parse_url($request->getHeader('Referer') ?? '', PHP_URL_PATH);
        if (is_string($refererPath) && $this->isLocalPath($refererPath)) {
            return $refererPath;
        }

        $path = $request->getPath();

        return $path !== '/logout' && $this->isLocalPath($path) ? $path : '/';
    }

    /**
     * Browsers read "//host" and "/\host" as another site.
     */
    private function isLocalPath(string $path): bool
    {
        return str_starts_with($path, '/') && !str_contains($path, '//') && !str_contains($path, '\\');
    }
}
