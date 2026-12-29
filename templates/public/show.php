<?php

use KabarKampus\Support\Text;
use KabarKampus\Support\View;
?>

<div class="container container-narrow">
  <nav class="breadcrumb" aria-label="Jejak navigasi">
    <a href="/">Beranda</a> &rsaquo;
    <a href="/?kategori=<?= $e(rawurlencode((string) $article['category_slug'])) ?>"><?= $e($article['category_name']) ?></a> &rsaquo;
    <span>Detail Berita</span>
  </nav>

  <article class="article-detail">
    <span class="kicker"><?= $e($article['category_name']) ?></span>
    <h1><?= $e($article['title']) ?></h1>
    <p class="article-detail-lead"><?= $e($article['summary']) ?></p>

    <div class="article-detail-meta">
      <span>Penulis: <strong><?= $e($article['author_name']) ?></strong></span>
      <span>Dipublikasikan: <time><?= $e(Text::formatDate($article['published_at'] ?? $article['created_at'])) ?></time></span>
    </div>

    <?php if (!empty($article['image_key'])): ?>
      <figure class="article-figure">
        <img src="/media/berita/<?= (int) $article['id'] ?>"
             alt="<?= $e($article['image_alt'] ?: $article['title']) ?>">
        <?php if (!empty($article['image_alt'])): ?>
          <figcaption><?= $e($article['image_alt']) ?></figcaption>
        <?php endif; ?>
      </figure>
    <?php endif; ?>

    <div class="article-prose">
      <?= View::paragraphs((string) $article['body']) ?>
    </div>
  </article>

  <?php if (!empty($related)): ?>
    <section class="related-section" aria-label="Berita terkait">
      <h2>Berita Lainnya di <?= $e($article['category_name']) ?></h2>
      <div class="article-grid">
        <?php foreach ($related as $item): ?>
          <article class="article-card">
            <div class="card-body">
              <span class="kicker"><?= $e($item['category_name']) ?></span>
              <h3 class="card-title">
                <a href="/berita/<?= $e(rawurlencode((string) $item['slug'])) ?>"><?= $e($item['title']) ?></a>
              </h3>
              <div class="meta-line">
                <time><?= $e(Text::formatDate($item['published_at'])) ?></time>
              </div>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
</div>
