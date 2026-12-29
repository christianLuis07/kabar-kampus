<?php

declare(strict_types=1);

namespace KabarKampus\Repository;

use PDO;

final class ArticleRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Public listing strictly filters status = 'published'.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function searchPublished(?string $categorySlug, string $query, int $page, int $perPage): array
    {
        $where = ["a.status = 'published'"];
        $params = [];

        if ($categorySlug !== null && $categorySlug !== '') {
            $where[] = 'c.slug = :cat_slug';
            $params['cat_slug'] = $categorySlug;
        }
        if ($query !== '') {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $where[] = '(a.title LIKE :q1 OR a.summary LIKE :q2 OR a.body LIKE :q3)';
            $params['q1'] = $like;
            $params['q2'] = $like;
            $params['q3'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM articles a JOIN categories c ON c.id = a.category_id WHERE {$whereSql}"
        );
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $sql = "SELECT a.id, a.title, a.slug, a.summary, a.status, a.published_at, a.created_at,
                       a.image_key, a.image_alt, a.image_width, a.image_height,
                       c.name AS category_name, c.slug AS category_slug,
                       COALESCE(ad.display_name, 'Redaksi Kabar Kampus') AS author_name
                FROM articles a
                JOIN categories c ON c.id = a.category_id
                LEFT JOIN admins ad ON ad.id = a.author_id
                WHERE {$whereSql}
                ORDER BY COALESCE(a.published_at, a.created_at) DESC, a.id DESC
                LIMIT :limit OFFSET :offset";
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(), 'total' => $total];
    }

    /** @return array<string,mixed>|null */
    public function findPublishedBySlug(string $slug): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, c.name AS category_name, c.slug AS category_slug,
                    COALESCE(ad.display_name, 'Redaksi Kabar Kampus') AS author_name
             FROM articles a
             JOIN categories c ON c.id = a.category_id
             LEFT JOIN admins ad ON ad.id = a.author_id
             WHERE a.slug = :slug AND a.status = 'published'
             LIMIT 1"
        );
        $stmt->execute(['slug' => $slug]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public function relatedPublished(int $categoryId, int $excludeId, int $limit = 3): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.id, a.title, a.slug, a.summary, a.published_at, a.image_key, a.image_alt,
                    c.name AS category_name, c.slug AS category_slug
             FROM articles a
             JOIN categories c ON c.id = a.category_id
             WHERE a.status = 'published' AND a.category_id = :cat AND a.id <> :excl
             ORDER BY COALESCE(a.published_at, a.created_at) DESC, a.id DESC
             LIMIT :lim"
        );
        $stmt->bindValue(':cat', $categoryId, PDO::PARAM_INT);
        $stmt->bindValue(':excl', $excludeId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Admin listing supports status, category, and search filters.
     *
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public function searchForAdmin(?string $status, ?int $categoryId, string $query, int $page, int $perPage): array
    {
        $where = ['1 = 1'];
        $params = [];

        if ($status !== null && in_array($status, ['draft', 'published'], true)) {
            $where[] = 'a.status = :status';
            $params['status'] = $status;
        }
        if ($categoryId !== null && $categoryId > 0) {
            $where[] = 'a.category_id = :cat_id';
            $params['cat_id'] = $categoryId;
        }
        if ($query !== '') {
            $like = '%' . addcslashes($query, '%_\\') . '%';
            $where[] = '(a.title LIKE :q1 OR a.summary LIKE :q2)';
            $params['q1'] = $like;
            $params['q2'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM articles a WHERE {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $sql = "SELECT a.id, a.title, a.slug, a.status, a.published_at, a.updated_at, a.created_at,
                       a.image_key, a.image_mime, a.image_size,
                       c.name AS category_name,
                       COALESCE(ad.display_name, '-') AS author_name
                FROM articles a
                JOIN categories c ON c.id = a.category_id
                LEFT JOIN admins ad ON ad.id = a.author_id
                WHERE {$whereSql}
                ORDER BY a.updated_at DESC, a.id DESC
                LIMIT :limit OFFSET :offset";
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return ['items' => $stmt->fetchAll(), 'total' => $total];
    }

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.*, c.name AS category_name, c.slug AS category_slug
             FROM articles a
             JOIN categories c ON c.id = a.category_id
             WHERE a.id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $sql = 'SELECT 1 FROM articles WHERE slug = :slug';
        $params = ['slug' => $slug];
        if ($ignoreId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $ignoreId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $data */
    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO articles
                (category_id, author_id, title, slug, summary, body, status, published_at,
                 image_key, image_mime, image_width, image_height, image_size, image_alt)
             VALUES
                (:category_id, :author_id, :title, :slug, :summary, :body, :status, :published_at,
                 :image_key, :image_mime, :image_width, :image_height, :image_size, :image_alt)'
        );
        $stmt->execute($data);
        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public function update(int $id, array $data): void
    {
        $data['id'] = $id;
        $stmt = $this->pdo->prepare(
            'UPDATE articles SET
                category_id = :category_id,
                title = :title,
                slug = :slug,
                summary = :summary,
                body = :body,
                status = :status,
                published_at = :published_at,
                image_key = :image_key,
                image_mime = :image_mime,
                image_width = :image_width,
                image_height = :image_height,
                image_size = :image_size,
                image_alt = :image_alt
             WHERE id = :id'
        );
        $stmt->execute($data);
    }

    public function updateImage(int $id, ?string $key, ?string $mime, ?int $w, ?int $h, ?int $size): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE articles SET image_key = :k, image_mime = :m, image_width = :w, image_height = :h, image_size = :s WHERE id = :id'
        );
        $stmt->execute(['k' => $key, 'm' => $mime, 'w' => $w, 'h' => $h, 's' => $size, 'id' => $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM articles WHERE id = :id');
        $stmt->execute(['id' => $id]);
    }

    /** @return array{total:int,published:int,draft:int,with_image:int} */
    public function stats(): array
    {
        $row = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END), 0) AS published,
                COALESCE(SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END), 0) AS draft,
                COALESCE(SUM(CASE WHEN image_key IS NOT NULL THEN 1 ELSE 0 END), 0) AS with_image
             FROM articles"
        )->fetch();

        return [
            'total' => (int) ($row['total'] ?? 0),
            'published' => (int) ($row['published'] ?? 0),
            'draft' => (int) ($row['draft'] ?? 0),
            'with_image' => (int) ($row['with_image'] ?? 0),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 6): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.title, a.slug, a.status, a.updated_at, a.published_at, a.image_key,
                    c.name AS category_name
             FROM articles a
             JOIN categories c ON c.id = a.category_id
             ORDER BY a.updated_at DESC, a.id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
