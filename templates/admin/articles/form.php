<?php
$isEdit = ($mode === 'edit' && is_array($article));
$action = $isEdit ? '/admin/berita/' . (int) $article['id'] . '/update' : '/admin/berita/simpan';
?>

<div class="section-bar">
  <h1><?= $isEdit ? 'Ubah Berita' : 'Tulis Berita Baru' ?></h1>
  <div class="actions-cell">
    <?php if ($isEdit && ($article['status'] ?? '') === 'published'): ?>
      <a class="btn btn-secondary btn-sm" href="/berita/<?= $e(rawurlencode((string) $article['slug'])) ?>">Lihat Halaman Publik</a>
    <?php endif; ?>
    <a class="btn btn-secondary btn-sm" href="/admin/berita">&larr; Daftar Berita</a>
  </div>
</div>

<div class="panel">
  <?php if (!empty($errors['article'])): ?>
    <div class="alert alert-error"><?= $e($errors['article']) ?></div>
  <?php endif; ?>

  <form method="post" action="<?= $e($action) ?>" enctype="multipart/form-data">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

    <div class="field">
      <label for="title">Judul Berita</label>
      <input id="title" type="text" name="title" value="<?= $e($old['title'] ?? '') ?>" required maxlength="200">
      <?php if (!empty($errors['title'])): ?>
        <div class="field-error"><?= $e($errors['title']) ?></div>
      <?php endif; ?>
    </div>

    <div class="admin-two-col">
      <div class="field">
        <label for="category_id">Kategori</label>
        <select id="category_id" name="category_id" required>
          <option value="">-- Pilih Kategori --</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= (int) $cat['id'] ?>" <?= (string) ($old['category_id'] ?? '') === (string) $cat['id'] ? 'selected' : '' ?>>
              <?= $e($cat['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <?php if (!empty($errors['category_id'])): ?>
          <div class="field-error"><?= $e($errors['category_id']) ?></div>
        <?php endif; ?>
      </div>

      <div class="field">
        <label for="status">Status Publikasi</label>
        <select id="status" name="status" required>
          <option value="draft" <?= ($old['status'] ?? 'draft') === 'draft' ? 'selected' : '' ?>>Draft (tidak tampil ke publik)</option>
          <option value="published" <?= ($old['status'] ?? '') === 'published' ? 'selected' : '' ?>>Dipublikasikan (tampil di portal)</option>
        </select>
        <?php if (!empty($errors['status'])): ?>
          <div class="field-error"><?= $e($errors['status']) ?></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="field">
      <label for="summary">Ringkasan (opsional — otomatis dari isi jika dikosongkan)</label>
      <textarea id="summary" name="summary" rows="2" maxlength="400"><?= $e($old['summary'] ?? '') ?></textarea>
      <?php if (!empty($errors['summary'])): ?>
        <div class="field-error"><?= $e($errors['summary']) ?></div>
      <?php endif; ?>
    </div>

    <div class="field">
      <label for="body">Isi Berita (Teks Biasa)</label>
      <textarea id="body" name="body" rows="12" required><?= $e($old['body'] ?? '') ?></textarea>
      <div class="field-help">Gunakan teks biasa dan pisahkan paragraf dengan baris kosong. Seluruh tag HTML akan di-escape otomatis saat ditampilkan.</div>
      <?php if (!empty($errors['body'])): ?>
        <div class="field-error"><?= $e($errors['body']) ?></div>
      <?php endif; ?>
    </div>

    <div class="field">
      <label for="image-input"><?= $isEdit && !empty($article['image_key']) ? 'Ganti Gambar Utama (JPEG/PNG)' : 'Gambar Utama (opsional, JPEG/PNG)' ?></label>
      <input id="image-input" type="file" name="image" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
      <div class="field-help">Hanya JPEG atau PNG, maks. 5 MB, dimensi 50×50 hingga 4000×4000 (maks. 16 juta piksel). Gambar di-re-encode ulang di server sebelum disimpan.</div>
      <?php if (!empty($errors['image'])): ?>
        <div class="field-error"><?= $e($errors['image']) ?></div>
      <?php endif; ?>

      <div id="image-new-preview" class="image-preview-box hidden">
        <img id="image-new-preview-img" src="" alt="Pratinjau gambar baru">
      </div>

      <?php if ($isEdit && !empty($article['image_key'])): ?>
        <div class="image-preview-box">
          <img src="/media/berita/<?= (int) $article['id'] ?>" alt="<?= $e($article['image_alt'] ?: $article['title']) ?>">
        </div>
        <div class="field-help">
          Object key: <code><?= $e($article['image_key']) ?></code>
          (<?= (int) $article['image_width'] ?>×<?= (int) $article['image_height'] ?> px, <?= number_format((int) $article['image_size'] / 1024, 1) ?> KB)
        </div>
        <div class="checkbox-row">
          <input id="remove_image" type="checkbox" name="remove_image" value="1">
          <label for="remove_image">Hapus gambar utama saat menyimpan</label>
        </div>
      <?php endif; ?>
    </div>

    <div class="field">
      <label for="image_alt">Keterangan / Teks Alternatif Gambar (opsional)</label>
      <input id="image_alt" type="text" name="image_alt" value="<?= $e($old['image_alt'] ?? '') ?>" maxlength="200">
      <?php if (!empty($errors['image_alt'])): ?>
        <div class="field-error"><?= $e($errors['image_alt']) ?></div>
      <?php endif; ?>
    </div>

    <div class="form-actions">
      <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Simpan Perubahan' : 'Simpan Berita' ?></button>
      <a class="btn btn-secondary" href="/admin/berita">Batal</a>
    </div>
  </form>
</div>
