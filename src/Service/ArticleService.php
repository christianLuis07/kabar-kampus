<?php

declare(strict_types=1);

namespace KabarKampus\Service;

use KabarKampus\Repository\ArticleRepository;
use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Storage\StorageException;
use KabarKampus\Storage\StorageInterface;
use KabarKampus\Support\Logger;
use KabarKampus\Support\Text;
use KabarKampus\Support\ValidationException;
use PDO;

final class ArticleService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ArticleRepository $articles,
        private readonly CategoryRepository $categories,
        private readonly ImageProcessor $images,
        private readonly StorageInterface $storage,
        private readonly Logger $logger,
    ) {
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $uploadedFile
     */
    public function create(array $input, ?array $uploadedFile, int $adminId, ?ProcessedImage $preProcessed = null): int
    {
        $data = $this->validateFields($input, null);
        $processed = $preProcessed ?? ($uploadedFile !== null ? $this->images->processUploadedFile($uploadedFile) : null);

        $slug = $this->uniqueSlug($data['title'], null);
        $publishedAt = $data['status'] === 'published' ? date('Y-m-d H:i:s') : null;

        $this->pdo->beginTransaction();
        $uploadedKey = null;
        try {
            $id = $this->articles->create([
                'category_id' => $data['category_id'],
                'author_id' => $adminId,
                'title' => $data['title'],
                'slug' => $slug,
                'summary' => $data['summary'],
                'body' => $data['body'],
                'status' => $data['status'],
                'published_at' => $publishedAt,
                'image_key' => null,
                'image_mime' => null,
                'image_width' => null,
                'image_height' => null,
                'image_size' => null,
                'image_alt' => $data['image_alt'],
            ]);

            if ($processed !== null) {
                $this->storage->put($processed->key, $processed->bytes, $processed->mime, [
                    'app' => 'kabar-kampus',
                    'article-id' => (string) $id,
                    'uploaded-by' => (string) $adminId,
                    'width' => (string) $processed->width,
                    'height' => (string) $processed->height,
                    'sha256' => $processed->sha256,
                ]);
                $uploadedKey = $processed->key;
                $this->articles->updateImage(
                    $id,
                    $processed->key,
                    $processed->mime,
                    $processed->width,
                    $processed->height,
                    $processed->size
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($uploadedKey !== null) {
                $this->bestEffortDelete($uploadedKey, 'rollback_create');
            }
            $this->logger->error('article_create_failed', Logger::describeException($e));
            throw $e;
        }

        $this->logger->info('article_created', [
            'article_id' => $id,
            'status' => $data['status'],
            'has_image' => $processed !== null,
            'image_key' => $processed?->key,
            'storage_mode' => $this->storage->mode(),
            'admin_id' => $adminId,
        ]);

        return $id;
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $uploadedFile
     * @return array{warning:?string}
     */
    public function update(
        int $id,
        array $input,
        ?array $uploadedFile,
        bool $removeImage,
        int $adminId,
        ?ProcessedImage $preProcessed = null,
    ): array {
        $existing = $this->articles->findById($id);
        if ($existing === null) {
            throw new ValidationException(['article' => 'Berita tidak ditemukan.']);
        }

        $data = $this->validateFields($input, $id);
        $processed = $preProcessed ?? ($uploadedFile !== null ? $this->images->processUploadedFile($uploadedFile) : null);

        $slug = $existing['title'] === $data['title']
            ? (string) $existing['slug']
            : $this->uniqueSlug($data['title'], $id);

        $publishedAt = $existing['published_at'];
        if ($data['status'] === 'published' && ($publishedAt === null || $publishedAt === '')) {
            $publishedAt = date('Y-m-d H:i:s');
        } elseif ($data['status'] === 'draft') {
            $publishedAt = null;
        }

        $oldKey = is_string($existing['image_key'] ?? null) && $existing['image_key'] !== ''
            ? (string) $existing['image_key']
            : null;
        $newKey = $oldKey;
        $newMime = $existing['image_mime'];
        $newW = $existing['image_width'];
        $newH = $existing['image_height'];
        $newSize = $existing['image_size'];
        $keyToDeleteAfterCommit = null;
        $uploadedKey = null;

        if ($processed !== null) {
            $this->storage->put($processed->key, $processed->bytes, $processed->mime, [
                'app' => 'kabar-kampus',
                'article-id' => (string) $id,
                'uploaded-by' => (string) $adminId,
                'width' => (string) $processed->width,
                'height' => (string) $processed->height,
                'sha256' => $processed->sha256,
            ]);
            $uploadedKey = $processed->key;
            $newKey = $processed->key;
            $newMime = $processed->mime;
            $newW = $processed->width;
            $newH = $processed->height;
            $newSize = $processed->size;
            if ($oldKey !== null && $oldKey !== $newKey) {
                $keyToDeleteAfterCommit = $oldKey;
            }
        } elseif ($removeImage && $oldKey !== null) {
            $newKey = null;
            $newMime = null;
            $newW = null;
            $newH = null;
            $newSize = null;
            $keyToDeleteAfterCommit = $oldKey;
        }

        try {
            $this->articles->update($id, [
                'category_id' => $data['category_id'],
                'title' => $data['title'],
                'slug' => $slug,
                'summary' => $data['summary'],
                'body' => $data['body'],
                'status' => $data['status'],
                'published_at' => $publishedAt,
                'image_key' => $newKey,
                'image_mime' => $newMime,
                'image_width' => $newW,
                'image_height' => $newH,
                'image_size' => $newSize,
                'image_alt' => $data['image_alt'],
            ]);
        } catch (\Throwable $e) {
            if ($uploadedKey !== null) {
                $this->bestEffortDelete($uploadedKey, 'rollback_update');
            }
            $this->logger->error('article_update_failed', ['article_id' => $id] + Logger::describeException($e));
            throw $e;
        }

        $warning = null;
        if ($keyToDeleteAfterCommit !== null) {
            if (!$this->bestEffortDelete($keyToDeleteAfterCommit, 'replace_or_remove')) {
                $warning = 'Berita diperbarui, namun pembersihan gambar lama pada penyimpanan gagal dan dicatat di log.';
            }
        }

        $this->logger->info('article_updated', [
            'article_id' => $id,
            'status' => $data['status'],
            'image_changed' => $processed !== null || $removeImage,
            'image_key' => $newKey,
            'admin_id' => $adminId,
        ]);

        return ['warning' => $warning];
    }

    /** @return array{warning:?string} */
    public function delete(int $id, int $adminId): array
    {
        $existing = $this->articles->findById($id);
        if ($existing === null) {
            throw new ValidationException(['article' => 'Berita tidak ditemukan.']);
        }
        $oldKey = is_string($existing['image_key'] ?? null) && $existing['image_key'] !== ''
            ? (string) $existing['image_key']
            : null;

        $this->articles->delete($id);

        $warning = null;
        if ($oldKey !== null) {
            if (!$this->bestEffortDelete($oldKey, 'article_delete')) {
                $warning = 'Berita dihapus dari basis data, namun objek gambar pada penyimpanan gagal dihapus dan dicatat di log.';
            }
        }

        $this->logger->info('article_deleted', [
            'article_id' => $id,
            'deleted_image_key' => $oldKey,
            'media_warning' => $warning !== null,
            'admin_id' => $adminId,
        ]);

        return ['warning' => $warning];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{category_id:int,title:string,summary:string,body:string,status:string,image_alt:?string}
     */
    private function validateFields(array $input, ?int $ignoreId): array
    {
        $title = Text::clean($input['title'] ?? '');
        $summary = Text::clean($input['summary'] ?? '');
        $body = Text::clean($input['body'] ?? '');
        $status = trim((string) ($input['status'] ?? 'draft'));
        $categoryId = (int) ($input['category_id'] ?? 0);
        $imageAlt = Text::clean($input['image_alt'] ?? '');

        $errors = [];
        if ($title === '' || mb_strlen($title) < 5 || mb_strlen($title) > 200) {
            $errors['title'] = 'Judul berita wajib diisi (5–200 karakter).';
        }
        if ($categoryId <= 0 || $this->categories->findById($categoryId) === null) {
            $errors['category_id'] = 'Pilih kategori yang valid.';
        }
        if ($body === '' || mb_strlen($body) < 20) {
            $errors['body'] = 'Isi berita wajib diisi minimal 20 karakter (teks biasa).';
        } elseif (mb_strlen($body) > 50_000) {
            $errors['body'] = 'Isi berita terlalu panjang (maksimal 50.000 karakter).';
        }
        if ($summary === '' && $body !== '') {
            $summary = Text::excerpt($body, 220);
        } elseif (mb_strlen($summary) > 400) {
            $errors['summary'] = 'Ringkasan maksimal 400 karakter.';
        }
        if (!in_array($status, ['draft', 'published'], true)) {
            $errors['status'] = 'Status harus draft atau published.';
        }
        if (mb_strlen($imageAlt) > 200) {
            $errors['image_alt'] = 'Teks alternatif gambar maksimal 200 karakter.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'category_id' => $categoryId,
            'title' => $title,
            'summary' => $summary,
            'body' => $body,
            'status' => $status,
            'image_alt' => $imageAlt !== '' ? $imageAlt : null,
        ];
    }

    private function uniqueSlug(string $title, ?int $ignoreId): string
    {
        $base = Text::slugify($title);
        $slug = $base;
        $i = 2;
        while ($this->articles->slugExists($slug, $ignoreId)) {
            $slug = substr($base, 0, 190) . '-' . $i;
            $i++;
        }
        return $slug;
    }

    private function bestEffortDelete(string $key, string $reason): bool
    {
        try {
            $this->storage->delete($key);
            return true;
        } catch (StorageException|\Throwable $e) {
            $this->logger->warning('media_delete_failed', [
                'reason' => $reason,
                'image_key' => $key,
            ] + Logger::describeException($e));
            return false;
        }
    }
}
