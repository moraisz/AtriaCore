<?php

declare(strict_types=1);

namespace Atria\Http;

/**
 * Starts the PHP session only when something reads or writes it.
 *
 * Requests that never touch the session create no session file, send no
 * cookie and take no session lock. Reads never create a session for a
 * visitor without the session cookie, and load an existing one with
 * `read_and_close`, releasing its lock at once, so requests of the same user
 * that only read do not queue behind each other. Writes open the session
 * normally, with its lock, until the end of the request.
 *
 * Whatever php.ini says, sessions use strict mode and their cookie is HttpOnly,
 * SameSite=Lax and, over HTTPS, Secure. A stricter php.ini is respected.
 */
final class Session
{
    /**
     * Whether $_SESSION holds data loaded read-only during this request.
     * Static because $_SESSION is global and App closes the session through
     * its own instance.
     */
    private static bool $loadedReadOnly = false;

    /**
     * Whether session.cookie_secure is on because of an HTTPS request and not
     * of the configuration: the setting outlives the request in a worker.
     */
    private static bool $secureFromRequest = false;

    /**
     * Opens the session for writing, taking its lock until close().
     */
    public function start(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // Re-reads the stored data, so writes apply over the latest state.
            session_start($this->options());
            self::$loadedReadOnly = false;
        }
    }

    /** Whether the session is open for writing, holding its lock. After only reads it is false. */
    public function isStarted(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * A value of the session, or the default when there is no session or the value is absent or null.
     * Does not create a session nor keep its lock.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->load()) {
            return $default;
        }

        return $_SESSION[$key] ?? $default;
    }

    /**
     * Stores a value. Opens the session for writing, creating it when the visitor has none, and
     * keeps its lock until the end of the request.
     */
    public function put(string $key, mixed $value): void
    {
        $this->start();

        $_SESSION[$key] = $value;
    }

    /**
     * Returns the value and removes it, e.g. for flash messages. Only opens
     * the session for writing when the key exists.
     */
    public function pull(string $key, mixed $default = null): mixed
    {
        if (!$this->load() || !array_key_exists($key, $_SESSION)) {
            return $default;
        }

        $this->start();

        $value = $_SESSION[$key] ?? $default;
        unset($_SESSION[$key]);

        return $value;
    }

    /** Removes a value. Opens the session for writing, like put(), even when the key does not exist. */
    public function forget(string $key): void
    {
        $this->start();

        unset($_SESSION[$key]);
    }

    /**
     * Writes and releases the session, then clears $_SESSION so the next
     * request of this worker cannot read it without starting its own session, even
     * when the session could not be saved.
     */
    public function close(): void
    {
        try {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        } finally {
            $_SESSION = [];
            self::$loadedReadOnly = false;
        }
    }

    /**
     * Makes the session data available for reading without holding its lock.
     *
     * @return bool false when the visitor has no session to read.
     */
    private function load(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE || self::$loadedReadOnly) {
            return true;
        }

        if (!$this->hasSessionCookie() || !$this->isStored()) {
            return false;
        }

        session_start(['read_and_close' => true] + $this->options());
        self::$loadedReadOnly = true;

        return true;
    }

    /**
     * Without cookie-based sessions the id may come from elsewhere, so only a
     * missing cookie with cookies enabled proves there is no session.
     */
    private function hasSessionCookie(): bool
    {
        if (!filter_var(ini_get('session.use_cookies'), FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $id = $_COOKIE[session_name()] ?? null;

        return is_string($id) && $id !== '';
    }

    /**
     * With PHP's files handler, whether the visitor's session still has its
     * file. In strict mode, starting a missing one would create another session
     * just to read it. Other handlers create nothing on a read.
     */
    private function isStored(): bool
    {
        $id = (string) session_id();

        if ($id === '') {
            $cookie = $_COOKIE[session_name()] ?? null;
            $id = is_string($cookie) ? $cookie : '';
        }

        if ($id === '' || ini_get('session.save_handler') !== 'files') {
            return true;
        }

        if (preg_match('/^[a-zA-Z0-9,-]+$/D', $id) !== 1) {
            return false;
        }

        // "path", "depth;path" or "depth;mode;path"
        $savePath = explode(';', (string) ini_get('session.save_path'), 3);
        $directory = $savePath[count($savePath) - 1];
        $directory = $directory === '' ? sys_get_temp_dir() : $directory;
        $depth = count($savePath) > 1 ? (int) $savePath[0] : 0;

        foreach ($depth > 0 ? str_split(substr($id, 0, $depth)) : [] as $character) {
            $directory .= '/' . $character;
        }

        return is_file($directory . '/sess_' . $id);
    }

    /**
     * @return array{use_strict_mode: bool, cookie_httponly: bool, cookie_samesite: string, cookie_secure: bool}
     */
    private function options(): array
    {
        $configured = !self::$secureFromRequest
            && filter_var(ini_get('session.cookie_secure'), FILTER_VALIDATE_BOOLEAN);
        $secure = $configured || Request::isSecureConnection($_SERVER);
        self::$secureFromRequest = $secure && !$configured;

        return [
            'use_strict_mode' => true,
            'cookie_httponly' => true,
            'cookie_samesite' => strcasecmp((string) ini_get('session.cookie_samesite'), 'Strict') === 0
                ? 'Strict'
                : 'Lax',
            'cookie_secure' => $secure,
        ];
    }
}
