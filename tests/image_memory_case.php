<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

$format = $argv[1] ?? 'jpeg';
if (!in_array($format, ['jpeg', 'png'], true)) {
    exit(2);
}

// Release the fixture canvas before measuring application processing.
$image = imagecreatetruecolor(4000, 4000);
imagealphablending($image, false);
imagesavealpha($image, true);
imagefill($image, 0, 0, imagecolorallocatealpha($image, 27, 54, 93, 40));
ob_start();
$format === 'jpeg' ? imagejpeg($image, null, 85) : imagepng($image, null, 6);
$bytes = (string) ob_get_clean();
unset($image);

$processor = new KabarKampus\Service\ImageProcessor();
$rejectedMaximum = false;
try {
    $processor->processBytes($bytes, 'fixture.' . $format);
} catch (KabarKampus\Support\ValidationException $error) {
    $rejectedMaximum = str_contains($error->errors()['image'] ?? '', 'memori server');
}
unset($bytes);

$image = imagecreatetruecolor(3000, 3000);
imagealphablending($image, false);
imagesavealpha($image, true);
imagefill($image, 0, 0, imagecolorallocatealpha($image, 27, 54, 93, 40));
ob_start();
$format === 'jpeg' ? imagejpeg($image, null, 85) : imagepng($image, null, 6);
$bytes = (string) ob_get_clean();
unset($image);

$result = $processor->processBytes($bytes, 'fixture.' . $format);
$decoded = imagecreatefromstring($result->bytes);
$color = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
unset($decoded);

echo json_encode([
    'rejected_maximum' => $rejectedMaximum,
    'width' => $result->width,
    'height' => $result->height,
    'mime' => $result->mime,
    'alpha' => $color['alpha'],
    'peak_bytes' => memory_get_peak_usage(),
], JSON_THROW_ON_ERROR) . PHP_EOL;
