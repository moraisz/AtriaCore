<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Closure;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

/**
 * Limits the password checks per email + IP and per IP. Never per email alone, because
 * anyone could then lock the account of someone else.
 *
 * The `login_attempts` table has a row per attempt and key. Rows are only deleted by
 * id: deletes by different indexes, in parallel, can deadlock.
 */
final class AttemptLimiter
{
    /** More than the two rows an attempt adds, so the expired ones always run out. */
    private const int EXPIRED_PER_ATTEMPT = 10;

    /**
     * @param Closure(): QueryBuilder $queryBuilderResolver
     */
    public function __construct(
        private Closure $queryBuilderResolver,
        private AuthConfig $config,
    ) {}

    /**
     * Runs the check unless the email + IP or the IP reached its limit. The attempt is
     * recorded first and forgotten only if the check succeeds, which also clears the
     * failures of the email + IP.
     *
     * @param Closure(): bool $check
     * @throws TooManyAttemptsException
     */
    public function check(string $email, string $ip, int $now, Closure $check): bool
    {
        $this->deleteExpired($now);
        $client = $this->client($ip);

        // The separator keeps an empty email from giving the key of the IP
        $emailKey = hash('sha256', strtolower($email) . '|' . $client);
        $ipKey = hash('sha256', $client);

        // Counting only after recording makes parallel attempts see each other: some may
        // be refused below the limit, but none is accepted above it
        $attempts = [$this->record($emailKey, $now), $this->record($ipKey, $now)];
        $retryAfter = max(
            $this->retryAfter($emailKey, $this->config->attemptsPerEmail, $now),
            $this->retryAfter($ipKey, $this->config->attemptsPerIp, $now),
        );

        if ($retryAfter > 0) {
            // Refused attempts do not count, or insisting would never let anyone in
            $this->delete($attempts);

            throw new TooManyAttemptsException($retryAfter);
        }

        if (!$check()) {
            return false;
        }

        $this->delete([
            $attempts[1],
            ...$this->queryBuilder()->select(['id'])->from('login_attempts')->where('key_hash', '=', $emailKey)->execute(),
        ]);

        return true;
    }

    /**
     * What identifies the client in the keys: an IPv4 address, or the /64 prefix of an
     * IPv6 one, because a client usually owns all the addresses of a /64.
     */
    private function client(string $ip): string
    {
        // inet_pton() does not read the zone of a link-local address (fe80::1%eth0)
        $address = explode('%', $ip, 2)[0];

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $bytes = (string) inet_pton($address);

        return str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF")
            ? (string) inet_ntop(substr($bytes, 12))
            : inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * @return array<string, mixed> The row, with its id.
     */
    private function record(string $key, int $now): array
    {
        return $this->queryBuilder()
            ->insertInto('login_attempts', ['key_hash', 'attempted_at'])
            ->values([$key, $this->databaseTimestamp($now)])
            ->execute()[0] ?? [];
    }

    /**
     * Seconds until the key is below its limit, or 0 when the attempt just recorded fits.
     */
    private function retryAfter(string $key, int $limit, int $now): int
    {
        // Newest first: the row after the limit is the one that has to leave the window
        $blocking = $this->queryBuilder()
            ->select(['attempted_at'])
            ->from('login_attempts')
            ->where('key_hash', '=', $key)
            ->where('attempted_at', '>', $this->databaseTimestamp($now - $this->config->attemptsWindow))
            ->orderBy('attempted_at', 'DESC')
            ->limit(1)
            ->offset($limit)
            ->first()['attempted_at'] ?? null;

        return is_string($blocking)
            ? max(1, (int) strtotime($blocking . ' UTC') + $this->config->attemptsWindow - $now)
            : 0;
    }

    private function deleteExpired(int $now): void
    {
        $this->delete(
            $this->queryBuilder()
                ->select(['id'])
                ->from('login_attempts')
                ->where('attempted_at', '<=', $this->databaseTimestamp($now - $this->config->attemptsWindow))
                ->orderBy('attempted_at')
                ->limit(self::EXPIRED_PER_ATTEMPT)
                ->execute(),
        );
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function delete(array $rows): void
    {
        foreach ($rows as $row) {
            // MySQL reads an inserted row back, and a parallel success may have deleted it
            if (isset($row['id'])) {
                $this->queryBuilder()->deleteFrom('login_attempts')->where('id', '=', $row['id'])->execute();
            }
        }
    }

    private function queryBuilder(): QueryBuilder
    {
        return ($this->queryBuilderResolver)();
    }

    private function databaseTimestamp(int $unixTimestamp): string
    {
        return gmdate('Y-m-d H:i:s', $unixTimestamp);
    }
}
