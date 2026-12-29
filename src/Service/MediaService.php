<?php

declare(strict_types=1);

namespace KabarKampus\Service;

use KabarKampus\Http\HttpException;
use KabarKampus\Http\Response;
use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Storage\StorageException;
use KabarKampus\Storage\StorageInterface;
use KabarKampus\Support\Logger;

/**
 * Mediates all image reads:
 * - Verifies the article exists and is published (or requester is an authenticated admin).
 * - Draft article images return 404 to anonymous callers (no existence leak).
 * - Local mode streams the image safely from outside document root.
 * - AWS mode generates a short-lived S3 presigned GET URL and redirects with Cache-Control: no-store.
 */
final class MediaService
{
    public function __construct(
        private readonly ArticleRepository $articles,
        private readonly StorageInterface $storage,
        private readonly Logger $logger,
    ) {
    }

    public function serveArticleImage(int $articleId, bool $isAdmin): Response
    {
        $article = $this->articles->findById($articleId);
        if ($article === null) {
            throw new HttpException(404, 'Media tidak ditemukan.');
        }

        $isDraft = ($article['status'] ?? 'draft') !== 'published';
        if ($isDraft && !$isAdmin) {
            throw new HttpException(404, 'Media tidak ditemukan.');
        }

        $key = (string) ($article['image_key'] ?? '');
        $mime = (string) ($article['image_mime'] ?? '');
        if ($key === '' || !in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new HttpException(404, 'Media tidak ditemukan.');
        }

        try {
            $delivery = $this->storage->resolveRead($key, $mime);
        } catch (StorageException $e) {
            $this->logger->error('media_read_failed', [
                'article_id' => $articleId,
                'image_key' => $key,
                'mode' => $this->storage->mode(),
            ] + Logger::describeException($e));
            throw new HttpException(502, 'Media sementara tidak tersedia.');
        }

        if ($delivery->type === 'local' && $delivery->localPath !== null) {
            $resp = Response::file($delivery->localPath, $delivery->mime ?? $mime);
            $resp->withHeader('Cache-Control', $isDraft ? 'private, no-store' : 'public, max-age=300');
            return $resp;
        }

        if ($delivery->type === 'redirect' && $delivery->redirectUrl !== null) {
            // Never log the full presigned URL; log only object key and TTL.
            $this->logger->info('media_presign_issued', [
                'article_id' => $articleId,
                'image_key' => $key,
                'ttl_seconds' => $delivery->ttl,
                'draft' => $isDraft,
            ]);
            return Response::redirect($delivery->redirectUrl, 302)
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
                ->withHeader('Pragma', 'no-cache');
        }

        throw new HttpException(500, 'Konfigurasi pengiriman media tidak valid.');
    }
}
