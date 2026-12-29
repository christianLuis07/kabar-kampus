<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Http\HttpException;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Service\ArticleService;
use KabarKampus\Storage\StorageException;
use KabarKampus\Support\Text;
use KabarKampus\Support\ValidationException;
use KabarKampus\Support\View;

final class AdminArticleController
{
    private const PER_PAGE = 10;

    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly CategoryRepository $categories,
        private readonly ArticleService $service,
        private readonly Session $session,
        private readonly View $view,
    ) {
    }

    /** @param array<string,mixed> $admin */
    public function index(Request $request, array $admin): Response
    {
        $status = trim($request->query('status'));
        if (!in_array($status, ['draft', 'published'], true)) {
            $status = '';
        }
        $catId = (int) $request->query('kategori', '0');
        $q = Text::clean($request->query('q'));
        $page = max(1, (int) $request->query('halaman', '1'));

        $result = $this->articles->searchForAdmin(
            $status !== '' ? $status : null,
            $catId > 0 ? $catId : null,
            $q,
            $page,
            self::PER_PAGE
        );
        $totalPages = max(1, (int) ceil($result['total'] / self::PER_PAGE));

        $html = $this->view->render('admin/articles/index', [
            'pageTitle' => 'Kelola Berita — Kabar Kampus',
            'nav' => 'articles',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'articles' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'totalPages' => $totalPages,
            'categories' => $this->categories->allWithCounts(false),
            'filters' => ['status' => $status, 'kategori' => $catId, 'q' => $q],
        ], 'layouts/admin');

        return Response::html($html);
    }

    /** @param array<string,mixed> $admin */
    public function create(array $admin, array $errors = [], array $old = []): Response
    {
        $html = $this->view->render('admin/articles/form', [
            'pageTitle' => 'Tulis Berita Baru — Kabar Kampus',
            'nav' => 'articles',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'mode' => 'create',
            'article' => null,
            'categories' => $this->categories->allWithCounts(false),
            'errors' => $errors,
            'old' => $old + [
                'title' => '',
                'category_id' => '',
                'summary' => '',
                'body' => '',
                'status' => 'draft',
                'image_alt' => '',
            ],
        ], 'layouts/admin');

        return Response::html($html, $errors === [] ? 200 : 422);
    }

    /** @param array<string,mixed> $admin */
    public function store(Request $request, array $admin): Response
    {
        $this->assertCsrf($request);
        $input = [
            'title' => $request->input('title'),
            'category_id' => $request->input('category_id'),
            'summary' => $request->input('summary'),
            'body' => $request->input('body'),
            'status' => $request->input('status', 'draft'),
            'image_alt' => $request->input('image_alt'),
        ];

        try {
            $id = $this->service->create($input, $request->file('image'), (int) $admin['id']);
            $this->session->flash('success', 'Berita berhasil dibuat.');
            return Response::redirect('/admin/berita/' . $id . '/edit');
        } catch (ValidationException $e) {
            return $this->create($admin, $e->errors(), $input);
        } catch (StorageException $e) {
            return $this->create($admin, ['image' => $e->getMessage()], $input);
        }
    }

    /** @param array<string,mixed> $admin */
    public function edit(int $id, array $admin, array $errors = [], ?array $old = null): Response
    {
        $article = $this->articles->findById($id);
        if ($article === null) {
            throw new HttpException(404, 'Berita tidak ditemukan.');
        }

        $html = $this->view->render('admin/articles/form', [
            'pageTitle' => 'Ubah Berita — Kabar Kampus',
            'nav' => 'articles',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'mode' => 'edit',
            'article' => $article,
            'categories' => $this->categories->allWithCounts(false),
            'errors' => $errors,
            'old' => $old ?? [
                'title' => (string) $article['title'],
                'category_id' => (string) $article['category_id'],
                'summary' => (string) $article['summary'],
                'body' => (string) $article['body'],
                'status' => (string) $article['status'],
                'image_alt' => (string) ($article['image_alt'] ?? ''),
            ],
        ], 'layouts/admin');

        return Response::html($html, $errors === [] ? 200 : 422);
    }

    /** @param array<string,mixed> $admin */
    public function update(Request $request, int $id, array $admin): Response
    {
        $this->assertCsrf($request);
        $input = [
            'title' => $request->input('title'),
            'category_id' => $request->input('category_id'),
            'summary' => $request->input('summary'),
            'body' => $request->input('body'),
            'status' => $request->input('status', 'draft'),
            'image_alt' => $request->input('image_alt'),
        ];
        $removeImage = $request->input('remove_image') === '1';

        try {
            $res = $this->service->update($id, $input, $request->file('image'), $removeImage, (int) $admin['id']);
            if ($res['warning'] !== null) {
                $this->session->flash('warning', $res['warning']);
            } else {
                $this->session->flash('success', 'Perubahan berita berhasil disimpan.');
            }
            return Response::redirect('/admin/berita/' . $id . '/edit');
        } catch (ValidationException $e) {
            return $this->edit($id, $admin, $e->errors(), $input);
        } catch (StorageException $e) {
            return $this->edit($id, $admin, ['image' => $e->getMessage()], $input);
        }
    }

    /** @param array<string,mixed> $admin */
    public function delete(Request $request, int $id, array $admin): Response
    {
        $this->assertCsrf($request);
        try {
            $res = $this->service->delete($id, (int) $admin['id']);
            if ($res['warning'] !== null) {
                $this->session->flash('warning', $res['warning']);
            } else {
                $this->session->flash('success', 'Berita beserta objek media terkait berhasil dihapus.');
            }
        } catch (ValidationException $e) {
            $this->session->flash('error', implode(' ', $e->errors()));
        }
        return Response::redirect('/admin/berita');
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->session->validCsrf($request->input('_csrf'))) {
            throw new HttpException(403, 'Token CSRF tidak valid.');
        }
    }
}
