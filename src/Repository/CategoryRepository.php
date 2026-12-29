<?php

declare(strict_types=1);

namespace KabarKampus\Repository;

use PDO;

final class CategoryRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function allWithCounts(bool $publishedOnly = false): array
    {
        $joinCond = $publishedOnly
            ? "a.category_id = c.id AND a.status = 'published'"
            : 'a.category_id = c.id';
        $sql = "SELECT c.id, c.name, c.slug, c.description, c.created_at,
                       COUNT(a.id) AS article_count
                FROM categories c
                LEFT JOIN articles a ON {$joinCond}
                GROUP BY c.id, c.name, c.slug, c.description, c.created_at
                ORDER BY c.name ASC";
        return $this->pdo->query($sql)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, slug, description, created_at FROM categories WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public function findBySlug(string $slug): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, name, slug, description, created_at FROM categories WHERE slug = :slug LIMIT 1');
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function existsByNameOrSlug(string $name, string $slug, ?int $ignoreId = null): bool
    {
        $sql = 'SELECT 1 FROM categories WHERE (name = :name OR slug = :slug)';
        $params = ['name' => $name, 'slug' => $slug];
        if ($ignoreId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $ignoreId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    public function create(string $name, string $slug, ?string $description): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO categories (name, slug, description) VALUES (:name, :slug, :description)'
        );
        $stmt->execute(['name' => $name, 'slug' => $slug, 'description' => $description]);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(int $id, string $name, string $slug, ?string $description): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE categories SET name = :name, slug = :slug, description = :description WHERE id = :id'
        );
        $stmt->execute(['id' => $id, 'name' => $name, 'slug' => $slug, 'description' => $description]);
    }

    public function countArticles(int $id): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM articles WHERE category_id = :id');
        $stmt->execute(['id' => $id]);
        return (int) $stmt->fetchColumn();
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM categories WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    public function countAll(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    }
}
