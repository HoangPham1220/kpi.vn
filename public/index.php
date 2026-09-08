<?php

declare(strict_types=1);

/**
 * kpi.vn — trang KPI Rocket Agent.
 *
 * Mỗi request dựng lại payload từ RP trong data root, nên trang luôn khớp với
 * lần chạy `kpi-magento.php` / `kpi-shopify.php` gần nhất mà không cần build.
 *
 * Site chỉ ĐỌC. Không gọi Freshdesk, không gọi Google Sheet, không ghi gì vào
 * data root.
 */

require_once __DIR__ . '/../app/KpiData.php';
require_once __DIR__ . '/../app/Render.php';

$config = require __DIR__ . '/../config/config.php';

try {
    if (!is_dir($config['data_dir'])) {
        throw new RuntimeException('Không thấy data root: ' . $config['data_dir']);
    }

    $payload = (new KpiData($config))->build();

    if ($payload['months'] === []) {
        http_response_code(503);
        echo Render::error(
            'Data root có thật nhưng chưa tháng nào có RP KPI trong ' . $config['data_dir'] . '/kpi/.',
            'Chạy <code>php ' . htmlspecialchars($config['tool_root'], ENT_QUOTES, 'UTF-8')
                . '/bin/kpi-month.php &lt;month&gt;</code> rồi tải lại trang.'
        );
        exit;
    }

    // ?json=1 để soi payload thô khi debug — cùng dữ liệu trang đang hiển thị.
    if (isset($_GET['json'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION
        );
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    // Số liệu đổi ngay khi CLI chạy lại, nên không cho cache.
    header('Cache-Control: no-store, must-revalidate');

    echo (new Render(__DIR__ . '/../templates/site.html'))->page($payload);
} catch (Throwable $e) {
    error_log('[kpi.vn] ' . $e->getMessage());
    http_response_code(500);
    echo Render::error(
        $e->getMessage(),
        'Kiểm tra <code>config/config.local.php</code> hoặc quyền đọc data root.'
    );
}
