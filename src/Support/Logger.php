<?php

declare(strict_types=1);

namespace KabarKampus\Support;

/**
 * Structured JSON-lines logger (shipped to CloudWatch Logs by the agent).
 * Sensitive values are redacted; stack traces are never written.
 */
final class Logger
{
    private const SENSITIVE_KEYS = '/pass(word)?|secret|token|csrf|cookie|session|authorization|credential|signature/i';

    private static ?string $requestId = null;

    public function __construct(private readonly ?string $file)
    {
    }

    public static function requestId(): string
    {
        return self::$requestId ??= bin2hex(random_bytes(8));
    }

    /** @param array<string,mixed> $context */
    public function info(string $event, array $context = []): void
    {
        $this->write('INFO', $event, $context);
    }

    /** @param array<string,mixed> $context */
    public function warning(string $event, array $context = []): void
    {
        $this->write('WARNING', $event, $context);
    }

    /** @param array<string,mixed> $context */
    public function error(string $event, array $context = []): void
    {
        $this->write('ERROR', $event, $context);
    }

    /** @return array<string,mixed> */
    public static function describeException(\Throwable $e): array
    {
        return [
            'exception' => $e::class,
            'message' => self::sanitizeString($e->getMessage()),
            'location' => basename($e->getFile()) . ':' . $e->getLine(),
        ];
    }

    /** @param array<string,mixed> $context */
    private function write(string $level, string $event, array $context): void
    {
        $record = [
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'event' => $event,
            'request_id' => self::requestId(),
            'context' => self::sanitize($context),
        ];
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        if ($this->file !== null && $this->file !== '') {
            $dir = dirname($this->file);
            if (is_dir($dir) && @file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) !== false) {
                return;
            }
        }
        error_log(rtrim($line));
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function sanitize(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE_KEYS, $k)) {
                $out[$k] = '[REDACTED]';
            } elseif (is_array($v)) {
                $out[$k] = self::sanitize($v);
            } elseif (is_string($v)) {
                $out[$k] = self::sanitizeString($v);
            } elseif (is_scalar($v) || $v === null) {
                $out[$k] = $v;
            } else {
                $out[$k] = get_debug_type($v);
            }
        }
        return $out;
    }

    public static function sanitizeString(string $v): string
    {
        // Never log full presigned URLs: drop the query string of any URL.
        $v = (string) preg_replace('#(https?://[^\s?"\']+)\?[^\s"\']*#i', '$1?[REDACTED]', $v);
        $v = (string) preg_replace('/(X-Amz-(Signature|Credential|Security-Token)=)[^&\s]+/i', '$1[REDACTED]', $v);
        return mb_substr($v, 0, 1000);
    }
}
