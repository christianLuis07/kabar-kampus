<?php

use KabarKampus\Support\Text;

$buildUrl = static function (int $targetPage) use ($activeCategory, $query): string {
    $params = [];
    if (!empty($activeCategory['slug'])) {
        $params['kategori'] = $activeCategory['slug'];
    }
    if ($query !== '') {
        $params['q'] = $query;
    }
    if ($targetPage > 1) {
        $params['halaman'] = $targetPage;
    }
    return '/' . ($params !== [] ? '?' . http_build_query($params) : '');
};

$heading = 'Berita & Pengumuman Terbaru';
if (!empty($activeCategory)) {
    $heading = 'Kategori: ' . (string) $activeCategory['name'];
} elseif ($query !== '') {
    $heading = 'Hasil Pencarian';
}
?>

<div class="section-bar">
  <h1><?= $e($heading) ?></h1>
  <span class="section-meta">
    <?= (int) $total ?> berita dipublikasikan
    <?php if ($query !== ''): ?>
      · kata kunci “<?= $e($query) ?>” (<a href="<?= !empty($activeCategory['slug']) ? '/?kategori=' . $e(rawurlencode((string) $activeCategory['slug'])) : '/' ?>">reset</a>)
    <?php endif; ?>
  </span>
</div>

<?php if ($articles === []): ?>
  <div class="empty-state">
    <p>Belum ada berita yang sesuai dengan filter atau kata kunci Anda.</p>
    <p><a class="btn btn-secondary" href="/">Kembali ke semua berita</a></p>
  </div>
<?php else: ?>
  <?php
    $showLead = ($page === 1 && $query === '' && empty($activeCategory) && count($articles) > 0);
    $lead = $showLead ? $articles[0] : null;
    $gridItems = $showLead ? array_slice($articles, 1) : $articles;
  ?>

  <?php if ($lead !== null): ?>
    <article class="lead-article">
      <div class="lead-media">
        <?php if (!empty($lead['image_key'])): ?>
          <a href="/berita/<?= $e(rawurlencode((string) $lead['slug'])) ?>">
            <img src="/media/berita/<?= (int) $lead['id'] ?>"
                 alt="<?= $e($lead['image_alt'] ?: $lead['title']) ?>"
                 loading="eager">
          </a>
        <?php else: ?>
          <div class="media-placeholder"><?= $e($lead['category_name']) ?></div>
        <?php endif; ?>
      </div>
      <div class="lead-body">
        <span class="kicker"><?= $e($lead['category_name']) ?></span>
        <h2 class="lead-title">
          <a href="/berita/<?= $e(rawurlencode((string) $lead['slug'])) ?>"><?= $e($lead['title']) ?></a>
        </h2>
        <p class="lead-summary"><?= $e($lead['summary']) ?></p>
        <div class="meta-line">
          <span><?= $e($lead['author_name']) ?></span>
          <span>&middot;</span>
          <time><?= $e(Text::formatDate($lead['published_at'] ?? $lead['created_at'])) ?></time>
        </div>
      </div>
    </article>
  <?php endif; ?>

  <?php if ($gridItems !== []): ?>
    <div class="article-grid">
      <?php foreach ($gridItems as $item): ?>
        <article class="article-card">
          <div class="card-media">
            <?php if (!empty($item['image_key'])): ?>
              <a href="/berita/<?= $e(rawurlencode((string) $item['slug'])) ?>">
                <img src="/media/berita/<?= (int) $item['id'] ?>"
                     alt="<?= $e($item['image_alt'] ?: $item['title']) ?>"
                     loading="lazy">
              </a>
            <?php else: ?>
              <div class="media-placeholder"><?= $e($item['category_name']) ?></div>
            <?php endif; ?>
          </div>
          <div class="card-body">
            <span class="kicker"><?= $e($item['category_name']) ?></span>
            <h2 class="card-title">
              <a href="/berita/<?= $e(rawurlencode((string) $item['slug'])) ?>"><?= $e($item['title']) ?></a>
            </h2>
            <p class="card-summary"><?= $e($item['summary']) ?></p>
            <div class="meta-line">
              <span><?= $e($item['author_name']) ?></span>
              <span>&middot;</span>
              <time><?= $e(Text::formatDate($item['published_at'] ?? $item['created_at'])) ?></time>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <?php if ($totalPages > 1): ?>
    <nav class="pagination" aria-label="Navigasi halaman">
      <?php if ($page > 1): ?>
        <a href="<?= $e($buildUrl($page - 1)) ?>">&laquo; Sebelumnya</a>
      <?php else: ?>
        <span class="disabled">&laquo; Sebelumnya</span>
      <?php endif; ?>

      <?php for ($p = 1; $p <= $totalPages; $p++): ?>
        <?php if ($p === $page): ?>
          <span class="current" aria-current="page"><?= $p ?></span>
        <?php else: ?>
          <a href="<?= $e($buildUrl($p)) ?>"><?= $p ?></a>
        <?php endif; ?>
      <?php endfor; ?>

      <?php if ($page < $totalPages): ?>
        <a href="<?= $e($buildUrl($page + 1)) ?>">Berikutnya &raquo;</a>
      <?php else: ?>
        <span class="disabled">Berikutnya &raquo;</span>
      <?php endif; ?>
    </nav>
  <?php endif; ?>
<?php endif; ?>
