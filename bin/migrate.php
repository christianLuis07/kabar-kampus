#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\Config;
use KabarKampus\Database;

$opts = getopt('', ['env::', 'db-user::', 'db-password::']);
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;

try {
    $config = Config::load($envFile);
    $dbUser = is_string($opts['db-user'] ?? null)
        ? $opts['db-user']
        : (getenv('MIGRATION_DB_USER') ?: null);
    if (array_key_exists('db-password', $opts)) {
        $dbPass = (string) ($opts['db-password'] ?: '');
    } elseif (getenv('MIGRATION_DB_PASSWORD') !== false) {
        $dbPass = (string) getenv('MIGRATION_DB_PASSWORD');
    } elseif ($dbUser !== null) {
        $dbPass = '';
    } else {
        $dbPass = null;
    }

    $pdo = Database::connect($config, $dbUser, $dbPass);
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(64) NOT NULL PRIMARY KEY,
            applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $applied = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $appliedSet = array_flip($applied);

    $files = glob(Config::projectRoot() . '/database/migrations/*.sql') ?: [];
    sort($files);

    $ran = 0;
    foreach ($files as $file) {
        $version = basename($file);
        if (isset($appliedSet[$version])) {
            echo "[SKIP] {$version}\n";
            continue;
        }
        $sql = (string) file_get_contents($file);
        // Strip SQL line comments and split statements safely.
        $lines = array_filter(
            preg_split('/\R/', $sql) ?: [],
            static fn (string $l): bool => !str_starts_with(ltrim($l), '--')
        );
        $clean = implode("\n", $lines);
        foreach (array_filter(array_map('trim', explode(';', $clean))) as $statement) {
            $pdo->exec($statement);
        }
        $stmt = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:v)');
        $stmt->execute(['v' => $version]);
        echo "[OK]   {$version}\n";
        $ran++;
    }

    echo "Migrasi selesai. Diterapkan: {$ran} berkas.\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Migrasi gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
