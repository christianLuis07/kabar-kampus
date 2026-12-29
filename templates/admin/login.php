<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle ?? 'Masuk Redaksi — Kabar Kampus') ?></title>
  <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
  <main class="auth-page">
    <section class="auth-card">
      <h1>Panel Redaksi</h1>
      <p class="auth-sub">Masuk untuk mengelola berita dan pengumuman Kabar Kampus.</p>

      <?php if (!empty($flash)): ?>
        <div class="alert alert-<?= $e($flash['type'] ?? 'info') ?>" role="status">
          <?= $e($flash['message'] ?? '') ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($error)): ?>
        <div class="alert alert-error" role="alert">
          <?= $e($error) ?>
        </div>
      <?php endif; ?>

      <?php if (empty($cookieSecure)): ?>
        <div class="alert alert-warning">
          Mode cookie HTTP aktif (<code>SESSION_COOKIE_SECURE=false</code>). Untuk kredensial nyata pada server publik, wajib gunakan HTTPS atau SSH tunnel.
        </div>
      <?php endif; ?>

      <form method="post" action="/admin/login" autocomplete="off">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="field">
          <label for="username">Username</label>
          <input id="username" type="text" name="username" value="<?= $e($username ?? '') ?>" required maxlength="64" autofocus>
        </div>
        <div class="field">
          <label for="password">Kata Sandi</label>
          <input id="password" type="password" name="password" required maxlength="200">
        </div>
        <button class="btn btn-primary" type="submit">Masuk</button>
      </form>

      <div class="auth-footer">
        <a href="/">&larr; Kembali ke portal publik</a>
      </div>
    </section>
  </main>
</body>
</html>
