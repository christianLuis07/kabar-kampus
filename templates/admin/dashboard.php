<?php

use KabarKampus\Support\Text;
?>

<div class="section-bar">
  <h1>Dasbor Redaksi</h1>
  <span class="section-meta">
    Mode penyimpanan: <span class="badge badge-mode"><?= $e(strtoupper((string) $appMode)) ?></span>
  </span>
</div>

<?php if (empty($cookieSecure)): ?>
  <div class="alert alert-warning">
    Pengaturan <code>SESSION_COOKIE_SECURE=false</code> cocok untuk pengembangan lokal atau demo HTTP melalui SSH tunnel. Aktifkan <code>true</code> saat menggunakan HTTPS.
  </div>
<?php endif; ?>

<section class="stats-grid" aria-label="Ringkasan data">
  <div class="stat-card">
    <div class="stat-label">Berita Dipublikasikan</div>
    <div class="stat-value"><?= (int) $stats['published'] ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Berita Draft</div>
    <div class="stat-value"><?= (int) $stats['draft'] ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Total Kategori</div>
    <div class="stat-value"><?= (int) $categoryCount ?></div>
  </div>
  <div class="stat-card">
    <div class="stat-label">Berita Bergambar</div>
    <div class="stat-value"><?= (int) $stats['with_image'] ?></div>
  </div>
</section>

<div class="panel">
  <div class="section-bar">
    <h2>Pembaruan Berita Terakhir</h2>
    <div class="actions-cell">
      <a class="btn btn-primary btn-sm" href="/admin/berita/buat">+ Tulis Berita</a>
      <a class="btn btn-secondary btn-sm" href="/admin/kategori">Kelola Kategori</a>
    </div>
  </div>

  <?php if ($recentArticles === []): ?>
    <p class="section-meta">Belum ada data berita pada basis data.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="data-table">
        <thead>
          <tr>
            <th>Judul</th>
            <th>Kategori</th>
            <th>Status</th>
            <th>Media</th>
            <th>Diperbarui</th>
            <th>Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recentArticles as $row): ?>
            <tr>
              <td><?= $e($row['title']) ?></td>
              <td><?= $e($row['category_name']) ?></td>
              <td>
                <span class="badge badge-<?= $e($row['status']) ?>">
                  <?= $row['status'] === 'published' ? 'Dipublikasikan' : 'Draft' ?>
                </span>
              </td>
              <td><?= !empty($row['image_key']) ? 'Ada' : 'Tanpa gambar' ?></td>
              <td><?= $e(Text::formatDate($row['updated_at'])) ?></td>
              <td class="actions-cell">
                <a class="btn btn-secondary btn-sm" href="/admin/berita/<?= (int) $row['id'] ?>/edit">Ubah</a>
                <?php if ($row['status'] === 'published'): ?>
                  <a class="btn btn-secondary btn-sm" href="/berita/<?= $e(rawurlencode((string) $row['slug'])) ?>">Lihat</a>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="panel">
  <h2>Ringkasan Keamanan (24 Jam Terakhir)</h2>
  <p class="section-meta">
    Percobaan masuk gagal tercatat di basis data: <strong><?= (int) $failedLogins24h ?></strong> ·
    Login terakhir akun Anda: <strong><?= $e(Text::formatDate($admin['last_login_at'] ?? null)) ?></strong>
  </p>
</div>
