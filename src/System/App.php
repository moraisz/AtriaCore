<?php

declare(strict_types=1);

namespace Atria\System;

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

final class App
{
    private Config $config;
    private Router $router;
    private Container $container;
    private readonly WorkerRuntime $workerRuntime;

    /**
     * @param WorkerRuntime|null $workerRuntime Internal: replaced only by the Core's own tests.
     */
    public function __construct(private readonly string $configPath, ?WorkerRuntime $workerRuntime = null)
    {
        $this->workerRuntime = $workerRuntime ?? new FrankenPhpWorkerRuntime();
    }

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

    // handler function for FrankenPHP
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
            $this->handleException($e, $request)->send();
        } finally {
            // The session starts lazily (Atria\Http\Session); close it if this request used it.
            new Session()->close();

            $this->container->flushRequestScope();
            gc_collect_cycles();
        }
    }

    /**
     * A failure of the application's handler must not lose the original exception
     * nor stop the worker, so the default handler takes over.
     */
    private function handleException(\Throwable $exception, ?Request $request): Response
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

            return $handler->handle($exception, $request);
        } catch (\Throwable $failure) {
            // The unfinished output of the handler would be sent before the response
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }

            // Not from the container, which may be what failed
            return new HttpExceptionHandler()->handleAfterFailure($failure, $exception, $request);
        }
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
