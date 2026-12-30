<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Mercure\Exceptions\MercureTransportException;

/**
 * The default exception handler. An application's own handler can receive it in the
 * constructor and delegate to it.
 *
 * Answers in JSON with the status of the exception: that of an HttpException, 502 for a
 * MercureTransportException and 500 for the others. From 500 up, the exception goes to the log and the client
 * sees only a generic message. An HttpException below 500 in a POST that is not JSON, such as a
 * form, redirects back instead, with the message in the session under "error".
 */
final class HttpExceptionHandler implements ExceptionHandler
{
    /** The client only sees these: the exception goes to the log */
    private const array SERVER_ERRORS = [
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
    ];

    private readonly Session $session;

    /** Receives the session that keeps the message of a refused form; without one, creates it. */
    public function __construct(?Session $session = null)
    {
        $this->session = $session ?? new Session();
    }

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        if ($this->statusCode($exception) >= 500) {
            ExceptionLog::write($exception);
        }

        return $this->respond($exception, $request);
    }

    /**
     * Answers when the registered handler, usually the application's, failed. Logs that failure
     * and the original exception, whatever its status, because it may not have been reported.
     *
     * @internal Used by Atria\System\App.
     */
    public function handleAfterFailure(\Throwable $failure, \Throwable $exception, ?Request $request): Response
    {
        ExceptionLog::write($failure, 'The exception handler failed.');
        ExceptionLog::write($exception, 'Original exception:');

        return $this->respond($exception, $request);
    }

    private function statusCode(\Throwable $exception): int
    {
        return match (true) {
            $exception instanceof MercureTransportException => 502,
            $exception instanceof HttpException => $exception->getStatusCode(),
            default => 500,
        };
    }

    private function respond(\Throwable $exception, ?Request $request): Response
    {
        $statusCode = $this->statusCode($exception);

        if ($statusCode >= 500) {
            return new Response()->json([
                'error' => self::SERVER_ERRORS[$statusCode] ?? self::SERVER_ERRORS[500],
            ], $statusCode);
        }

        if (
            $exception instanceof HttpException
            && $request?->getMethod() === 'POST'
            && !$request->isJson()
        ) {
            $this->session->put('error', $exception->getMessage());
            return new Response()->redirect($this->redirectPath($request));
        }

        $response = new Response()->json([
            'error' => $exception->getMessage(),
        ], $statusCode);

        foreach ($exception instanceof HttpException ? $exception->getHeaders() : [] as $name => $value) {
            $response->setHeader($name, $value);
        }

        return $response;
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
