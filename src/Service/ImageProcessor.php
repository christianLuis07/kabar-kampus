<?php

declare(strict_types=1);

namespace KabarKampus\Service;

use KabarKampus\Support\ValidationException;

/**
 * Validates and re-encodes uploaded cover images (JPEG and PNG only).
 *
 * Security checks performed BEFORE uploading to local storage or S3:
 * 1. Strict size limit (default 5 MiB).
 * 2. Rejects SVG, XML, script tags, executables, and unsupported formats.
 * 3. Inspects magic bytes and finfo MIME type (never trusts $_FILES['type'] or filename).
 * 4. Checks width, height, and total pixel count BEFORE decoding (anti decompression bomb).
 * 5. Decodes with GD and re-encodes pixels, stripping EXIF/metadata/trailing payloads.
 * 6. Assigns a cryptographically random object key under the configured prefix.
 */
final class ImageProcessor
{
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function __construct(
        private readonly string $prefix = 'articles/',
        private readonly int $maxBytes = 5_242_880,
        private readonly int $minDimension = 50,
        private readonly int $maxDimension = 4000,
        private readonly int $maxPixels = 16_000_000,
    ) {
    }

    /** @param array<string,mixed> $file */
    public function processUploadedFile(array $file): ProcessedImage
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new ValidationException(['image' => $this->uploadErrorMessage($error)]);
        }
        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new ValidationException(['image' => 'Berkas unggahan tidak valid.']);
        }
        return $this->processFilePath($tmpName, (string) ($file['name'] ?? ''));
    }

    public function processFilePath(string $path, string $originalName = ''): ProcessedImage
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ValidationException(['image' => 'Berkas gambar tidak dapat dibaca.']);
        }
        $size = filesize($path);
        if ($size === false || $size <= 0) {
            throw new ValidationException(['image' => 'Berkas gambar kosong.']);
        }
        if ($size > $this->maxBytes) {
            throw new ValidationException(['image' => sprintf('Ukuran gambar melebihi batas maksimum %.1f MB.', $this->maxBytes / 1_048_576)]);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new ValidationException(['image' => 'Gagal membaca isi berkas gambar.']);
        }
        return $this->processBytes($bytes, $originalName);
    }

    public function processBytes(string $bytes, string $originalName = ''): ProcessedImage
    {
        $rawSize = strlen($bytes);
        if ($rawSize <= 0) {
            throw new ValidationException(['image' => 'Berkas gambar kosong.']);
        }
        if ($rawSize > $this->maxBytes) {
            throw new ValidationException(['image' => sprintf('Ukuran gambar melebihi batas maksimum %.1f MB.', $this->maxBytes / 1_048_576)]);
        }

        // Reject explicitly dangerous extensions early (defense in depth; content checks still run).
        if ($originalName !== '' && preg_match('/\.(svgz?|php\d?|phtml|phar|exe|dll|sh|bat|cmd|ps1|js|html?|cgi)$/i', $originalName)) {
            throw new ValidationException(['image' => 'Format berkas tidak diperbolehkan. Hanya gambar JPEG atau PNG yang diterima.']);
        }

        // Reject executables & text/SVG signatures immediately.
        $head = substr($bytes, 0, 256);
        $headTrim = ltrim($head);
        if (
            str_starts_with($head, 'MZ') ||
            str_starts_with($head, "\x7FELF") ||
            str_starts_with($head, '#!') ||
            stripos($headTrim, '<svg') === 0 ||
            stripos($headTrim, '<?xml') === 0 ||
            stripos($headTrim, '<?php') === 0 ||
            stripos($headTrim, '<!doctype') === 0 ||
            stripos($headTrim, '<html') === 0
        ) {
            throw new ValidationException(['image' => 'Isi berkas bukan gambar JPEG/PNG yang sah (SVG/skrip/executable ditolak).']);
        }

        // Check magic bytes strictly.
        $magicMime = null;
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            $magicMime = 'image/jpeg';
        } elseif (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            $magicMime = 'image/png';
        }
        if ($magicMime === null) {
            throw new ValidationException(['image' => 'Tanda pengenal isi berkas tidak valid. Hanya JPEG dan PNG yang diizinkan.']);
        }

        // Cross-check with finfo.
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string) $finfo->buffer($bytes);
        if ($detectedMime !== $magicMime || !isset(self::ALLOWED_MIMES[$detectedMime])) {
            throw new ValidationException(['image' => 'Jenis MIME berkas tidak sesuai dengan format JPEG atau PNG.']);
        }

        // Inspect image dimensions BEFORE full GD decode to block decompression bombs.
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || count($info) < 3) {
            throw new ValidationException(['image' => 'Metadata dimensi gambar rusak atau tidak valid.']);
        }
        [$width, $height, $imgType] = [(int) $info[0], (int) $info[1], (int) $info[2]];
        $expectedType = $detectedMime === 'image/jpeg' ? IMAGETYPE_JPEG : IMAGETYPE_PNG;
        if ($imgType !== $expectedType) {
            throw new ValidationException(['image' => 'Tipe gambar tidak konsisten dengan header berkas.']);
        }
        if ($width < $this->minDimension || $height < $this->minDimension) {
            throw new ValidationException(['image' => sprintf('Dimensi gambar terlalu kecil (minimum %dx%d piksel).', $this->minDimension, $this->minDimension)]);
        }
        if ($width > $this->maxDimension || $height > $this->maxDimension) {
            throw new ValidationException(['image' => sprintf('Dimensi gambar melebihi batas maksimum %dx%d piksel.', $this->maxDimension, $this->maxDimension)]);
        }
        $pixels = $width * $height;
        if ($pixels > $this->maxPixels) {
            throw new ValidationException(['image' => sprintf('Total piksel gambar (%s) melebihi batas maksimum %s piksel.', number_format($pixels), number_format($this->maxPixels))]);
        }
        $this->assertMemoryBudget($pixels, $rawSize);

        // A single decoded canvas avoids doubling the memory of a 16 MP image.
        // GD encoding writes pixels, not the original EXIF or appended payload.
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new ValidationException(['image' => 'Gambar rusak dan gagal diproses ulang.']);
        }

        $bufferLevel = ob_get_level();
        ob_start();
        try {
            if ($detectedMime === 'image/png') {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $ok = $detectedMime === 'image/jpeg'
                ? imagejpeg($image, null, 86)
                : imagepng($image, null, 6);
            $cleanBytes = (string) ob_get_clean();
        } finally {
            if (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            unset($image);
        }

        if (!$ok || $cleanBytes === '') {
            throw new ValidationException(['image' => 'Gagal melakukan re-encode gambar.']);
        }
        $cleanSize = strlen($cleanBytes);
        if ($cleanSize > $this->maxBytes) {
            throw new ValidationException(['image' => sprintf('Hasil re-encode gambar melebihi batas %.1f MB.', $this->maxBytes / 1_048_576)]);
        }

        $ext = self::ALLOWED_MIMES[$detectedMime];
        $key = sprintf('%s%s/%s.%s', $this->prefix, gmdate('Y/m'), bin2hex(random_bytes(16)), $ext);

        return new ProcessedImage(
            key: $key,
            bytes: $cleanBytes,
            mime: $detectedMime,
            width: $width,
            height: $height,
            size: $cleanSize,
            sha256: hash('sha256', $cleanBytes),
        );
    }

    private function assertMemoryBudget(int $pixels, int $rawSize): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '-1') {
            return;
        }
        $multiplier = match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        $available = (int) $limit * $multiplier - memory_get_usage(true);
        // GD decoding may temporarily hold two pixel buffers; reserve encoder headroom.
        $estimated = $pixels * 8 + $rawSize * 2 + 8 * 1024 * 1024;
        if ($estimated > $available) {
            throw new ValidationException(['image' => 'Resolusi gambar terlalu besar untuk memori server. Perkecil gambar lalu unggah kembali.']);
        }
    }

    private function uploadErrorMessage(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf('Ukuran berkas melebihi batas maksimum %.1f MB.', $this->maxBytes / 1_048_576),
            UPLOAD_ERR_PARTIAL => 'Unggahan gambar terputus. Silakan coba lagi.',
            default => 'Terjadi kesalahan saat menerima berkas gambar.',
        };
    }
}
