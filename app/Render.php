<?php

declare(strict_types=1);

/**
 * Nhồi payload vào template và trả HTML hoàn chỉnh.
 */
final class Render
{
    public function __construct(private string $templatePath)
    {
    }

    public function page(array $payload): string
    {
        if (!is_file($this->templatePath)) {
            throw new RuntimeException('Thiếu template: ' . $this->templatePath);
        }

        // JSON_HEX_TAG là bắt buộc: payload nằm trong <script>, chuỗi chứa "</script>"
        // mà không escape sẽ cắt đứt block script.
        $json = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_HEX_TAG
        );
        if ($json === false) {
            throw new RuntimeException('Không encode được payload: ' . json_last_error_msg());
        }

        $html = str_replace('__PAYLOAD__', $json, (string) file_get_contents($this->templatePath));
        if (str_contains($html, '__PAYLOAD__')) {
            throw new RuntimeException('Template còn placeholder chưa thay.');
        }

        return $html;
    }

    /** Trang lỗi tối giản, dùng khi chưa đọc được data — không lộ stack trace. */
    public static function error(string $message, string $hint = ''): string
    {
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

        return '<!doctype html><html lang="vi"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>KPI — chưa có dữ liệu</title>'
            . '<style>html{color-scheme:light dark}'
            . 'body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;'
            . 'font:15px/1.6 -apple-system,BlinkMacSystemFont,system-ui,"Segoe UI",sans-serif;'
            . 'background:#F2F2F7;color:#1C1C1E}'
            . '@media(prefers-color-scheme:dark){body{background:#000;color:#F5F5F7}.box{background:#1C1C1E!important}}'
            . '.box{max-width:560px;background:#fff;border-radius:16px;padding:28px 32px;'
            . 'box-shadow:0 1px 2px rgba(16,18,30,.05),0 8px 24px -12px rgba(16,18,30,.16)}'
            . 'h1{margin:0 0 12px;font-size:19px}p{margin:0 0 10px}'
            . 'code{font-family:ui-monospace,Menlo,monospace;font-size:13px;'
            . 'background:rgba(118,118,128,.12);padding:2px 6px;border-radius:6px}'
            . '</style></head><body><div class="box"><h1>Chưa dựng được trang KPI</h1>'
            . '<p>' . $esc($message) . '</p>'
            . ($hint !== '' ? '<p>' . $hint . '</p>' : '')
            . '</div></body></html>';
    }
}
