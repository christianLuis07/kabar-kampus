<?php

declare(strict_types=1);

namespace KabarKampus\Http;

final class Request
{
    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     * @param array<string,mixed> $server
     * @param array<string,string> $cookies
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $files,
        public readonly array $server,
        public readonly array $cookies,
    ) {
    }

    public static function fromGlobals(): self
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $path = '/' . trim(rawurldecode($path), '/');
        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $path,
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER,
            $_COOKIE,
        );
    }

    public function query(string $key, string $default = ''): string
    {
        $v = $this->query[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    public function input(string $key, string $default = ''): string
    {
        $v = $this->post[$key] ?? $default;
        return is_string($v) ? $v : $default;
    }

    /** @return array<string,mixed>|null */
    public function file(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        if (!is_array($f) || !isset($f['error']) || is_array($f['error'])) {
            return null;
        }
        if ((int) $f['error'] === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        return $f;
    }

    public function remoteAddr(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    /**
     * Client IP for rate limiting. X-Real-IP is trusted ONLY when the direct peer
     * is a configured reverse proxy (the Web Server subnet); otherwise it is ignored.
     *
     * @param list<string> $trustedProxies
     */
    public function clientIp(array $trustedProxies): string
    {
        $remote = $this->remoteAddr();
        if (\KabarKampus\Support\Ip::inAny($remote, $trustedProxies)) {
            $real = trim((string) ($this->server['HTTP_X_REAL_IP'] ?? ''));
            if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP) !== false) {
                return $real;
            }
        }
        return $remote;
    }

    public function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return (string) ($this->server[$key] ?? '');
    }
}
