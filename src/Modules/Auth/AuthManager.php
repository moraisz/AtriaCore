<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Closure;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Exceptions\QueryException;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\Auth\Data\AuthenticatedPrincipal;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

/**
 * Identifies users by a random token in one cookie. The `logins` table has a row
 * per active login, with only the hash of its token; deleting the row revokes the
 * login from the next request on. Dates are stored in UTC.
 */
final class AuthManager
{
    private const int USER_AGENT_LENGTH = 255;
    private const int EMAIL_LENGTH = 100;
    private const int NAME_LENGTH = 100;

    private readonly AttemptLimiter $attemptLimiter;

    /**
     * @param Closure(): QueryBuilder $queryBuilderResolver
     * @param (Closure(): int)|null $clock Current Unix time; time() by default.
     */
    public function __construct(
        private Closure $queryBuilderResolver,
        private AuthConfig $config,
        private PasswordHasher $passwordHasher = new PasswordHasher(),
        private ?Closure $clock = null,
    ) {
        $this->attemptLimiter = new AttemptLimiter($queryBuilderResolver, $config);
    }

    /**
     * Checks the credentials and creates a login, whose cookie goes in the response.
     *
     * @throws InvalidCredentialsException
     * @throws TooManyAttemptsException
     */
    public function attempt(
        Request $request,
        Response $response,
        string $email,
        #[\SensitiveParameter]
        string $password,
    ): AuthenticatedPrincipal {
        $row = $this->queryBuilder()
            ->select(['id', 'name', 'email', 'password_hash'])
            ->from('users')
            ->where('email', '=', $email)
            ->first();

        $storedHash = is_string($row['password_hash'] ?? null) ? $row['password_hash'] : '';

        // Without a user the password is checked all the same, so the response
        // time does not tell whether the email has an account
        // The stored email counts for the limits, because the collation of the database
        // may match other spellings, and each one would have a limit of its own
        $valid = $this->checkPassword(
            $request,
            is_string($row['email'] ?? null) ? $row['email'] : $email,
            $password,
            $storedHash !== '' ? $storedHash : PasswordHasher::UNKNOWN_USER_HASH,
        );
        $user = $row !== null ? $this->principalFromRow($row) : null;

        if (!$valid || $storedHash === '' || $user === null) {
            throw new InvalidCredentialsException();
        }

        if ($this->passwordHasher->needsRehash($storedHash)) {
            // The old hash in the condition keeps a password changed meanwhile
            $this->queryBuilder()
                ->update('users')
                ->set(['password_hash' => $this->passwordHasher->hash($password)])
                ->where('id', '=', $user->id)
                ->where('password_hash', '=', $storedHash)
                ->execute();
        }

        $this->login($user, $request, $response);

        return $user;
    }

    /**
     * Creates a user, without a login. The message of the exception is for the visitor.
     *
     * @throws HttpException 422 when the data is invalid or the email already has an account.
     */
    public function register(
        string $name,
        string $email,
        #[\SensitiveParameter]
        string $password,
    ): AuthenticatedPrincipal {
        // With /u, "." is a whole character and invalid UTF-8 does not match
        if (preg_match('/^.{0,' . self::NAME_LENGTH . '}$/Dsu', $name) !== 1) {
            throw new HttpException('The name must be valid text of at most ' . self::NAME_LENGTH . ' characters.', 422);
        }

        // A valid email is ASCII, so its bytes are its characters
        if (filter_var($email, FILTER_VALIDATE_EMAIL) !== $email) {
            throw new HttpException('The email address is invalid.', 422);
        }

        if (strlen($email) > self::EMAIL_LENGTH) {
            throw new HttpException('The email address must have at most ' . self::EMAIL_LENGTH . ' characters.', 422);
        }

        new PasswordRule($this->config->passwordMinLength)->check($password);

        try {
            $row = $this->queryBuilder()
                ->insertInto('users', ['name', 'email', 'password_hash'])
                ->values([$name, $email, $this->passwordHasher->hash($password)])
                ->execute()[0] ?? [];
        } catch (QueryException $e) {
            // Checking before inserting would let two simultaneous registrations through
            throw $e->isUniqueViolation()
                ? new HttpException('This email address already has an account.', 422)
                : $e;
        }

        return $this->principalFromRow($row)
            ?? throw new \RuntimeException('The database did not return the registered user.');
    }

    /**
     * Creates a login for a user whose identity was already verified.
     */
    public function login(AuthenticatedPrincipal $user, Request $request, Response $response): void
    {
        $now = $this->now();
        $expiresAt = $now + $this->config->loginMaxSeconds;
        $token = bin2hex(random_bytes(32));

        $this->deleteExpiredLogins($user->id, $now);

        $this->queryBuilder()
            ->insertInto('logins', ['user_id', 'token_hash', 'user_agent', 'last_used_at', 'expires_at', 'created_at'])
            ->values([
                $user->id,
                $this->hashToken($token),
                $this->userAgent($request),
                $this->databaseTimestamp($now),
                $this->databaseTimestamp($expiresAt),
                $this->databaseTimestamp($now),
            ])
            ->execute();

        $this->setCookie($response, $token, $expiresAt);
    }

