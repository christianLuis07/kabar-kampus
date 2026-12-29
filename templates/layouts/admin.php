<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle ?? 'Panel Redaksi — Kabar Kampus') ?></title>
  <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
  <header class="admin-header">
    <div class="container admin-header-inner">
      <a class="admin-brand" href="/admin">Kabar Kampus · Redaksi</a>
      <nav class="admin-nav" aria-label="Navigasi admin">
        <a href="/admin" class="<?= ($nav ?? '') === 'dashboard' ? 'active' : '' ?>">Dasbor</a>
        <a href="/admin/berita" class="<?= ($nav ?? '') === 'articles' ? 'active' : '' ?>">Berita</a>
        <a href="/admin/kategori" class="<?= ($nav ?? '') === 'categories' ? 'active' : '' ?>">Kategori</a>
        <a href="/">Lihat Portal</a>
      </nav>
      <div class="admin-user">
        <span><?= $e($admin['display_name'] ?? $admin['username'] ?? 'Admin') ?></span>
        <form class="inline-form" method="post" action="/admin/logout">
          <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
          <button class="btn btn-secondary btn-sm" type="submit">Keluar</button>
        </form>
      </div>
    </div>
  </header>

  <main class="site-main">
    <div class="container">
      <?php if (!empty($flash)): ?>
        <div class="alert alert-<?= $e($flash['type'] ?? 'info') ?>" role="status">
          <?= $e($flash['message'] ?? '') ?>
        </div>
      <?php endif; ?>
      <?= $content ?>
    </div>
  </main>

  <footer class="site-footer">
    <div class="container footer-inner">
      <span>Panel Redaksi Kabar Kampus</span>
      <span>Sesi dilindungi CSRF dan autentikasi berbasis server.</span>
    </div>
  </footer>
  <script src="/assets/js/app.js" defer></script>
</body>
</html>
