<?php

declare(strict_types=1);

namespace KabarKampus;

use PDO;

final class Database
{
    /**
     * Create a PDO connection. In aws mode TLS to RDS is mandatory and the
     * server certificate + hostname are verified against the RDS CA bundle.
     */
    public static function connect(Config $config, ?string $user = null, ?string $password = null): PDO
    {
        $host = $config->require('DB_HOST');
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $host,
            $config->int('DB_PORT', 3306),
            $config->require('DB_NAME')
        );
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ];

        $ca = $config->get('DB_SSL_CA');
        if ($config->isAws() || $ca !== null) {
            if ($ca === null || !is_readable($ca)) {
                throw new Support\ConfigException('DB_SSL_CA wajib dan harus dapat dibaca untuk koneksi TLS.');
            }
            $options[self::attr('SSL_CA')] = $ca;
            // Verifies the certificate chain AND that the certificate matches DB_HOST.
            $options[self::attr('SSL_VERIFY_SERVER_CERT')] = $config->isAws() ? true : $config->bool('DB_SSL_VERIFY', true);
        }

        $pdo = new PDO($dsn, $user ?? $config->require('DB_USER'), $password ?? $config->require('DB_PASSWORD'), $options);
        $offset = $config->get('DB_TIMEZONE_OFFSET', '+07:00');
        if (!preg_match('/^[+-]\d{2}:\d{2}$/', (string) $offset)) {
            throw new Support\ConfigException('DB_TIMEZONE_OFFSET harus berformat +07:00.');
        }
        $pdo->exec("SET time_zone = '{$offset}'");
        return $pdo;
    }

    /** PHP 8.4+ exposes Pdo\Mysql::ATTR_*; older versions use PDO::MYSQL_ATTR_*. */
    private static function attr(string $name): int
    {
        $modern = 'Pdo\\Mysql::ATTR_' . $name;
        if (defined($modern)) {
            return constant($modern);
        }
        return constant('PDO::MYSQL_ATTR_' . $name);
    }

    /** @return array{version:string,cipher:string} */
    public static function tlsStatus(PDO $pdo): array
    {
        $rows = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Ssl_version','Ssl_cipher')")->fetchAll(PDO::FETCH_KEY_PAIR);
        return ['version' => (string) ($rows['Ssl_version'] ?? ''), 'cipher' => (string) ($rows['Ssl_cipher'] ?? '')];
    }
}
