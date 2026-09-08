<?php

declare(strict_types=1);

/**
 * Kéo lại lịch trực từ Google Sheet vào `<data_dir>/shift/shift.json`.
 *
 * CỐ Ý KHÔNG nối vào nút Refresh trên trang: data lịch trực chỉ làm mới khi
 * người dùng chủ động gõ lệnh. Thiếu data thì điểm ca là 0 và trang nói rõ lý
 * do, chứ không đoán số ca.
 *
 * Snapshot luôn gồm đúng ba tháng: trước, hiện tại, sau. Kéo với `--anchor`
 * khác sẽ đẩy tháng ngoài cửa sổ ra khỏi file.
 *
 * Dùng:
 *   php bin/shift-update.php status
 *   php bin/shift-update.php update [--anchor=YYYY-MM]
 */

require_once __DIR__ . '/../lib/shift-sheet.php';

$argv = $_SERVER['argv'] ?? [];
$action = $argv[1] ?? 'status';
$anchor = null;

foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/^--anchor=(\d{4}-\d{2})$/', $argument, $matches) === 1) {
        $anchor = $matches[1];
        continue;
    }
    kpiShiftFail('Option không hợp lệ: ' . $argument);
}

switch ($action) {
    case 'status':
        echo kpiShiftJson(kpiShiftStatus($anchor)), PHP_EOL;
        break;

    case 'update':
        echo kpiShiftJson(kpiShiftUpdate($anchor)), PHP_EOL;
        break;

    default:
        kpiShiftFail('Cú pháp: php bin/shift-update.php <status|update> [--anchor=YYYY-MM]');
}
