<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle ?? 'Kabar Kampus') ?></title>
  <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
  <header class="site-header">
    <div class="masthead-top">
      <div class="container masthead-top-inner">
        <span>Portal Berita &amp; Pengumuman Resmi — Lingkungan Demonstrasi UAS KWC</span>
        <a href="/admin/login">Panel Redaksi</a>
      </div>
    </div>
    <div class="container masthead-main">
      <a class="brand" href="/">
        <span class="brand-title">Kabar Kampus</span>
        <span class="brand-sub">Informasi Akademik, Kemahasiswaan, dan Pengumuman Kampus</span>
      </a>
      <form class="search-bar" action="/" method="get" role="search">
        <?php if (!empty($activeCategory['slug'])): ?>
          <input type="hidden" name="kategori" value="<?= $e($activeCategory['slug']) ?>">
        <?php endif; ?>
        <input type="search" name="q" value="<?= $e($query ?? '') ?>" placeholder="Cari berita atau pengumuman..." aria-label="Cari berita">
        <button class="btn btn-primary" type="submit">Cari</button>
      </form>
    </div>
    <nav class="cat-nav" aria-label="Kategori berita">
      <div class="container">
        <ul class="cat-nav-list">
          <li>
            <a href="/" class="<?= empty($activeCategory) ? 'active' : '' ?>">Semua Berita</a>
          </li>
          <?php foreach ($categories ?? [] as $cat): ?>
            <li>
              <a href="/?kategori=<?= $e(rawurlencode((string) $cat['slug'])) ?>"
                 class="<?= (!empty($activeCategory['slug']) && $activeCategory['slug'] === $cat['slug']) ? 'active' : '' ?>">
                <?= $e($cat['name']) ?>
                <span class="cat-count">(<?= (int) $cat['article_count'] ?>)</span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
    </nav>
  </header>

  <main class="site-main">
    <div class="container">
      <?= $content ?>
    </div>
  </main>

  <footer class="site-footer">
    <div class="container footer-inner">
      <span>&copy; <?= date('Y') ?> Kabar Kampus — Aplikasi Demonstrasi UAS Keamanan Web dan Cloud.</span>
      <span>Seluruh data contoh bersifat demonstrasi akademik.</span>
    </div>
  </footer>
  <script src="/assets/js/app.js" defer></script>
</body>
</html>
