<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Http\HttpException;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Http\Session;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Service\CategoryService;
use KabarKampus\Support\ValidationException;
use KabarKampus\Support\View;

final class AdminCategoryController
{
    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly CategoryService $service,
        private readonly Session $session,
        private readonly View $view,
    ) {
    }

    /** @param array<string,mixed> $admin */
    public function index(array $admin, array $errors = [], array $old = []): Response
    {
        $html = $this->view->render('admin/categories/index', [
            'pageTitle' => 'Kelola Kategori — Kabar Kampus',
            'nav' => 'categories',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'categories' => $this->categories->allWithCounts(false),
            'errors' => $errors,
            'old' => $old,
        ], 'layouts/admin');

        return Response::html($html, $errors === [] ? 200 : 422);
    }

    /** @param array<string,mixed> $admin */
    public function store(Request $request, array $admin): Response
    {
        $this->assertCsrf($request);
        $old = ['name' => $request->input('name'), 'description' => $request->input('description')];
        try {
            $this->service->create($old['name'], $old['description'], (int) $admin['id']);
            $this->session->flash('success', 'Kategori baru berhasil ditambahkan.');
            return Response::redirect('/admin/kategori');
        } catch (ValidationException $e) {
            return $this->index($admin, $e->errors(), $old);
        }
    }

    /** @param array<string,mixed> $admin */
    public function edit(int $id, array $admin, array $errors = [], ?array $old = null): Response
    {
        $category = $this->categories->findById($id);
        if ($category === null) {
            throw new HttpException(404, 'Kategori tidak ditemukan.');
        }

        $html = $this->view->render('admin/categories/edit', [
            'pageTitle' => 'Ubah Kategori — Kabar Kampus',
            'nav' => 'categories',
            'admin' => $admin,
            'csrf' => $this->session->csrfToken(),
            'flash' => $this->session->takeFlash(),
            'category' => $category,
            'old' => $old ?? ['name' => $category['name'], 'description' => (string) ($category['description'] ?? '')],
            'errors' => $errors,
        ], 'layouts/admin');

        return Response::html($html, $errors === [] ? 200 : 422);
    }

    /** @param array<string,mixed> $admin */
    public function update(Request $request, int $id, array $admin): Response
    {
        $this->assertCsrf($request);
        $old = ['name' => $request->input('name'), 'description' => $request->input('description')];
        try {
            $this->service->update($id, $old['name'], $old['description'], (int) $admin['id']);
            $this->session->flash('success', 'Kategori berhasil diperbarui.');
            return Response::redirect('/admin/kategori');
        } catch (ValidationException $e) {
            return $this->edit($id, $admin, $e->errors(), $old);
        }
    }

    /** @param array<string,mixed> $admin */
    public function delete(Request $request, int $id, array $admin): Response
    {
        $this->assertCsrf($request);
        try {
            $this->service->delete($id, (int) $admin['id']);
            $this->session->flash('success', 'Kategori berhasil dihapus.');
        } catch (ValidationException $e) {
            $this->session->flash('error', implode(' ', $e->errors()));
        }
        return Response::redirect('/admin/kategori');
    }

    private function assertCsrf(Request $request): void
    {
        if (!$this->session->validCsrf($request->input('_csrf'))) {
            throw new HttpException(403, 'Token CSRF tidak valid.');
        }
    }
}
