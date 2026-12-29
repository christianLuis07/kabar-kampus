<div class="section-bar">
  <h1>Kelola Kategori</h1>
  <span class="section-meta"><?= count($categories) ?> kategori terdaftar</span>
</div>

<div class="admin-two-col">
  <section class="panel">
    <h2>Daftar Kategori</h2>
    <?php if ($categories === []): ?>
      <p class="section-meta">Belum ada kategori.</p>
    <?php else: ?>
      <div class="table-wrap">
        <table class="data-table">
          <thead>
            <tr>
              <th>Nama &amp; Deskripsi</th>
              <th>Slug</th>
              <th>Berita</th>
              <th>Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($categories as $cat): ?>
              <tr>
                <td>
                  <strong><?= $e($cat['name']) ?></strong>
                  <?php if (!empty($cat['description'])): ?>
                    <div class="field-help"><?= $e($cat['description']) ?></div>
                  <?php endif; ?>
                </td>
                <td><code><?= $e($cat['slug']) ?></code></td>
                <td><?= (int) $cat['article_count'] ?></td>
                <td class="actions-cell">
                  <a class="btn btn-secondary btn-sm" href="/admin/kategori/<?= (int) $cat['id'] ?>/edit">Ubah</a>
                  <form class="inline-form"
                        method="post"
                        action="/admin/kategori/<?= (int) $cat['id'] ?>/hapus"
                        data-confirm="Hapus kategori &quot;<?= $e($cat['name']) ?>&quot;?">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <button class="btn btn-danger btn-sm" type="submit">Hapus</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>

  <section class="panel">
    <h2>Tambah Kategori Baru</h2>
    <form method="post" action="/admin/kategori/simpan">
      <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
      <div class="field">
        <label for="cat-name">Nama Kategori</label>
        <input id="cat-name" type="text" name="name" value="<?= $e($old['name'] ?? '') ?>" required maxlength="80">
        <?php if (!empty($errors['name'])): ?>
          <div class="field-error"><?= $e($errors['name']) ?></div>
        <?php endif; ?>
      </div>
      <div class="field">
        <label for="cat-desc">Deskripsi Singkat (opsional)</label>
        <textarea id="cat-desc" name="description" rows="3" maxlength="255"><?= $e($old['description'] ?? '') ?></textarea>
        <?php if (!empty($errors['description'])): ?>
          <div class="field-error"><?= $e($errors['description']) ?></div>
        <?php endif; ?>
      </div>
      <button class="btn btn-primary" type="submit">Simpan Kategori</button>
    </form>
  </section>
</div>
