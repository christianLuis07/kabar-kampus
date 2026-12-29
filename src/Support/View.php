<?php

declare(strict_types=1);

namespace KabarKampus\Support;

/** Minimal PHP template renderer with mandatory escaping helper. */
final class View
{
    public function __construct(private readonly string $templateDir)
    {
    }

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** Escape text and keep paragraph/line breaks (plain-text article body). */
    public static function paragraphs(string $text): string
    {
        $out = '';
        foreach (preg_split('/\n{2,}/', trim($text)) ?: [] as $para) {
            $out .= '<p>' . nl2br(self::e(trim($para)), false) . "</p>\n";
        }
        return $out;
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = null): string
    {
        $content = $this->renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }
        return $this->renderFile($layout, $data + ['content' => $content]);
    }

    /** @param array<string,mixed> $data */
    private function renderFile(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9/_-]+$#', $template)) {
            throw new \InvalidArgumentException('Nama template tidak valid.');
        }
        $file = $this->templateDir . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Template tidak ditemukan: ' . $template);
        }
        $e = [self::class, 'e'];
        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
            return (string) ob_get_clean();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }
    }
}
