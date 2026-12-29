<?php

declare(strict_types=1);

namespace KabarKampus;

use KabarKampus\Controller\AdminArticleController;
use KabarKampus\Controller\AdminAuthController;
use KabarKampus\Controller\AdminCategoryController;
use KabarKampus\Controller\AdminDashboardController;
use KabarKampus\Controller\MediaController;
use KabarKampus\Controller\PublicController;
use KabarKampus\Http\HttpException;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Repository\AdminRepository;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Repository\LoginAttemptRepository;
use KabarKampus\Service\ArticleService;
use KabarKampus\Service\AuthService;
use KabarKampus\Service\CategoryService;
use KabarKampus\Service\ImageProcessor;
use KabarKampus\Storage\StorageFactory;
use KabarKampus\Storage\StorageInterface;
use KabarKampus\Support\ConfigException;
use KabarKampus\Support\Ip;
use KabarKampus\Support\Logger;
use KabarKampus\Support\View;
use PDO;

final class App
{
    private readonly Logger $logger;
    private readonly View $view;
    private ?PDO $pdo = null;
    private ?StorageInterface $storage = null;
    private ?Session $session = null;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
        ?StorageInterface $storage = null,
        ?Session $session = null,
    ) {
        $this->pdo = $pdo;
        $this->storage = $storage;
        $this->session = $session;
        $this->logger = new Logger($config->get('APP_LOG_PATH') !== null ? $config->path('APP_LOG_PATH', 'storage/logs/app.log') : null);
        $this->view = new View(Config::projectRoot() . '/templates');
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->dispatch($request);
        } catch (HttpException $e) {
            if ($e->status === 403) {
                $this->logger->warning('http_forbidden', ['path' => $request->path, 'reason' => $e->getMessage()]);
            }
            $response = $this->renderError($e->status, $e->getMessage());
        } catch (ConfigException $e) {
            $this->logger->error('config_error', Logger::describeException($e));
            $response = $this->renderError(503, 'Layanan belum terkonfigurasi dengan benar.');
        } catch (\Throwable $e) {
            $this->logger->error('unhandled_exception', ['path' => $request->path] + Logger::describeException($e));
            $response = $this->renderError(500, 'Terjadi kesalahan internal pada server.');
        }

        return $this->applySecurityHeaders($request, $response);
    }

    private function dispatch(Request $request): Response
    {
        $method = $request->method;
        $path = $request->path;

        // Lightweight health endpoint for reverse proxy / deployment verification.
        if ($path === '/health' && $method === 'GET') {
            $this->pdo()->query('SELECT 1')->fetchColumn();
            return Response::text("ok\n", 200)
                ->withHeader('Cache-Control', 'no-store');
        }

        // Public portal routes.
        if ($path === '/' && $method === 'GET') {
            return $this->publicController()->index($request);
        }
        if ($method === 'GET' && preg_match('#^/berita/([a-z0-9-]+)$#', $path, $m)) {
            return $this->publicController()->show($m[1]);
        }

        // Controlled media endpoint (checks published status / admin auth before streaming or presigning).
        if ($method === 'GET' && preg_match('#^/media/berita/([1-9][0-9]*)$#', $path, $m)) {
            return $this->mediaController()->showArticleImage($request, (int) $m[1]);
        }

        // Admin routes.
        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            return $this->dispatchAdmin($request);
        }

        throw new HttpException(404, 'Halaman yang diminta tidak ditemukan.');
    }

    private function dispatchAdmin(Request $request): Response
    {
        // Optional IP/CIDR allowlist so admin can be restricted to SSH tunnel / Bastion on HTTP demos.
        $allowedCidrs = $this->config->list('ADMIN_ALLOWED_CIDRS');
        if ($allowedCidrs !== []) {
            $clientIp = $request->clientIp($this->config->list('TRUSTED_PROXIES'));
            if (!Ip::inAny($clientIp, $allowedCidrs)) {
                $this->logger->warning('admin_ip_blocked', ['path' => $request->path]);
                throw new HttpException(403, 'Akses panel admin dibatasi hanya melalui jalur administrasi tepercaya (SSH tunnel).');
            }
        }

        $session = $this->session();
        $session->start();

        $method = $request->method;
        $path = $request->path;

        if ($path === '/admin/login') {
            if ($method === 'GET') {
                return $this->adminAuthController()->showLogin();
            }
            if ($method === 'POST') {
                return $this->adminAuthController()->login($request);
            }
            throw new HttpException(405, 'Metode HTTP tidak diizinkan.');
        }

        // All other /admin routes require authenticated admin session.
        $admin = $this->authService()->currentAdmin($session);
        if ($admin === null) {
            if ($method !== 'GET') {
                throw new HttpException(403, 'Sesi autentikasi diperlukan.');
            }
            return Response::redirect('/admin/login');
        }

        if ($path === '/admin/logout') {
            if ($method !== 'POST') {
                throw new HttpException(405, 'Keluar harus menggunakan permintaan POST.');
            }
            return $this->adminAuthController()->logout($request);
        }

        if ($path === '/admin' && $method === 'GET') {
            return $this->adminDashboardController()->index($admin);
        }

        // Categories CRUD
        if ($path === '/admin/kategori' && $method === 'GET') {
            return $this->adminCategoryController()->index($admin);
        }
        if ($path === '/admin/kategori/simpan' && $method === 'POST') {
            return $this->adminCategoryController()->store($request, $admin);
        }
        if (preg_match('#^/admin/kategori/([1-9][0-9]*)/edit$#', $path, $m) && $method === 'GET') {
            return $this->adminCategoryController()->edit((int) $m[1], $admin);
        }
        if (preg_match('#^/admin/kategori/([1-9][0-9]*)/update$#', $path, $m) && $method === 'POST') {
            return $this->adminCategoryController()->update($request, (int) $m[1], $admin);
        }
        if (preg_match('#^/admin/kategori/([1-9][0-9]*)/hapus$#', $path, $m)) {
            if ($method !== 'POST') {
                throw new HttpException(405, 'Penghapusan harus menggunakan POST.');
            }
            return $this->adminCategoryController()->delete($request, (int) $m[1], $admin);
        }

        // Articles CRUD
        if ($path === '/admin/berita' && $method === 'GET') {
            return $this->adminArticleController()->index($request, $admin);
        }
        if ($path === '/admin/berita/buat' && $method === 'GET') {
            return $this->adminArticleController()->create($admin);
        }
        if ($path === '/admin/berita/simpan' && $method === 'POST') {
            return $this->adminArticleController()->store($request, $admin);
        }
        if (preg_match('#^/admin/berita/([1-9][0-9]*)/edit$#', $path, $m) && $method === 'GET') {
            return $this->adminArticleController()->edit((int) $m[1], $admin);
        }
        if (preg_match('#^/admin/berita/([1-9][0-9]*)/update$#', $path, $m) && $method === 'POST') {
            return $this->adminArticleController()->update($request, (int) $m[1], $admin);
        }
        if (preg_match('#^/admin/berita/([1-9][0-9]*)/hapus$#', $path, $m)) {
            if ($method !== 'POST') {
                throw new HttpException(405, 'Penghapusan harus menggunakan POST.');
            }
            return $this->adminArticleController()->delete($request, (int) $m[1], $admin);
        }

        throw new HttpException(404, 'Rute panel admin tidak ditemukan.');
    }

    private function applySecurityHeaders(Request $request, Response $response): Response
    {
        $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->withHeader(
                'Content-Security-Policy',
                "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https://*.amazonaws.com data:; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
            );

        if ($request->path === '/admin' || str_starts_with($request->path, '/admin/')) {
            $response
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
                ->withHeader('Pragma', 'no-cache');
        }

        return $response;
    }

    private function renderError(int $status, string $message): Response
    {
        $titles = [
            403 => 'Akses Ditolak',
            404 => 'Halaman Tidak Ditemukan',
            405 => 'Metode Tidak Diizinkan',
            429 => 'Terlalu Banyak Permintaan',
            500 => 'Kesalahan Server',
            502 => 'Layanan Media Tidak Tersedia',
            503 => 'Layanan Belum Siap',
        ];
        $title = $titles[$status] ?? 'Terjadi Kesalahan';
        try {
            $html = $this->view->render('error', [
                'pageTitle' => "{$status} {$title} — Kabar Kampus",
                'status' => $status,
                'title' => $title,
                'message' => $message !== '' ? $message : $title,
            ]);
            return Response::html($html, $status);
        } catch (\Throwable) {
            return Response::text("{$status} {$title}\n", $status);
        }
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= Database::connect($this->config);
    }

    private function storage(): StorageInterface
    {
        return $this->storage ??= StorageFactory::create($this->config);
    }

    private function session(): Session
    {
        return $this->session ??= new Session(
            secure: $this->config->bool('SESSION_COOKIE_SECURE'),
            idleSeconds: $this->config->int('SESSION_IDLE_SECONDS', 1800),
            absoluteSeconds: $this->config->int('SESSION_ABSOLUTE_SECONDS', 28800),
            savePath: $this->config->get('SESSION_SAVE_PATH') !== null
                ? $this->config->path('SESSION_SAVE_PATH', 'storage/sessions')
                : null,
        );
    }

    private function authService(): AuthService
    {
        return new AuthService(
            new AdminRepository($this->pdo()),
            new LoginAttemptRepository($this->pdo()),
            $this->logger,
            maxFailures: $this->config->int('LOGIN_MAX_ATTEMPTS', 5),
            windowSeconds: $this->config->int('LOGIN_WINDOW_SECONDS', 900),
        );
    }

    private function publicController(): PublicController
    {
        return new PublicController(
            new ArticleRepository($this->pdo()),
            new CategoryRepository($this->pdo()),
            $this->view,
        );
    }

    private function mediaController(): MediaController
    {
        return new MediaController(
            new Service\MediaService(new ArticleRepository($this->pdo()), $this->storage(), $this->logger),
            $this->authService(),
            $this->session(),
        );
    }

    private function adminAuthController(): AdminAuthController
    {
        return new AdminAuthController($this->authService(), $this->session(), $this->view, $this->config);
    }

    private function adminDashboardController(): AdminDashboardController
    {
        return new AdminDashboardController(
            new ArticleRepository($this->pdo()),
            new CategoryRepository($this->pdo()),
            new LoginAttemptRepository($this->pdo()),
            $this->session(),
            $this->view,
            $this->config,
        );
    }

    private function adminCategoryController(): AdminCategoryController
    {
        $repo = new CategoryRepository($this->pdo());
        return new AdminCategoryController(
            $repo,
            new CategoryService($repo, $this->logger),
            $this->session(),
            $this->view,
        );
    }

    private function adminArticleController(): AdminArticleController
    {
        $articles = new ArticleRepository($this->pdo());
        $categories = new CategoryRepository($this->pdo());
        $processor = new ImageProcessor(
            prefix: (string) $this->config->get('S3_PREFIX', 'articles/'),
            maxBytes: $this->config->int('MAX_UPLOAD_BYTES', 5_242_880),
            minDimension: 50,
            maxDimension: $this->config->int('MAX_IMAGE_DIMENSION', 4000),
            maxPixels: $this->config->int('MAX_IMAGE_PIXELS', 16_000_000),
        );
        $service = new ArticleService(
            $this->pdo(),
            $articles,
            $categories,
            $processor,
            $this->storage(),
            $this->logger,
        );
        return new AdminArticleController($articles, $categories, $service, $this->session(), $this->view);
    }
}
