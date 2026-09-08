<?php

declare(strict_types=1);

/**
 * Endpoint cho nút Refresh: đặt yêu cầu chạy lại KPI cả một tháng, cho tất cả
 * agent đang có mặt trên trang.
 *
 * Web KHÔNG tự chạy CLI. Nó gọi `sudo -u miles bin/refresh.sh`, script đó mới
 * là chỗ đọc API key và ghi data root. www-data không cần quyền gì thêm trên
 * data root, và không bao giờ chạm vào API key.
 *
 * Nhiều lớp chặn vì Apache lắng nghe *:80 (không chỉ localhost) và máy này còn
 * host hàng chục site khác:
 *   1. Chỉ POST
 *   2. Chỉ từ loopback
 *   3. Origin phải cùng host
 *   4. Bắt buộc header riêng — chặn form POST chéo site
 *   5. Chỉ nhận tháng 1-12; danh sách agent do refresh.sh tự đọc từ đĩa
 */

require_once __DIR__ . '/../app/Render.php';
require_once __DIR__ . '/../app/KpiData.php';

$config = require __DIR__ . '/../config/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @param array<string,mixed> $extra */
function refreshFail(int $status, string $message, array $extra = []): never
{
    http_response_code($status);
    echo json_encode(
        ['status' => 'error', 'message' => $message] + $extra,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
    exit;
}

if (($config['refresh_enabled'] ?? true) !== true) {
    refreshFail(403, 'Nút refresh đang tắt trong config.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    refreshFail(405, 'Chỉ nhận POST.');
}

$remote = $_SERVER['REMOTE_ADDR'] ?? '';
$allowed = $config['refresh_allow_ips'] ?? ['127.0.0.1', '::1'];
if (!in_array($remote, $allowed, true)) {
    refreshFail(403, 'Chỉ chạy được từ chính máy này.', ['remote' => $remote]);
}

// fetch() cùng origin luôn gửi Origin cho POST; thiếu hoặc lệch là đáng ngờ.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host = $_SERVER['HTTP_HOST'] ?? '';
if ($origin === '' || parse_url($origin, PHP_URL_HOST) !== explode(':', $host)[0]) {
    refreshFail(403, 'Origin không hợp lệ.');
}

// Form HTML thường không gửi được header tuỳ ý, và preflight cross-origin sẽ
// trượt vì endpoint không trả CORS header nào.
if (($_SERVER['HTTP_X_KPI_REFRESH'] ?? '') !== '1') {
    refreshFail(403, 'Thiếu header xác nhận.');
}

$month = (string) ($_POST['month'] ?? '');

if (preg_match('/^(0?[1-9]|1[0-2])$/', $month) !== 1) {
    refreshFail(400, 'Tháng không hợp lệ.');
}

// Web không chọn agent nữa: refresh.sh tự đọc danh sách từ data root. Ở đây chỉ
// chặn sớm trường hợp chưa có ai để chạy, cho thông báo dễ hiểu hơn exit code.
if (KpiData::slugsWithData($config) === []) {
    refreshFail(409, 'Chưa có agent nào có data để chạy lại.');
}

$script = realpath(__DIR__ . '/../bin/refresh.sh');
if ($script === false) {
    refreshFail(500, 'Không thấy bin/refresh.sh.');
}

$command = sprintf(
    '/usr/bin/sudo -n -u %s %s %s 2>&1',
    escapeshellarg($config['refresh_run_as'] ?? 'miles'),
    escapeshellarg($script),
    escapeshellarg((string) (int) $month)
);

// Mỗi agent ~4,5s, chạy lần lượt nên phải nới hẳn so với bản chạy một người.
set_time_limit(600);
exec($command, $lines, $exit);
$raw = trim(implode("\n", $lines));
$decoded = json_decode($raw, true);

if ($exit === 0 && is_array($decoded) && in_array($decoded['status'] ?? '', ['success', 'partial'], true)) {
    echo json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// refresh.sh bận (4) là trạng thái bình thường, không phải lỗi hệ thống.
if ($exit === 4) {
    refreshFail(409, $decoded['message'] ?? 'Đang có lượt refresh khác chạy.');
}

// sudo chưa cấu hình thì stderr rất khó hiểu với người dùng — dịch ra tiếng người.
if (str_contains($raw, 'a password is required') || str_contains($raw, 'not allowed to execute')) {
    refreshFail(500, 'Chưa cài dòng sudoers. Xem deploy/sudoers-kpi-site trong README.');
}

error_log('[kpi.vn refresh] exit=' . $exit . ' out=' . $raw);
refreshFail(500, $decoded['message'] ?? ('Refresh lỗi (exit ' . $exit . ').'));
