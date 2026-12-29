<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Config;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Repository\LoginAttemptRepository;
use KabarKampus\Support\View;

final class AdminDashboardController
{
    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly CategoryRepository $categories,
        private readonly LoginAttemptRepository $attempts,
        private readonly Session $session,
        private readonly View $view,
        private readonly Config $config,
    ) {
    }

    /** @param array<string,mixed> $admin */
    public function index(array $admin): Response
    {
        $stats = $this->articles->stats();
        $categoryCount = $this->categories->countAll();
        $failedLogins24h = $this->attempts->countFailuresLast24Hours();
        $recentArticles = $this->articles->recent(6);

        $html = $this->view->render('admin/dashboard', [
            'pageTitle' => 'Dasbor Redaksi — Kabar Kampus',
            'nav' => 'dashboard',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'stats' => $stats,
            'categoryCount' => $categoryCount,
            'failedLogins24h' => $failedLogins24h,
            'recentArticles' => $recentArticles,
            'appMode' => $this->config->mode(),
            'cookieSecure' => $this->config->bool('SESSION_COOKIE_SECURE'),
        ], 'layouts/admin');

        return Response::html($html);
    }
}
