<?php

use KabarKampus\Support\Text;

$buildAdminUrl = static function (int $targetPage) use ($filters): string {
    $params = [];
    if ($filters['status'] !== '') {
        $params['status'] = $filters['status'];
    }
    if ($filters['kategori'] > 0) {
        $params['kategori'] = $filters['kategori'];
    }
    if ($filters['q'] !== '') {
        $params['q'] = $filters['q'];
    }
    if ($targetPage > 1) {
        $params['halaman'] = $targetPage;
    }
    return '/admin/berita' . ($params !== [] ? '?' . http_build_query($params) : '');
};
?>

<div class="section-bar">
  <h1>Kelola Berita &amp; Pengumuman</h1>
  <a class="btn btn-primary" href="/admin/berita/buat">+ Tulis Berita Baru</a>
</div>

<div class="panel">
  <form class="filter-row" method="get" action="/admin/berita">
    <input type="search" name="q" value="<?= $e($filters['q']) ?>" placeholder="Cari judul/ringkasan...">
    <select name="status" aria-label="Filter status">
      <option value="">Semua Status</option>
      <option value="published" <?= $filters['status'] === 'published' ? 'selected' : '' ?>>Dipublikasikan</option>
      <option value="draft" <?= $filters['status'] === 'draft' ? 'selected' : '' ?>>Draft</option>
    </select>
    <select name="kategori" aria-label="Filter kategori">
      <option value="0">Semua Kategori</option>
      <?php foreach ($categories as $cat): ?>
        <option value="<?= (int) $cat['id'] ?>" <?= (int) $filters['kategori'] === (int) $cat['id'] ? 'selected' : '' ?>>
          <?= $e($cat['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
    <button class="btn btn-secondary" type="submit">Terapkan</button>
    <?php if ($filters['status'] !== '' || $filters['kategori'] > 0 || $filters['q'] !== ''): ?>
      <a class="btn btn-secondary" href="/admin/berita">Reset</a>
    <?php endif; ?>
  </form>

  <?php if ($articles === []): ?>
    <p class="section-meta">Tidak ada berita ditemukan untuk filter ini.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Judul</th>
            <th>Kategori</th>
            <th>Status</th>
            <th>Gambar</th>
            <th>Diperbarui</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($articles as $row): ?>
            <tr>
              <td>
                <strong><?= $e($row['title']) ?></strong>
                <div class="field-help">/berita/<?= $e($row['slug']) ?></div>
              </td>
              <td><?= $e($row['category_name']) ?></td>
              <td>
                <span class="badge badge-<?= $e($row['status']) ?>">
                  <?= $row['status'] === 'published' ? 'Dipublikasikan' : 'Draft' ?>
                </span>
              </td>
              <td>
                <?php if (!empty($row['image_key'])): ?>
                  <span><?= $e($row['image_mime']) ?> (<?= number_format((int) $row['image_size'] / 1024, 1) ?> KB)</span>
                <?php else: ?>
                  <span class="field-help">Tidak ada</span>
                <?php endif; ?>
              </td>
              <td><?= $e(Text::formatDate($row['updated_at'])) ?></td>
              <td class="actions-cell">
                <a class="btn btn-secondary btn-sm" href="/admin/berita/<?= (int) $row['id'] ?>/edit">Ubah</a>
                <?php if ($row['status'] === 'published'): ?>
                  <a class="btn btn-secondary btn-sm" href="/berita/<?= $e(rawurlencode((string) $row['slug'])) ?>">Lihat</a>
                <?php endif; ?>
                <form class="inline-form"
                      method="post"
                      action="/admin/berita/<?= (int) $row['id'] ?>/hapus"
                      data-confirm="Hapus berita &quot;<?= $e($row['title']) ?>&quot; beserta gambar terkait?">
                  <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                  <button class="btn btn-danger btn-sm" type="submit">Hapus</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
      <nav class="pagination" aria-label="Halaman daftar berita">
        <?php for ($p = 1; $p <= $totalPages; $p++): ?>
          <?php if ($p === $page): ?>
            <span class="current"><?= $p ?></span>
          <?php else: ?>
            <a href="<?= $e($buildAdminUrl($p)) ?>"><?= $p ?></a>
          <?php endif; ?>
        <?php endfor; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</div>
