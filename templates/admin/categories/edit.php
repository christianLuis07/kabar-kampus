<div class="section-bar">
  <h1>Ubah Kategori</h1>
  <a class="btn btn-secondary btn-sm" href="/admin/kategori">&larr; Kembali</a>
</div>

<div class="panel container-narrow">
  <form method="post" action="/admin/kategori/<?= (int) $category['id'] ?>/update">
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
    <div class="form-actions">
      <button class="btn btn-primary" type="submit">Simpan Perubahan</button>
      <a class="btn btn-secondary" href="/admin/kategori">Batal</a>
    </div>
  </form>
</div>
