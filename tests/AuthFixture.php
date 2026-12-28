<?php

declare(strict_types=1);

use Atria\Database\Connections\SqliteConnection;
use Atria\Database\Contracts\QueryBuilder;
use Atria\Database\Migrator;
use Atria\Database\QueryBuilders\SqliteQueryBuilder;
use Atria\Database\Schema\Grammars\SqliteSchemaGrammar;
use Atria\Database\Schema\Schema;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\Auth\AuthConfig;
use Atria\Modules\Auth\AuthManager;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;
use Atria\Modules\Auth\PasswordHasher;

/**
 * An AuthManager on a real database, with a clock the test can move. Uses a new
 * SQLite database with the Auth migrations unless it receives a query builder.
 */
final class AuthFixture
{
    public int $now = 1_800_000_000;
    public readonly AuthManager $manager;

    /** @var Closure(): QueryBuilder */
    private Closure $queryBuilder;

    /** @param (Closure(): QueryBuilder)|null $queryBuilder */
    public function __construct(
        PasswordHasher $passwordHasher = new PasswordHasher(),
        ?Closure $queryBuilder = null,
        ?AuthConfig $config = null,
    ) {
        if ($queryBuilder === null) {
            $connection = new SqliteConnection(['database' => ':memory:']);
            $queryBuilder = static fn(): QueryBuilder => new SqliteQueryBuilder($connection);
            new Migrator(
                $queryBuilder(),
                new Schema($connection, new SqliteSchemaGrammar()),
                dirname(__DIR__) . '/src/Modules/Auth/Migrations',
            )->run();
        }

        $this->queryBuilder = $queryBuilder;
        $this->manager = new AuthManager($queryBuilder, $config ?? self::config(), $passwordHasher, fn(): int => $this->now);
    }

    public static function config(int $attemptsPerEmail = 5, int $attemptsPerIp = 50, int $attemptsWindow = 900): AuthConfig
    {
        return new AuthConfig(
            driver: 'standard',
            secret: 'test-secret',
            loginCookie: 'login_token',
            cookieSecure: true,
            cookieSameSite: 'Lax',
            redirectGuestTo: '/login',
            redirectAuthenticatedTo: '/',
            usersTable: 'users',
            attemptsPerEmail: $attemptsPerEmail,
            attemptsPerIp: $attemptsPerIp,
            attemptsWindow: $attemptsWindow,
        );
    }

    public function query(): QueryBuilder
    {
        return ($this->queryBuilder)();
    }

    /** @param array<string, mixed> $options Options of password_hash(). */
    public function addUser(string $email = 'ana@example.com', string $password = 'secret', array $options = ['cost' => 4]): int
    {
        $row = $this->query()
            ->insertInto('users', ['name', 'email', 'password_hash'])
            ->values(['Ana', $email, password_hash($password, PASSWORD_BCRYPT, $options)])
            ->execute()[0];

        return (int) $row['id'];
    }

    /** Enters with the user of addUser() and returns the token the browser receives. */
    public function enter(
        string $email = 'ana@example.com',
        string $password = 'secret',
        ?string $userAgent = null,
        string $ip = '192.0.2.1',
    ): string {
        $response = new Response();
        $this->manager->attempt(
            self::request(server: ['REMOTE_ADDR' => $ip] + ($userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent])),
            $response,
            $email,
            $password,
        );

        return self::token($response);
    }

    /** Tries a wrong password that many times; each one must be checked and refused. */
    public function fail(int $times, string $email = 'ana@example.com', string $ip = '192.0.2.1'): void
    {
        for ($count = 1; $count <= $times; $count++) {
            try {
                $this->enter($email, 'wrong', ip: $ip);
            } catch (InvalidCredentialsException) {
                continue;
            }

            throw new LogicException('The wrong password was accepted.');
        }
    }

    /** The refusal of an attempt with the right password, or null when it enters. */
    public function refusal(string $email = 'ana@example.com', string $ip = '192.0.2.1'): ?TooManyAttemptsException
    {
        try {
            $this->enter($email, ip: $ip);
        } catch (TooManyAttemptsException $refusal) {
            return $refusal;
        }

        return null;
    }

    /** The user id the token authenticates, or null. */
    public function userIdFor(string $token): ?int
    {
        return $this->manager->authenticate(self::request(['login_token' => $token]))?->id;
    }

    /** The value of the last login cookie in the response. */
    public static function token(Response $response): string
    {
        $cookies = $response->getCookies();

        return preg_match('/^login_token=([^;]*)/', (string) end($cookies), $matches) === 1 ? $matches[1] : '';
    }

    /**
     * @param array<string, string> $cookies
     * @param array<string, string> $server
     */
    public static function request(array $cookies = [], array $server = []): Request
    {
        $request = new Request();
        $reflection = new ReflectionClass($request);
        $reflection->getProperty('cookies')->setValue($request, $cookies);
        $reflection->getProperty('server')->setValue($request, $server);

        return $request;
    }
}
