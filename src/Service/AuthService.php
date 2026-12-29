<?php

declare(strict_types=1);

namespace KabarKampus\Service;

use KabarKampus\Http\Session;
use KabarKampus\Repository\AdminRepository;
use KabarKampus\Repository\LoginAttemptRepository;
use KabarKampus\Support\Logger;

final class AuthService
{
    // Pre-computed dummy bcrypt hash to equalize timing when username does not exist.
    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    public function __construct(
        private readonly AdminRepository $admins,
        private readonly LoginAttemptRepository $attempts,
        private readonly Logger $logger,
        private readonly int $maxFailures = 5,
        private readonly int $windowSeconds = 900,
    ) {
    }

    /** @return array<string,mixed>|null */
    public function currentAdmin(Session $session): ?array
    {
        $id = $session->get('admin_id');
        if (!is_int($id) && !ctype_digit((string) $id)) {
            return null;
        }
        $admin = $this->admins->findActiveById((int) $id);
        if ($admin === null) {
            $session->destroy();
            return null;
        }
        return $admin;
    }

    /**
     * @return array{ok:bool,status:int,message:string}
     */
    public function attemptLogin(Session $session, string $username, string $password, string $clientIp): array
    {
        $username = trim($username);
        $fails = $this->attempts->countRecentFailures($clientIp, $username, $this->windowSeconds);
        if ($fails >= $this->maxFailures) {
            $this->logger->warning('login_rate_limited', [
                'username' => $username,
                'recent_failures' => $fails,
            ]);
            return [
                'ok' => false,
                'status' => 429,
                'message' => 'Terlalu banyak percobaan masuk yang gagal. Tunggu beberapa menit sebelum mencoba lagi.',
            ];
        }

        if ($username === '' || $password === '' || strlen($username) > 64 || strlen($password) > 200) {
            $this->attempts->record($clientIp, $username, false);
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Username atau kata sandi tidak valid.',
            ];
        }

        $admin = $this->admins->findByUsername($username);
        $hash = ($admin !== null && (int) $admin['is_active'] === 1)
            ? (string) $admin['password_hash']
            : self::DUMMY_HASH;

        $verified = password_verify($password, $hash);
        if (!$verified || $admin === null || (int) $admin['is_active'] !== 1) {
            $this->attempts->record($clientIp, $username, false);
            $this->logger->warning('login_failed', ['username' => $username]);
            return [
                'ok' => false,
                'status' => 401,
                'message' => 'Username atau kata sandi tidak valid.',
            ];
        }

        // Prevent session fixation and rotate CSRF token after privilege elevation.
        $session->regenerate();
        $session->rotateCsrf();
        $now = time();
        $session->set('admin_id', (int) $admin['id']);
        $session->set('admin_username', (string) $admin['username']);
        $session->set('admin_name', (string) $admin['display_name']);
        $session->set('auth_at', $now);
        $session->set('last_activity', $now);

        $this->attempts->clearFailuresFor($clientIp, $username);
        $this->attempts->record($clientIp, $username, true);
        $this->admins->touchLastLogin((int) $admin['id']);

        if (random_int(1, 20) === 1) {
            $this->attempts->pruneOlderThanDays(7);
        }

        $this->logger->info('login_succeeded', ['admin_id' => (int) $admin['id'], 'username' => (string) $admin['username']]);
        return ['ok' => true, 'status' => 200, 'message' => 'Berhasil masuk.'];
    }

    public function logout(Session $session): void
    {
        $adminId = $session->get('admin_id');
        $session->destroy();
        $this->logger->info('logout', ['admin_id' => $adminId]);
    }
}
