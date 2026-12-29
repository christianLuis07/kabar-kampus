<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Service\AuthService;
use KabarKampus\Service\MediaService;

final class MediaController
{
    public function __construct(
        private readonly MediaService $media,
        private readonly AuthService $auth,
        private readonly Session $session,
    ) {
    }

    public function showArticleImage(Request $request, int $articleId): Response
    {
        $isAdmin = false;
        // Start session ONLY if caller already carries the admin session cookie.
        if ($this->session->hasCookie($request)) {
            $this->session->start();
            $isAdmin = $this->auth->currentAdmin($this->session) !== null;
        }
        return $this->media->serveArticleImage($articleId, $isAdmin);
    }
}
