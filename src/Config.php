<?php

declare(strict_types=1);

namespace KabarKampus;

use KabarKampus\Support\ConfigException;

/**
 * Immutable application configuration.
 *
 * Values come from an env file that lives OUTSIDE the document root
 * (default: <project>/.env, production: /etc/kabar-kampus/app.env via KABAR_ENV_FILE).
 * Validation is strict: a misconfigured "aws" mode throws instead of
 * silently falling back to local storage.
 */
final class Config
{
    public const MODE_LOCAL = 'local';
    public const MODE_AWS = 'aws';

    /** @param array<string,string> $values */
    private function __construct(private readonly array $values)
    {
    }

    public static function projectRoot(): string
    {
        return dirname(__DIR__);
    }

    public static function load(?string $envFile = null): self
    {
        $envFile ??= (getenv('KABAR_ENV_FILE') ?: self::projectRoot() . '/.env');
        if (!is_file($envFile) || !is_readable($envFile)) {
            throw new ConfigException('Berkas konfigurasi tidak ditemukan atau tidak dapat dibaca: ' . basename($envFile));
        }
        $values = self::parseEnvFile((string) file_get_contents($envFile));
        $config = new self($values);
        $config->validate();
        return $config;
    }

    /** @param array<string,string> $values */
    public static function fromArray(array $values): self
    {
        $config = new self($values);
        $config->validate();
        return $config;
    }

    /** @return array<string,string> */
    public static function parseEnvFile(string $contents): array
    {
        $values = [];
        foreach (preg_split('/\R/', $contents) ?: [] as $lineNo => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('/^([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                throw new ConfigException('Baris konfigurasi tidak valid pada baris ' . ($lineNo + 1));
            }
            $value = $m[2];
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                $value = substr($value, 1, -1);
            } else {
                // strip trailing inline comment for unquoted values
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
            $values[$m[1]] = $value;
        }
        return $values;
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $v = $this->values[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public function require(string $key): string
    {
        $v = $this->get($key);
        if ($v === null) {
            throw new ConfigException("Konfigurasi wajib {$key} belum diisi.");
        }
        return $v;
    }

    public function int(string $key, int $default): int
    {
        $v = $this->get($key);
        if ($v === null) {
            return $default;
        }
        if (!preg_match('/^-?\d+$/', $v)) {
            throw new ConfigException("Konfigurasi {$key} harus berupa bilangan bulat.");
        }
        return (int) $v;
    }

    public function bool(string $key, ?bool $default = null): bool
    {
        $v = $this->get($key);
        if ($v === null) {
            if ($default === null) {
                throw new ConfigException("Konfigurasi {$key} wajib diisi secara eksplisit (true/false).");
            }
            return $default;
        }
        $parsed = filter_var($v, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new ConfigException("Konfigurasi {$key} harus bernilai true atau false.");
        }
        return $parsed;
    }

    /** @return list<string> */
    public function list(string $key, string $default = ''): array
    {
        $raw = $this->get($key, $default) ?? '';
        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($x) => $x !== ''));
    }

    public function mode(): string
    {
        return $this->require('APP_MODE');
    }

    public function isAws(): bool
    {
        return $this->mode() === self::MODE_AWS;
    }

    public function path(string $key, string $default): string
    {
        $p = $this->get($key, $default) ?? $default;
        if (!preg_match('#^([A-Za-z]:[\\\\/]|/)#', $p)) {
            $p = self::projectRoot() . '/' . $p;
        }
        return $p;
    }

    private function validate(): void
    {
        $mode = $this->require('APP_MODE');
        if (!in_array($mode, [self::MODE_LOCAL, self::MODE_AWS], true)) {
            throw new ConfigException('APP_MODE harus "local" atau "aws".');
        }
        foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $k) {
            $this->require($k);
        }
        $port = $this->int('DB_PORT', 3306);
        if ($port < 1 || $port > 65535) {
            throw new ConfigException('DB_PORT tidak valid.');
        }
        // Secure flag must be chosen consciously in every environment.
        $this->bool('SESSION_COOKIE_SECURE');

        foreach (['ADMIN_ALLOWED_CIDRS', 'TRUSTED_PROXIES'] as $k) {
            foreach ($this->list($k) as $cidr) {
                if (!Support\Ip::isValidCidr($cidr)) {
                    throw new ConfigException("Nilai CIDR tidak valid pada {$k}: {$cidr}");
                }
            }
        }

        $ttl = $this->int('S3_PRESIGN_TTL', 300);
        if ($ttl < 30 || $ttl > 900) {
            throw new ConfigException('S3_PRESIGN_TTL harus 30-900 detik (URL berumur singkat).');
        }

        if ($mode === self::MODE_AWS) {
            // Static keys in this file are forbidden; S3Storage explicitly uses IMDSv2.
            foreach (['AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN'] as $k) {
                if ($this->get($k) !== null) {
                    throw new ConfigException("{$k} tidak boleh ada di konfigurasi mode aws; gunakan instance profile EC2.");
                }
            }
            $this->require('AWS_REGION');
            $bucket = $this->require('S3_BUCKET');
            if (!preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/', $bucket)) {
                throw new ConfigException('S3_BUCKET tidak valid (gunakan huruf kecil, angka, tanda hubung; tanpa titik).');
            }
            $prefix = $this->get('S3_PREFIX', 'articles/');
            if (!preg_match('#^[a-z0-9-]+/$#', (string) $prefix)) {
                throw new ConfigException('S3_PREFIX harus berupa satu segmen diakhiri "/", misalnya articles/.');
            }
            $ca = $this->require('DB_SSL_CA');
            if (!is_file($ca) || !is_readable($ca)) {
                throw new ConfigException('DB_SSL_CA tidak ditemukan atau tidak dapat dibaca (bundle sertifikat RDS wajib di mode aws).');
            }
            if (in_array(strtolower($this->require('DB_HOST')), ['localhost', '127.0.0.1', '::1'], true)) {
                throw new ConfigException('DB_HOST mode aws harus endpoint RDS, bukan localhost.');
            }
        } else {
            $this->require('LOCAL_STORAGE_PATH');
        }
    }
}
