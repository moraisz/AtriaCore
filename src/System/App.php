<?php

declare(strict_types=1);

namespace Atria\System;

use Atria\Http\ExceptionLog;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Contracts\ExceptionHandler;
use Atria\System\Container;
use Atria\System\Config;
use Atria\Http\Router;
use Atria\Http\Session;
use Atria\System\Contracts\WorkerRuntime;
use Atria\Cli\AbstractClasses\Command;
use Atria\Cli\Output;
use Atria\Cli\CommandRunner;

/**
 * The application: public/index.php calls run() to answer HTTP requests, and the CLI calls
 * handleCommand().
 */
final class App
{
    private Config $config;
    private Router $router;
    private Container $container;
    private readonly WorkerRuntime $workerRuntime;

    /**
     * Only stores the arguments; the configuration is loaded by run() or handleCommand().
     *
     * @param string $configPath The directory of the configuration files.
     * @param WorkerRuntime|null $workerRuntime Internal: replaced only by the Core's own tests.
     */
    public function __construct(private readonly string $configPath, ?WorkerRuntime $workerRuntime = null)
    {
        $this->workerRuntime = $workerRuntime ?? new FrankenPhpWorkerRuntime();
    }

    /**
     * Loads the configuration and answers the current request or, in worker mode, one request
     * after another, until the server stops the worker or it reaches `max_requests`.
     *
     * An exception thrown while a request is handled becomes a response. One thrown while the
     * configuration is loaded is not caught.
     */
    public function run(): void
    {
        $this->container = new Container();
        $this->container->singleton(Container::class, fn() => $this->container);
        $this->container->singleton(WorkerRuntime::class, fn() => $this->workerRuntime);
        $this->router = new Router($this->container);

        $this->config = new Config($this->configPath);
        $this->config->configureApp($this->container, $this->router);
        $this->container->singleton(Config::class, fn() => $this->config);

        if ($this->isFrankenPhpWorkerMode()) {
            $this->runWorkerMode();
        } else {
            $this->handleRequest();
        }
    }

    /**
     * Checks whether FrankenPHP worker mode is configured
     */
    private function isFrankenPhpWorkerMode(): bool
    {
        /** @var array{worker_mode: bool, max_requests: int} $frankenConfig */
        $frankenConfig = $this->config->getFrankenConfig();

        $workerMode = filter_var($frankenConfig['worker_mode'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return (bool) $workerMode;
    }

    /**
     * Runs the FrankenPHP worker loop
     */
    private function runWorkerMode(): void
    {
        /** @var array{worker_mode: bool, max_requests: int} $frankenConfig */
        $frankenConfig = $this->config->getFrankenConfig();

        $maxRequestsValue = $frankenConfig['max_requests'];
        $maxRequests = (int) $maxRequestsValue;

        // main loop to handle requests with FrankenPHP Worker mode
        for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
            $keepRunning = $this->workerRuntime->handle(function (): void {
                $this->handleRequest();
            });

            if (!$keepRunning) {
                break;
            }
        }
    }

    /**
     * Answers one request and clears its state, even when it fails.
     */
    private function handleRequest(): void
    {
        $request = null;

        try {
            // get all request data
            $request = Request::createFromGlobals();

            // dispatch and get response
            $response = $this->router->run($request);

            // send response
            $response->send();
        } catch (\Throwable $e) {
            $this->answerException($e, $request);
        } finally {
            $this->closeSession();
            $this->container->flushRequestScope();
            gc_collect_cycles();
        }
    }

    /**
     * The session starts lazily (Atria\Http\Session); closes it if this request used it. The
     * response was already sent, so a session that cannot be saved is only logged, and the
     * rest of the cleanup still runs.
     */
    private function closeSession(): void
    {
        try {
            new Session()->close();
        } catch (\Throwable $failure) {
            ExceptionLog::write($failure, 'The session could not be closed.');
        }
    }

    /**
     * Neither a failure of the registered handler nor one of the default may stop the worker
     * or leave the client without a response.
     */
    private function answerException(\Throwable $exception, ?Request $request): void
    {
        $bufferLevel = ob_get_level();

        try {
            $handler = $this->container->make(ExceptionHandler::class);

            if (!$handler instanceof ExceptionHandler) {
                throw new \RuntimeException(sprintf(
                    '%s must implement %s.',
                    get_debug_type($handler),
                    ExceptionHandler::class,
                ));
            }

            $handler->handle($exception, $request)->send();
        } catch (\Throwable $failure) {
            $this->discardOutput($bufferLevel);

            try {
                // Not from the container, which may be what failed
                new HttpExceptionHandler()->handleAfterFailure($failure, $exception, $request)->send();
            } catch (\Throwable $defaultFailure) {
                $this->discardOutput($bufferLevel);
                ExceptionLog::write($defaultFailure, 'The default exception handler failed too.');
                $this->answerGenericError();
            }
        }
    }

    /**
     * The unfinished output of a handler would be sent before the response.
     */
    private function discardOutput(int $bufferLevel): void
    {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
    }

    /**
     * Depends on nothing that can fail: Response::send() does when the headers were already sent.
     */
    private function answerGenericError(): void
    {
        if (!headers_sent()) {
            // Those of the response that failed do not describe this one
            header_remove();
            http_response_code(500);
            header('Content-Type: application/json');
        }

        echo '{"error":"Internal Server Error"}';
    }

    /**
     * Runs an `atria` command from the command line arguments.
     *
     * @param list<string>|null $argv Defaults to $_SERVER['argv'].
     * @param Output|null $output Defaults to STDOUT/STDERR; inject one to capture the output.
     * @return int Exit code.
     */
    public function handleCommand(?array $argv = null, ?Output $output = null): int
    {
        $this->container = new Container();
        $this->container->singleton(Container::class, fn() => $this->container);

        $output ??= new Output();
        $this->container->singleton(Output::class, static fn(): Output => $output);

        /** @var list<string> $arguments */
        $arguments = $argv ?? $_SERVER['argv'] ?? [];

        try {
            $this->config = new Config($this->configPath);
            $this->config->configureCli($this->container);

            $terminal = $this->container->make(CommandRunner::class);

            if (!$terminal instanceof CommandRunner) {
                throw new \RuntimeException('Invalid terminal binding.');
            }
        } catch (\Throwable $e) {
            // The application could not boot (missing environment, bad config): no command can run.
            $output->error('Could not load the application configuration: ' . $e->getMessage());

            if (in_array('-v', $arguments, true) || in_array('--verbose', $arguments, true)) {
                $output->line($output->style($e->getTraceAsString(), 'dim'));
            }

            return Command::FAILURE;
        }

        return $terminal->run($arguments);
    }
}
