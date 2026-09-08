<?php

declare(strict_types=1);

/**
 * Ba hàm mà `freshdesk-magento.php` và `freshdesk-shopify.php` cần.
 *
 * Bản gốc trong `ticket-support-claude/config/paths.php` lấy giá trị từ
 * `config/local.php` của repo đó. Ở đây lấy từ `config/config.php` của kpi.vn,
 * nên site không còn phụ thuộc repo kia.
 *
 * Tên hàm giữ nguyên như bản gốc để hai file thư viện copy về không phải sửa
 * một dòng nào — đổi tên là mở đường cho sai lệch công thức tính điểm.
 */

/** @return array<string,mixed> */
function kpiSiteConfig(): array
{
    static $config;

    return $config ??= require __DIR__ . '/../config/config.php';
}

function resolveSupportDataDir(?string $dataDir = null): string
{
    if (is_string($dataDir) && trim($dataDir) !== '') {
        return rtrim(trim($dataDir), '/');
    }

    return rtrim((string) kpiSiteConfig()['data_dir'], '/');
}

function supportDefaultApiKeyFile(): string
{
    $path = trim((string) (kpiSiteConfig()['api_key_file'] ?? ''));
    if ($path === '') {
        fwrite(STDERR, "Chưa khai 'api_key_file' trong config/config.local.php.\n");
        exit(1);
    }

    return $path;
}

/**
 * Slug KPI => giá trị custom field `Rocket Agent` trên Freshdesk.
 *
 * Danh sách lấy từ `GET /api/v2/ticket_fields` (field `rocket_agent`), giữ đúng
 * thứ tự Freshdesk trả về. Quy ước slug: phần tên trước dấu ngoặc, bỏ dấu,
 * viết thường. Ghi đè bằng khoá `rocket_agents` trong config.
 *
 * @return array<string, string>
 */
function supportRocketAgents(): array
{
    $defaults = [
        'nghia' => 'Nghĩa (Karlis)',
        'logan' => 'Logan (An)',
        'steve' => 'Steve (Hoàng)',
        'tony' => 'Tony (Hữu)',
        'cs-team' => 'CS Team',
        'tram' => 'Trâm (Anna)',
        'chuc' => 'Chức (Neil)',
        'ha' => 'Hà (Elle)',
        'brian' => 'Brian',
        'nga' => 'Nga (Summer)',
        'jacker' => 'Jacker',
        'linh' => 'Linh (Luna)',
        'thai' => 'Thai (Eric)',
        'dev' => 'Dev',
        'trung' => 'Trung (Prime)',
        'dung' => 'Dũng (Hank)',
        'nam' => 'Nam (Masu)',
        'phu' => 'Phú (Onesh)',
        'chien' => 'Chiến(Lee)',
        'quang' => 'Quang (Ares)',
        'hieu' => 'Hiếu (Titan)',
        'dat' => 'Đạt (Ace)',
        'nhat' => 'Nhật (Dom)',
        'giap' => 'Giáp (Shox)',
    ];

    $configured = kpiSiteConfig()['rocket_agents'] ?? [];
    if (!is_array($configured) || $configured === []) {
        return $defaults;
    }

    return array_merge($defaults, array_map(static fn($v): string => trim((string) $v), $configured));
}
