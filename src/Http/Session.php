<?php

declare(strict_types=1);

namespace KabarKampus\Http;

/**
 * Hardened native session wrapper.
 * Sessions are only started for admin routes (and media requests that already
 * carry the session cookie), so anonymous visitors never receive a cookie.
 */
final class Session
{
    public const COOKIE_NAME = 'kk_sid';

    private bool $started = false;

    public function __construct(
        private readonly bool $secure,
        private readonly int $idleSeconds = 1800,
        private readonly int $absoluteSeconds = 28800,
        private readonly ?string $savePath = null,
    ) {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.sid_length', '48');
        ini_set('session.sid_bits_per_character', '6');
        ini_set('session.gc_maxlifetime', (string) max($this->idleSeconds, 600));
        if ($this->savePath !== null && $this->savePath !== '') {
            if (!is_dir($this->savePath)) {
                @mkdir($this->savePath, 0700, true);
            }
            session_save_path($this->savePath);
        }
        session_name(self::COOKIE_NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $this->secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_cache_limiter('nocache');
        if (!session_start()) {
            throw new \RuntimeException('Session tidak dapat dimulai.');
        }
        $this->started = true;
        $this->enforceTimeouts();
    }

    public function hasCookie(Request $request): bool
    {
        return isset($request->cookies[self::COOKIE_NAME]);
    }

    private function enforceTimeouts(): void
    {
        $now = time();
        if (isset($_SESSION['admin_id'])) {
            $idle = $now - (int) ($_SESSION['last_activity'] ?? 0);
            $age = $now - (int) ($_SESSION['auth_at'] ?? 0);
            if ($idle > $this->idleSeconds || $age > $this->absoluteSeconds) {
                $this->destroy();
                $this->start();
                $_SESSION['flash'] = ['type' => 'info', 'message' => 'Sesi berakhir. Silakan masuk kembali.'];
                return;
            }
            $_SESSION['last_activity'] = $now;
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** Prevent session fixation: new ID, old session data file deleted. */
    public function regenerate(): void
    {
        session_regenerate_id(true);
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            $params = session_get_cookie_params();
            setcookie(self::COOKIE_NAME, '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'secure' => $params['secure'],
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_destroy();
        }
        $this->started = false;
    }

    public function flash(string $type, string $message): void
    {
        $_SESSION['flash'] = ['type' => $type, 'message' => $message];
    }

    /** @return array{type:string,message:string}|null */
    public function takeFlash(): ?array
    {
        $f = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        return is_array($f) ? $f : null;
    }

    public function csrfToken(): string
    {
        if (!isset($_SESSION['_csrf']) || !is_string($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public function rotateCsrf(): void
    {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }

    public function validCsrf(string $submitted): bool
    {
        $expected = $_SESSION['_csrf'] ?? null;
        return is_string($expected) && $submitted !== '' && hash_equals($expected, $submitted);
    }
}
