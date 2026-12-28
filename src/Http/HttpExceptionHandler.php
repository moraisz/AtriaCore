<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\Modules\Csrf\Exceptions\CsrfTokenValidationException;
use Atria\Http\Exceptions\HttpException;
use Atria\Modules\Mercure\Exceptions\MercureTransportException;
use Atria\Modules\Csrf\CsrfManager;

final class HttpExceptionHandler
{
    /** The client only sees these: the exception goes to the log */
    private const array SERVER_ERRORS = [
        500 => 'Internal Server Error',
        502 => 'Bad Gateway',
        503 => 'Service Unavailable',
        504 => 'Gateway Timeout',
    ];

    private readonly Session $session;

    public function __construct(private readonly CsrfManager $csrfManager, ?Session $session = null)
    {
        $this->session = $session ?? new Session();
    }

    public function handle(\Throwable $exception, ?Request $request): Response
    {
        $statusCode = match (true) {
            $exception instanceof MercureTransportException => 502,
            $exception instanceof HttpException => $exception->getStatusCode(),
            default => 500,
        };

        if ($statusCode >= 500) {
            error_log($this->describe($exception));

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

        if (
            $exception instanceof CsrfTokenValidationException
            && $request?->isJson()
        ) {
            $response->setHeader('X-CSRF-Token', $this->csrfManager->rotateToken());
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
        if (is_string($refererPath) && str_starts_with($refererPath, '/') && !str_starts_with($refererPath, '//')) {
            return $refererPath;
        }

        return $request->getPath() === '/logout' ? '/' : $request->getPath();
    }
}
