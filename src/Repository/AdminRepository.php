<?php

declare(strict_types=1);

namespace KabarKampus\Repository;

use PDO;

final class AdminRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array<string,mixed>|null */
    public function findByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, username, display_name, password_hash, is_active, last_login_at
             FROM admins WHERE username = :username LIMIT 1'
        );
        $stmt->execute(['username' => $username]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public function findActiveById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, username, display_name, is_active, last_login_at
             FROM admins WHERE id = :id AND is_active = 1 LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function touchLastLogin(int $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    public function upsert(string $username, string $displayName, string $passwordHash): int
    {
        $existing = $this->findByUsername($username);
        if ($existing !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE admins SET display_name = :name, password_hash = :hash, is_active = 1 WHERE id = :id'
            );
            $stmt->execute(['name' => $displayName, 'hash' => $passwordHash, 'id' => (int) $existing['id']]);
            return (int) $existing['id'];
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO admins (username, display_name, password_hash, is_active) VALUES (:username, :name, :hash, 1)'
        );
        $stmt->execute(['username' => $username, 'name' => $displayName, 'hash' => $passwordHash]);
        return (int) $this->pdo->lastInsertId();
    }
}
