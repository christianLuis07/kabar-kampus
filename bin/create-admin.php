#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use KabarKampus\Config;
use KabarKampus\Database;
use KabarKampus\Repository\AdminRepository;

/**
 * CLI pembuatan/pembaruan akun admin tanpa kata sandi bawaan tetap.
 *
 * Contoh penggunaan interaktif (password disembunyikan):
 *   php bin/create-admin.php --username=admin --name="Redaksi Utama"
 *
 * Contoh non-interaktif yang aman (tanpa mencantumkan password di argumen):
 *   printf '%s\n' "$PASS" | php bin/create-admin.php --username=admin --name="Redaksi Utama" --password-stdin
 */

$opts = getopt('', ['env::', 'username:', 'name::', 'password-stdin']);
$envFile = is_string($opts['env'] ?? null) ? $opts['env'] : null;
$username = trim((string) ($opts['username'] ?? ''));
$displayName = trim((string) ($opts['name'] ?? 'Administrator Redaksi'));
$fromStdin = array_key_exists('password-stdin', $opts);

if ($username === '' || !preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
    fwrite(STDERR, "Penggunaan: php bin/create-admin.php --username=<user> [--name=\"Nama\"] [--password-stdin]\n");
    fwrite(STDERR, "Username harus 3-64 karakter (huruf, angka, titik, garis bawah, atau tanda hubung).\n");
    exit(2);
}

function readHiddenLine(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    if (DIRECTORY_SEPARATOR === '\\') {
        $cmd = 'powershell -NoProfile -Command "$p = Read-Host -AsSecureString; '
            . '$b = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($p); '
            . 'try { [Runtime.InteropServices.Marshal]::PtrToStringAuto($b) } '
            . 'finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }"';
        $val = shell_exec($cmd);
        return rtrim((string) $val, "\r\n");
    }
    shell_exec('stty -echo');
    $line = fgets(STDIN);
    shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    return rtrim((string) $line, "\r\n");
}

if ($fromStdin) {
    $raw = stream_get_contents(STDIN);
    $password = rtrim((string) $raw, "\r\n");
} else {
    $password = readHiddenLine('Masukkan kata sandi baru (min. 12 karakter): ');
    $confirm = readHiddenLine('Ulangi kata sandi baru: ');
    if ($password !== $confirm) {
        fwrite(STDERR, "Konfirmasi kata sandi tidak cocok.\n");
        exit(2);
    }
}

$errors = [];
if (strlen($password) < 12) {
    $errors[] = 'minimal 12 karakter';
}
if (!preg_match('/[A-Z]/', $password)) {
    $errors[] = 'minimal 1 huruf besar';
}
if (!preg_match('/[a-z]/', $password)) {
    $errors[] = 'minimal 1 huruf kecil';
}
if (!preg_match('/[0-9]/', $password)) {
    $errors[] = 'minimal 1 angka';
}
if ($errors !== []) {
    fwrite(STDERR, 'Kata sandi belum memenuhi syarat: ' . implode(', ', $errors) . ".\n");
    exit(2);
}

try {
    $config = Config::load($envFile);
    $pdo = Database::connect($config);
    $repo = new AdminRepository($pdo);
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $password = str_repeat("\0", strlen($password));

    $id = $repo->upsert($username, $displayName !== '' ? $displayName : $username, $hash);
    echo "Akun admin '{$username}' siap digunakan (ID: {$id}).\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Gagal menyimpan akun admin: ' . $e->getMessage() . "\n");
    exit(1);
}
