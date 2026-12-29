<?php

declare(strict_types=1);

namespace KabarKampus\Service;

final class ProcessedImage
{
    public function __construct(
        public readonly string $key,
        public readonly string $bytes,
        public readonly string $mime,
        public readonly int $width,
        public readonly int $height,
        public readonly int $size,
        public readonly string $sha256,
    ) {
    }
}
