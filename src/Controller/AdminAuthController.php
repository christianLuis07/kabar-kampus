<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Config;
use KabarKampus\Http\HttpException;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Service\AuthService;
use KabarKampus\Support\View;

final class AdminAuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly Session $session,
        private readonly View $view,
        private readonly Config $config,
    ) {
    }

    public function showLogin(): Response
    {
        if ($this->auth->currentAdmin($this->session) !== null) {
            return Response::redirect('/admin');
        }

        $html = $this->view->render('admin/login', [
            'pageTitle' => 'Masuk Redaksi — Kabar Kampus',
            'csrf' => $this->session->csrfToken(),
            'error' => null,
            'username' => '',
            'flash' => $this->session->takeFlash(),
            'cookieSecure' => $this->config->bool('SESSION_COOKIE_SECURE'),
        ]);

        return Response::html($html);
    }

    public function login(Request $request): Response
    {
        if (!$this->session->validCsrf($request->input('_csrf'))) {
            throw new HttpException(403, 'Token CSRF tidak valid. Muat ulang halaman lalu coba lagi.');
        }

        $username = $request->input('username');
        $password = $request->input('password');
        $ip = $request->clientIp($this->config->list('TRUSTED_PROXIES'));

        $result = $this->auth->attemptLogin($this->session, $username, $password, $ip);
        if ($result['ok']) {
            $this->session->flash('success', 'Selamat datang di panel redaksi Kabar Kampus.');
            return Response::redirect('/admin');
        }

        $html = $this->view->render('admin/login', [
            'pageTitle' => 'Masuk Redaksi — Kabar Kampus',
            'csrf' => $this->session->csrfToken(),
            'error' => $result['message'],
            'username' => $username,
            'flash' => null,
            'cookieSecure' => $this->config->bool('SESSION_COOKIE_SECURE'),
        ]);

        return Response::html($html, $result['status']);
    }

    public function logout(Request $request): Response
    {
        if (!$this->session->validCsrf($request->input('_csrf'))) {
            throw new HttpException(403, 'Token CSRF tidak valid.');
        }
        $this->auth->logout($this->session);
        $this->session->start();
        $this->session->flash('info', 'Anda telah keluar dari panel redaksi.');
        return Response::redirect('/admin/login');
    }
}