    /**
     * The user of the request's login, or null when there is none, it expired or
     * was revoked, or the user no longer exists.
     */
    public function authenticate(Request $request): ?AuthenticatedPrincipal
    {
        $token = $this->token($request);

        if ($token === null) {
            return null;
        }

        $now = $this->now();
        $row = $this->queryBuilder()
            ->select(['logins.id AS login_id', 'logins.last_used_at', 'users.id', 'users.name', 'users.email'])
            ->from('logins')
            ->join('users', 'users.id', '=', 'logins.user_id')
            ->where('logins.token_hash', '=', $this->hashToken($token))
            ->where('logins.expires_at', '>', $this->databaseTimestamp($now))
            ->where('logins.last_used_at', '>', $this->databaseTimestamp($now - $this->config->loginIdleSeconds))
            ->first();

        $user = $row !== null ? $this->principalFromRow($row) : null;

        if ($row === null || $user === null) {
            return null;
        }

        $this->recordUse($row, $now);

        return $user;
    }

    /**
     * Ends the login of the request and clears its cookie.
     */
    public function logout(Request $request, Response $response): void
    {
        $token = $this->token($request);

        if ($token !== null) {
            $this->queryBuilder()
                ->deleteFrom('logins')
                ->where('token_hash', '=', $this->hashToken($token))
                ->execute();
        }

        $this->clearCookie($response);
    }

    /**
     * Makes the browser drop the cookie of a login that authenticate() refused, so
     * its next requests do not cost a query.
     */
    public function clearInvalidCookie(Request $request, Response $response): void
    {
        if ($request->getCookie($this->config->loginCookie) !== null) {
            $this->clearCookie($response);
        }
    }

    public function redirectGuestTo(): string
    {
        return $this->config->redirectGuestTo;
    }

    public function redirectAuthenticatedTo(): string
    {
        return $this->config->redirectAuthenticatedTo;
    }

    /**
     * Every password a request sends is checked here, so that all of them count for the
     * same limits.
     *
     * @param string $email As stored in the database, when the account exists.
     * @throws TooManyAttemptsException
     */
    private function checkPassword(
        Request $request,
        string $email,
        #[\SensitiveParameter]
        string $password,
        string $storedHash,
    ): bool {
        return $this->attemptLimiter->check(
            $email,
            $request->getClientIp(),
            $this->now(),
            fn(): bool => $this->passwordHasher->verify($password, $storedHash),
        );
    }

    private function queryBuilder(): QueryBuilder
    {
        return ($this->queryBuilderResolver)();
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function deleteExpiredLogins(int $userId, int $now): void
    {
        $limits = ['expires_at' => $now, 'last_used_at' => $now - $this->config->loginIdleSeconds];

        foreach ($limits as $column => $limit) {
            $this->queryBuilder()
                ->deleteFrom('logins')
                ->where('user_id', '=', $userId)
                ->where($column, '<=', $this->databaseTimestamp($limit))
                ->execute();
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function recordUse(array $row, int $now): void
    {
        $limit = $this->databaseTimestamp($now - AuthConfig::LAST_USE_INTERVAL_SECONDS);

        if ($row['last_used_at'] > $limit) {
            return;
        }

        // The condition is repeated so that only one of several parallel requests writes
        $this->queryBuilder()
            ->update('logins')
            ->set(['last_used_at' => $this->databaseTimestamp($now)])
            ->where('id', '=', $row['login_id'])
            ->where('last_used_at', '<=', $limit)
            ->execute();
    }

    private function token(Request $request): ?string
    {
        $token = $request->getCookie($this->config->loginCookie);

        return $token !== '' ? $token : null;
    }

    private function hashToken(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Only printable ASCII, because databases refuse invalid UTF-8, and no longer
     * than the column.
     */
    private function userAgent(Request $request): ?string
    {
        $userAgent = $request->getHeader('User-Agent');

        return $userAgent === null
            ? null
            : substr((string) preg_replace('/[^\x20-\x7E]/', '?', $userAgent), 0, self::USER_AGENT_LENGTH);
    }

    private function setCookie(Response $response, #[\SensitiveParameter] string $token, int $expiresAt): void
    {
        $response->setCookie(
            $this->config->loginCookie,
            $token,
            $expiresAt,
            secure: $this->config->cookieSecure,
            sameSite: $this->config->cookieSameSite,
        );
    }

    private function clearCookie(Response $response): void
    {
        $this->setCookie($response, '', 1);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function principalFromRow(array $row): ?AuthenticatedPrincipal
    {
        $userId = $row['id'] ?? null;
        $email = $row['email'] ?? null;
        $name = $row['name'] ?? null;

        if (!is_numeric($userId) || !is_string($email) || $email === '') {
            return null;
        }

        return new AuthenticatedPrincipal((int) $userId, $email, is_string($name) ? $name : null);
    }

    private function databaseTimestamp(int $unixTimestamp): string
    {
        return gmdate('Y-m-d H:i:s', $unixTimestamp);
    }
}
