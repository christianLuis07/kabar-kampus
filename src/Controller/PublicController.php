<?php

declare(strict_types=1);

namespace KabarKampus\Controller;

use KabarKampus\Http\HttpException;
use KabarKampus\Http\Request;
use KabarKampus\Http\Response;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Support\Text;
use KabarKampus\Support\View;

final class PublicController
{
    private const PER_PAGE = 6;

    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly CategoryRepository $categories,
        private readonly View $view,
    ) {
    }

    public function index(Request $request): Response
    {
        $q = Text::clean($request->query('q'));
        if (mb_strlen($q) > 100) {
            $q = mb_substr($q, 0, 100);
        }

        $categorySlug = trim($request->query('kategori'));
        if ($categorySlug !== '' && !preg_match('/^[a-z0-9-]+$/', $categorySlug)) {
            $categorySlug = '';
        }

        $activeCategory = null;
        if ($categorySlug !== '') {
            $activeCategory = $this->categories->findBySlug($categorySlug);
            if ($activeCategory === null) {
                throw new HttpException(404, 'Kategori yang dicari tidak ditemukan.');
            }
        }

        $page = max(1, (int) $request->query('halaman', '1'));
        $result = $this->articles->searchPublished($categorySlug !== '' ? $categorySlug : null, $q, $page, self::PER_PAGE);
        $totalPages = max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $totalPages && $result['total'] > 0) {
            $page = $totalPages;
            $result = $this->articles->searchPublished($categorySlug !== '' ? $categorySlug : null, $q, $page, self::PER_PAGE);
        }

        $categories = $this->categories->allWithCounts(true);

        $html = $this->view->render('public/index', [
            'pageTitle' => $activeCategory !== null
                ? 'Kategori ' . $activeCategory['name'] . ' — Kabar Kampus'
                : ($q !== '' ? 'Pencarian: ' . $q . ' — Kabar Kampus' : 'Kabar Kampus — Portal Berita & Pengumuman Kampus'),
            'articles' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'totalPages' => $totalPages,
            'query' => $q,
            'activeCategory' => $activeCategory,
            'categories' => $categories,
        ], 'layouts/public');

        return Response::html($html);
    }

    public function show(string $slug): Response
    {
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            throw new HttpException(404, 'Berita tidak ditemukan.');
        }

        // Draft articles are NEVER returned by findPublishedBySlug -> 404.
        $article = $this->articles->findPublishedBySlug($slug);
        if ($article === null) {
            throw new HttpException(404, 'Berita tidak ditemukan atau belum dipublikasikan.');
        }

        $related = $this->articles->relatedPublished((int) $article['category_id'], (int) $article['id'], 3);
        $categories = $this->categories->allWithCounts(true);

        $html = $this->view->render('public/show', [
            'pageTitle' => $article['title'] . ' — Kabar Kampus',
            'article' => $article,
            'related' => $related,
            'categories' => $categories,
            'activeCategory' => ['slug' => $article['category_slug'], 'name' => $article['category_name']],
            'query' => '',
        ], 'layouts/public');

        return Response::html($html);
    }
}
