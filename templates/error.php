<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $e($pageTitle ?? 'Terjadi Kesalahan — Kabar Kampus') ?></title>
  <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
  <main class="auth-page">
    <section class="auth-card">
      <span class="kicker">Kode <?= (int) ($status ?? 500) ?></span>
      <h1><?= $e($title ?? 'Terjadi Kesalahan') ?></h1>
      <p class="auth-sub"><?= $e($message ?? 'Permintaan tidak dapat diproses.') ?></p>
      <a class="btn btn-primary" href="/">Kembali ke Beranda</a>
    </section>
  </main>
</body>
</html>
