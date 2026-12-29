<?php

declare(strict_types=1);

namespace KabarKampus\Support;

final class Text
{
    public static function slugify(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($translit !== false) {
            $text = $translit;
        }
        $text = (string) preg_replace('/[^a-z0-9]+/', '-', $text);
        $text = trim($text, '-');
        $text = substr($text, 0, 120);
        return rtrim($text, '-') ?: 'item';
    }

    public static function excerpt(string $body, int $max = 200): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $body));
        if (mb_strlen($flat) <= $max) {
            return $flat;
        }
        $cut = mb_substr($flat, 0, $max);
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > $max * 0.6) {
            $cut = mb_substr($cut, 0, $space);
        }
        return rtrim($cut, " ,.;:") . '…';
    }

    /** Normalise user text: trims, strips control chars except newline/tab. */
    public static function clean(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        if (!mb_check_encoding($value, 'UTF-8')) {
            return '';
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[^\P{C}\n\t]/u', '', $value);
        return trim($value);
    }

    public static function formatDate(?string $datetime): string
    {
        if ($datetime === null || $datetime === '') {
            return '-';
        }
        $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
        $ts = strtotime($datetime);
        if ($ts === false) {
            return '-';
        }
        return (int) date('j', $ts) . ' ' . $months[(int) date('n', $ts)] . ' ' . date('Y', $ts) . ', ' . date('H.i', $ts) . ' WIB';
    }
}
