<?php

declare(strict_types=1);

namespace Atria\Modules\Mercure;

use Atria\Modules\Mercure\Exceptions\MercureTransportException;

/** Publishes updates to the Mercure hub that runs inside FrankenPHP, without an HTTP request. */
final readonly class MercurePublisher
{
    /** @var \Closure(array<int, string>|string, string, bool, ?string, ?string, ?int): string */
    private \Closure $publisher;

    /**
     * Refuses to be created with Mercure disabled, so injecting the publisher then fails.
     *
     * @param (callable(array<int, string>|string, string, bool, ?string, ?string, ?int): string)|null $publisher
     *     mercure_publish() by default.
     * @throws \RuntimeException When Mercure is disabled.
     */
    public function __construct(MercureConfig $config, ?callable $publisher = null)
    {
        $config->assertEnabled();
        $this->publisher = $publisher !== null ? $publisher(...) : $this->defaultPublisher(...);
    }

    /**
     * Sends an update to whoever is subscribed to one of the topics.
     *
     * @param array<int, string>|string $topics
     * @param bool $private Whether only subscribers with a token for the topic receive it.
     * @param string|null $id Identifier of the update; the hub creates one by default.
     * @param string|null $type Name of the event in the browser; "message" by default.
     * @param int|null $retry Milliseconds the browser waits before it reconnects.
     * @throws MercureTransportException When publishing fails, or outside FrankenPHP.
     */
    public function publish(
        array|string $topics,
        string $data = '',
        bool $private = false,
        ?string $id = null,
        ?string $type = null,
        ?int $retry = null,
    ): void {
        try {
            ($this->publisher)(
                $topics,
                $data,
                $private,
                $id,
                $type,
                $retry,
            );
        } catch (MercureTransportException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new MercureTransportException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @param array<int, string>|string $topics
     */
    private function defaultPublisher(
        array|string $topics,
        string $data,
        bool $private,
        ?string $id,
        ?string $type,
        ?int $retry,
    ): string {
        if (!function_exists('mercure_publish')) {
            throw new MercureTransportException(
                'mercure_publish() is not available. Make sure Mercure publishing runs inside FrankenPHP.',
            );
        }

        return mercure_publish($topics, $data, $private, $id, $type, $retry);
    }
}
