<?php

declare(strict_types=1);

namespace KabarKampus\Service;

use KabarKampus\Repository\CategoryRepository;
use KabarKampus\Support\Logger;
use KabarKampus\Support\Text;
use KabarKampus\Support\ValidationException;

final class CategoryService
{
    public function __construct(
        private readonly CategoryRepository $categories,
        private readonly Logger $logger,
    ) {
    }

    /** @return array{name:string,slug:string,description:?string} */
    private function validate(string $name, string $description, ?int $ignoreId = null): array
    {
        $name = Text::clean($name);
        $description = Text::clean($description);
        $errors = [];

        if ($name === '' || mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            $errors['name'] = 'Nama kategori wajib diisi (2–80 karakter).';
        }
        if (mb_strlen($description) > 255) {
            $errors['description'] = 'Deskripsi maksimal 255 karakter.';
        }

        $slug = Text::slugify($name);
        if ($errors === [] && $this->categories->existsByNameOrSlug($name, $slug, $ignoreId)) {
            $errors['name'] = 'Nama atau slug kategori sudah digunakan.';
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'name' => $name,
            'slug' => $slug,
            'description' => $description !== '' ? $description : null,
        ];
    }

    public function create(string $name, string $description, int $adminId): int
    {
        $data = $this->validate($name, $description);
        $id = $this->categories->create($data['name'], $data['slug'], $data['description']);
        $this->logger->info('category_created', ['category_id' => $id, 'slug' => $data['slug'], 'admin_id' => $adminId]);
        return $id;
    }

    public function update(int $id, string $name, string $description, int $adminId): void
    {
        if ($this->categories->findById($id) === null) {
            throw new ValidationException(['category' => 'Kategori tidak ditemukan.']);
        }
        $data = $this->validate($name, $description, $id);
        $this->categories->update($id, $data['name'], $data['slug'], $data['description']);
        $this->logger->info('category_updated', ['category_id' => $id, 'slug' => $data['slug'], 'admin_id' => $adminId]);
    }

    public function delete(int $id, int $adminId): void
    {
        $cat = $this->categories->findById($id);
        if ($cat === null) {
            throw new ValidationException(['category' => 'Kategori tidak ditemukan.']);
        }
        $used = $this->categories->countArticles($id);
        if ($used > 0) {
            throw new ValidationException([
                'category' => "Kategori tidak dapat dihapus karena masih digunakan oleh {$used} berita. Pindahkan berita terlebih dahulu.",
            ]);
        }
        $this->categories->delete($id);
        $this->logger->info('category_deleted', ['category_id' => $id, 'admin_id' => $adminId]);
    }
}
