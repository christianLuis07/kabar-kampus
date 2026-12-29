<?php

declare(strict_types=1);

namespace KabarKampus\Repository;

use PDO;

/**
 * Persistent MySQL-backed login rate-limit store.
 * Works consistently across PHP-FPM workers and requests without Redis.
 */
final class LoginAttemptRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function countRecentFailures(string $ip, string $username, int $windowSeconds): int
    {
        $ipHash = hash('sha256', $ip);
        $userNorm = mb_strtolower(trim($username), 'UTF-8');

        $stmt = $this->pdo->prepare(
            'SELECT
                SUM(CASE WHEN ip_hash = :ip_hash THEN 1 ELSE 0 END) AS ip_fails,
                SUM(CASE WHEN username_norm = :u THEN 1 ELSE 0 END) AS user_fails
             FROM login_attempts
             WHERE succeeded = 0
               AND attempted_at >= (NOW() - INTERVAL :win SECOND)
               AND (ip_hash = :ip_hash2 OR username_norm = :u2)'
        );
        $stmt->bindValue(':ip_hash', $ipHash);
        $stmt->bindValue(':ip_hash2', $ipHash);
        $stmt->bindValue(':u', $userNorm);
        $stmt->bindValue(':u2', $userNorm);
        $stmt->bindValue(':win', $windowSeconds, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();

        return max((int) ($row['ip_fails'] ?? 0), (int) ($row['user_fails'] ?? 0));
    }

    public function record(string $ip, string $username, bool $succeeded): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_attempts (ip_hash, username_norm, succeeded) VALUES (:ip_hash, :u, :ok)'
        );
        $stmt->execute([
            'ip_hash' => hash('sha256', $ip),
            'u' => mb_substr(mb_strtolower(trim($username), 'UTF-8'), 0, 64),
            'ok' => $succeeded ? 1 : 0,
        ]);
    }

    public function clearFailuresFor(string $ip, string $username): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE succeeded = 0 AND (ip_hash = :ip_hash OR username_norm = :u)'
        );
        $stmt->execute([
            'ip_hash' => hash('sha256', $ip),
            'u' => mb_substr(mb_strtolower(trim($username), 'UTF-8'), 0, 64),
        ]);
    }

    public function pruneOlderThanDays(int $days = 7): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL :d DAY)');
        $stmt->bindValue(':d', $days, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function countFailuresLast24Hours(): int
    {
        return (int) $this->pdo->query(
            'SELECT COUNT(*) FROM login_attempts WHERE succeeded = 0 AND attempted_at >= (NOW() - INTERVAL 24 HOUR)'
        )->fetchColumn();
    }
}
