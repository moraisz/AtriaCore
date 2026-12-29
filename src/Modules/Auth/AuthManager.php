<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use Closure;
use Atria\Database\QueryBuilders\SqlQueryBuilder;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Exceptions\QueryException;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\Auth\Contracts\PasswordHasher;
use Atria\Modules\Auth\Data\AuthenticatedPrincipal;
use Atria\Modules\Auth\Exceptions\AuthenticationException;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Exceptions\InvalidPasswordException;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

/**
 * Identifies users by a random token in one cookie. The `logins` table has a row
 * per active login, with only the hash of its token; deleting the row revokes the
 * login from the next request on. Dates are stored in UTC.
 */
final readonly class AuthManager
{
    use AuthTables;

    private const int USER_AGENT_LENGTH = 255;
    private const int EMAIL_LENGTH = 100;
    private const int NAME_LENGTH = 100;

    private AttemptLimiter $attemptLimiter;

    /**
     * Runs no query: the resolver gives a new query builder for each one, when needed.
     *
     * @param Closure(): QueryBuilder $queryBuilderResolver
     * @param (Closure(): int)|null $clock Current Unix time; time() by default.
     *
     * @internal Created by Config.
     */
    public function __construct(
        Closure $queryBuilderResolver,
        private AuthConfig $config,
        private PasswordHasher $passwordHasher = new NativePasswordHasher(),
        private ?Closure $clock = null,
    ) {
        $this->queryBuilderResolver = $queryBuilderResolver;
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
        // Databases refuse a query with invalid UTF-8 or a null byte, and no account has them
        $row = $this->isText($email) ? $this->findByEmail($email) : null;
        $storedHash = is_string($row['password_hash'] ?? null) ? $row['password_hash'] : '';

        // Without a user the password is checked all the same, so the response
        // time does not tell whether the email has an account.
        // The stored email counts for the limits, because the collation of the database
        // may match other spellings, and each one would have a limit of its own
        $valid = $this->checkPassword(
            $request,
            is_string($row['email'] ?? null) ? $row['email'] : $email,
            $password,
            $storedHash !== '' ? $storedHash : $this->passwordHasher->unknownUserHash(),
        );
        $user = $row !== null ? $this->principalFromRow($row) : null;

        if (!$valid || $storedHash === '' || $user === null) {
            throw new InvalidCredentialsException();
        }

        $newHash = $this->passwordHasher->needsRehash($storedHash) ? $this->passwordHasher->hash($password) : null;

        [$token, $expiresAt] = $this->withCurrentPassword(
            $user->id,
            $password,
            $storedHash,
            $newHash,
            fn(): array => $this->createLogin($user, $request),
        );
        // Only after the commit, or a failure would replace a good cookie by a useless one
        $this->setCookie($response, $token, $expiresAt);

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
        // With /u, "." is a whole character
        if (!$this->isText($name) || preg_match('/^.{0,' . self::NAME_LENGTH . '}$/Dsu', $name) !== 1) {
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
        [$token, $expiresAt] = $this->createLogin($user, $request);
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
        $query = $this->queryBuilder();

        if ($query instanceof SqlQueryBuilder) {
            // Planning this join costs PostgreSQL several times more than running it
            $query->prepared();
        }

        $row = $query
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
            $this->deleteLogins($this->selectLogins()->where('token_hash', '=', $this->hashToken($token)));
        }

        $this->clearCookie($response);
    }

    /**
     * Changes the password of the request's user and ends their other logins, or does
     * neither. Of simultaneous changes from the same password, only one is accepted.
     *
     * @throws AuthenticationException When the request has no valid login.
     * @throws InvalidPasswordException When the new password does not satisfy the rule.
     * @throws InvalidCredentialsException When the current password is wrong.
     * @throws TooManyAttemptsException
     */
    public function changePassword(
        Request $request,
        #[\SensitiveParameter]
        string $current,
        #[\SensitiveParameter]
        string $new,
    ): void {
        $user = $this->requireUser($request);
        new PasswordRule($this->config->passwordMinLength)->check($new);

        $storedHash = $this->storedHash($user->id);

        // Outside the transaction, which would hide the attempt from parallel ones and
        // forget it on a rollback
        if (!$this->checkPassword($request, $user->email, $current, $storedHash)) {
            throw new InvalidCredentialsException();
        }

        $this->withCurrentPassword(
            $user->id,
            $current,
            $storedHash,
            $this->passwordHasher->hash($new),
            fn() => $this->deleteOtherLogins($user->id, $request),
        );
    }

    /**
     * Ends the logins of the request's user, except the one of the request.
     *
     * @throws AuthenticationException When the request has no valid login.
     */
    public function logoutOthers(Request $request): void
    {
        $this->deleteOtherLogins($this->requireUser($request)->id, $request);
    }

    /**
     * Ends all the logins of the user.
     */
    public function logoutEverywhere(int $userId): void
    {
        $this->deleteLogins($this->selectLogins()->where('user_id', '=', $userId));
    }

    /** Where to send a visitor who needs a login: `redirect_guest_to` of config/auth.php. */
    public function redirectGuestTo(): string
    {
        return $this->config->redirectGuestTo;
    }

    /**
     * Where to send a user who already has a login: `redirect_authenticated_to` of config/auth.php.
     */
    public function redirectAuthenticatedTo(): string
    {
        return $this->config->redirectAuthenticatedTo;
    }

    /**
     * @return array{string, int} The token of the login and when it expires.
     */
    private function createLogin(AuthenticatedPrincipal $user, Request $request): array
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

        return [$token, $expiresAt];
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

    /**
     * Runs the callback, and stores the new hash if there is one, in a transaction where
     * the password that was checked is still the one of the user. Without this, someone
     * entering with the old password during a change could keep a login after it.
     *
     * @template T
     * @param Closure(): T $callback
     * @return T
     * @throws InvalidCredentialsException When the password changed after the check.
     */
    private function withCurrentPassword(
        int $userId,
        #[\SensitiveParameter]
        string $password,
        string $checkedHash,
        ?string $newHash,
        Closure $callback,
    ): mixed {
        return $this->queryBuilder()->transaction(function () use ($userId, $password, $checkedHash, $newHash, $callback): mixed {
            // Changes nothing, but locks the row in every database: from here on, changes and
            // entries of this user wait for each other, and the hash read next is the latest
            $this->queryBuilder()->update('users')->set(['id' => $userId])->where('id', '=', $userId)->execute();
            $storedHash = $this->storedHash($userId);

            // Another hash may be of the same password, updated by a parallel entry
            if ($storedHash !== $checkedHash && !$this->passwordHasher->verify($password, $storedHash)) {
                throw new InvalidCredentialsException();
            }

            if ($newHash !== null) {
                $this->queryBuilder()
                    ->update('users')
                    ->set(['password_hash' => $newHash])
                    ->where('id', '=', $userId)
                    ->execute();
            }

            return $callback();
        });
    }

    /** Whether every database accepts it as text: valid UTF-8 without null bytes. */
    private function isText(string $value): bool
    {
        return preg_match('//u', $value) === 1 && !str_contains($value, "\0");
    }

    /** @return array<string, mixed>|null */
    private function findByEmail(string $email): ?array
    {
        return $this->queryBuilder()
            ->select(['id', 'name', 'email', 'password_hash'])
            ->from('users')
            ->where('email', '=', $email)
            ->first();
    }

    /** The hash of the user's password, or '' without one, which no password matches. */
    private function storedHash(int $userId): string
    {
        $hash = $this->queryBuilder()
            ->select(['password_hash'])
            ->from('users')
            ->where('id', '=', $userId)
            ->first()['password_hash'] ?? null;

        return is_string($hash) ? $hash : '';
    }

    /**
     * @throws AuthenticationException
     */
    private function requireUser(Request $request): AuthenticatedPrincipal
    {
        return $this->authenticate($request) ?? throw new AuthenticationException('Unauthenticated.');
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function deleteExpiredLogins(int $userId, int $now): void
    {
        $limits = ['expires_at' => $now, 'last_used_at' => $now - $this->config->loginIdleSeconds];

        foreach ($limits as $column => $limit) {
            $this->deleteLogins(
                $this->selectLogins()
                    ->where('user_id', '=', $userId)
                    ->where($column, '<=', $this->databaseTimestamp($limit)),
            );
        }
    }

    private function deleteOtherLogins(int $userId, Request $request): void
    {
        $this->deleteLogins(
            $this->selectLogins()
                ->where('user_id', '=', $userId)
                ->where('token_hash', '!=', $this->hashToken((string) $this->token($request))),
        );
    }

    private function selectLogins(): QueryBuilder
    {
        return $this->queryBuilder()->select(['id'])->from('logins');
    }

    private function deleteLogins(QueryBuilder $logins): void
    {
        $this->deleteById('logins', $logins->execute());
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
}
