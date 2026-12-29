/* Kabar Kampus — Interaksi ringan lokal tanpa framework */
document.addEventListener('DOMContentLoaded', function () {
  // Confirmation dialog for destructive POST forms (delete category/article).
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      var msg = form.getAttribute('data-confirm') || 'Lanjutkan tindakan ini?';
      if (!window.confirm(msg)) {
        event.preventDefault();
      }
    });
  });

  // Client-side preview for JPEG/PNG image upload (server still enforces full validation).
  var fileInput = document.getElementById('image-input');
  var previewWrap = document.getElementById('image-new-preview');
  var previewImg = document.getElementById('image-new-preview-img');
  if (fileInput && previewWrap && previewImg) {
    fileInput.addEventListener('change', function () {
      var file = fileInput.files && fileInput.files[0];
      if (!file) {
        previewWrap.classList.add('hidden');
        previewImg.removeAttribute('src');
        return;
      }
      if (file.type !== 'image/jpeg' && file.type !== 'image/png') {
        previewWrap.classList.add('hidden');
        return;
      }
      var reader = new FileReader();
      reader.onload = function (e) {
        if (typeof e.target.result === 'string') {
          previewImg.src = e.target.result;
          previewWrap.classList.remove('hidden');
        }
      };
      reader.readAsDataURL(file);
    });
  }
});
