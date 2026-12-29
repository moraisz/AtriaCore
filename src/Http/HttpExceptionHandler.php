<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\Http\Contracts\ExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Mercure\Exceptions\MercureTransportException;

/**
 * The default exception handler. An application's own handler can receive it in the
 * constructor and delegate to it.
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

    public function __construct(?Session $session = null)
    {
        $this->session = $session ?? new Session();
    }

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        if ($this->statusCode($exception) >= 500) {
            error_log($this->describe($exception));
        }

        return $this->respond($exception, $request);
    }

    /**
     * Answers when the application's handler failed. Logs that failure and the original
     * exception, whatever its status, because the application had no chance to report it.
     *
     * @internal Used by Atria\System\App.
     */
    public function handleAfterFailure(\Throwable $failure, \Throwable $exception, ?Request $request): Response
    {
        error_log("The application's exception handler failed. {$this->describe($failure)}");
        error_log("Original exception: {$this->describe($exception)}");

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

    /**
     * Describes the exception and what caused it. getTraceAsString() is not used because it
     * includes the arguments of the calls, which may be passwords or tokens.
     */
    private function describe(\Throwable $exception): string
    {
        $description = sprintf(
            '%s: %s in %s:%d',
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
        );

        foreach ($exception->getTrace() as $index => $frame) {
            $description .= sprintf(
                "\n#%d %s: %s%s%s()",
                $index,
                isset($frame['file'], $frame['line']) ? "{$frame['file']}:{$frame['line']}" : '[internal function]',
                $frame['class'] ?? '',
                $frame['type'] ?? '',
                $frame['function'],
            );
        }

        $previous = $exception->getPrevious();

        return $previous === null ? $description : "$description\nCaused by {$this->describe($previous)}";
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
