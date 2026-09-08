<?php

declare(strict_types=1);

/**
 * Kéo tab `Bảng phân ca` từ Google Sheet về `<data_dir>/shift/shift.json`.
 *
 * Chỉ có nhánh GHI. Phần đọc lại file và tính điểm ca nằm ở `app/Shift.php` —
 * tách vậy để không tồn tại hai bản công thức điểm trong cùng repo.
 *
 * Các hàm bên dưới copy nguyên văn từ `ticket-support-claude/bin/shift.php`,
 * trừ `kpiShiftConfig()` và `kpiShiftStorePath()` viết lại để lấy giá trị từ
 * config của kpi.vn.
 *
 * `sheet_id` KHÔNG có giá trị mặc định trong code: phải khai ở
 * `config/config.local.php` (đã gitignore), nên repo không mang theo đường vào
 * bảng phân ca của công ty.
 */

require_once __DIR__ . '/support.php';

const KPI_SHIFT_SHEET_TAB = 'Bảng phân ca';
const KPI_SHIFT_POINT_EVENING = 150;
const KPI_SHIFT_POINT_WEEKEND = 300;
const KPI_SHIFT_POINT_HOLIDAY = 600;

/** Cột trong tab `Bảng phân ca`, đếm từ 0. */
const KPI_SHIFT_COL_DATE = 0;
const KPI_SHIFT_COL_DAY = 1;
const KPI_SHIFT_COL_MORNING = 6;
const KPI_SHIFT_COL_EVENING = 7;
const KPI_SHIFT_COL_WEEKEND = 8;
const KPI_SHIFT_COL_HOLIDAY = 9;

/**
 * Cấu hình sheet phân ca, lấy từ config của kpi.vn.
 *
 * `agents` ở đây chính là `shift_persons` (slug => tên trong sheet). Giữ tên
 * khoá `agents` để `kpiShiftUpdate()` copy nguyên văn về không phải sửa.
 *
 * @return array{sheet_id: string, tab: string, agents: array<string,string>, points: array<string,int>}
 */
function kpiShiftConfig(): array
{
    $config = kpiSiteConfig();
    $sheet = $config['shift_sheet'] ?? [];

    $sheetId = trim((string) ($sheet['sheet_id'] ?? ''));
    if (preg_match('/^[A-Za-z0-9_-]{20,}$/', $sheetId) !== 1) {
        kpiShiftFail("Chưa khai 'shift_sheet.sheet_id' hợp lệ trong config/config.local.php.");
    }

    $tab = trim((string) ($sheet['tab'] ?? KPI_SHIFT_SHEET_TAB));
    if ($tab === '') {
        kpiShiftFail("'shift_sheet.tab' không được để trống.");
    }

    $agents = $config['shift_persons'] ?? [];
    if (!is_array($agents) || $agents === []) {
        kpiShiftFail("'shift_persons' phải là map slug => tên trong sheet.");
    }

    $points = $config['points'] ?? [];

    return [
        'sheet_id' => $sheetId,
        'tab' => $tab,
        'agents' => array_map(static fn($name): string => trim((string) $name), $agents),
        'points' => [
            'evening' => (int) ($points['evening'] ?? KPI_SHIFT_POINT_EVENING),
            'weekend' => (int) ($points['weekend'] ?? KPI_SHIFT_POINT_WEEKEND),
            'holiday' => (int) ($points['holiday'] ?? KPI_SHIFT_POINT_HOLIDAY),
        ],
    ];
}

function kpiShiftStorePath(): string
{
    return resolveSupportDataDir() . '/shift/shift.json';
}

function kpiShiftTimezone(): DateTimeZone
{
    return new DateTimeZone(getenv('SUPPORT_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
}

/**
 * Tháng trước, tháng hiện tại, tháng sau — tính theo anchor hoặc theo `now`.
 *
 * @return array<int, string>
 */
function kpiShiftTargetMonths(?string $anchor = null): array
{
    $timezone = kpiShiftTimezone();
    $base = $anchor === null
        ? new DateTimeImmutable('now', $timezone)
        : new DateTimeImmutable($anchor . '-01', $timezone);
    $current = $base->modify('first day of this month');
    return [
        $current->modify('-1 month')->format('Y-m'),
        $current->format('Y-m'),
        $current->modify('+1 month')->format('Y-m'),
    ];
}

function kpiShiftCurrentMonthKey(?string $anchor = null): string
{
    return kpiShiftTargetMonths($anchor)[1];
}

function kpiShiftSheetUrl(string $sheetId, string $tab): string
{
    return sprintf(
        'https://docs.google.com/spreadsheets/d/%s/gviz/tq?tqx=out:csv&sheet=%s',
        $sheetId,
        rawurlencode($tab)
    );
}

function kpiShiftFetch(string $url): string
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => ['Accept: text/csv'],
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($body === false) {
        kpiShiftFail('Không gọi được Google Sheets: ' . $error);
    }
    if ($status < 200 || $status >= 300) {
        kpiShiftFail("Google Sheets trả HTTP {$status}. Kiểm tra sheet còn chia sẻ link công khai không.");
    }
    $body = (string) $body;
    if ($body === '' || str_starts_with(ltrim($body), '<')) {
        kpiShiftFail('Google Sheets trả HTML thay vì CSV. Sheet không public hoặc tên tab sai.');
    }
    return $body;
}

/**
 * @return array<int, array<int, string>>
 */
function kpiShiftParseCsv(string $csv): array
{
    $stream = fopen('php://temp', 'r+');
    if ($stream === false) {
        kpiShiftFail('Không mở được buffer để đọc CSV.');
    }
    fwrite($stream, $csv);
    rewind($stream);
    $rows = [];
    while (($row = fgetcsv($stream)) !== false) {
        if ($row === [null] || $row === false) {
            continue;
        }
        $rows[] = array_map(static fn($cell): string => trim((string) $cell), $row);
    }
    fclose($stream);
    if ($rows === []) {
        kpiShiftFail('CSV rỗng, không có dòng nào để đọc.');
    }
    return $rows;
}

/**
 * Layout của tab có thể bị đổi. Kiểm tra header trước khi tin vào chỉ số cột.
 *
 * @param array<int, array<int, string>> $rows
 */
function kpiShiftAssertLayout(array $rows): void
{
    foreach (array_slice($rows, 0, 5) as $row) {
        $morning = kpiShiftFlatten($row[KPI_SHIFT_COL_MORNING] ?? '');
        $evening = kpiShiftFlatten($row[KPI_SHIFT_COL_EVENING] ?? '');
        if (str_contains($morning, 'Ca sáng thứ 7') && str_contains($evening, 'Ca tối')) {
            return;
        }
    }
    kpiShiftFail(
        'Không tìm thấy header quen thuộc ở cột G/H (`TS - Ca sáng thứ 7/lễ`, `TS - Ca tối`). '
        . 'Layout tab đã đổi, cập nhật lại KPI_SHIFT_COL_* trước khi chạy tiếp.'
    );
}

function kpiShiftFlatten(string $value): string
{
    return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
}

/**
 * @return array{date: string, weekday: string, morning: string, evening: string, weekend: bool, holiday: bool}|null
 */
function kpiShiftRow(array $row): ?array
{
    $rawDate = $row[KPI_SHIFT_COL_DATE] ?? '';
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $rawDate, $matches) !== 1) {
        return null;
    }
    $date = sprintf('%04d-%02d-%02d', (int) $matches[3], (int) $matches[1], (int) $matches[2]);
    if (!checkdate((int) $matches[1], (int) $matches[2], (int) $matches[3])) {
        return null;
    }
    return [
        'date' => $date,
        'weekday' => $row[KPI_SHIFT_COL_DAY] ?? '',
        'morning' => $row[KPI_SHIFT_COL_MORNING] ?? '',
        'evening' => $row[KPI_SHIFT_COL_EVENING] ?? '',
        'weekend' => strtoupper($row[KPI_SHIFT_COL_WEEKEND] ?? '') === 'TRUE',
        'holiday' => strtoupper($row[KPI_SHIFT_COL_HOLIDAY] ?? '') === 'TRUE',
    ];
}

function kpiShiftUpdate(?string $anchor = null): array
{
    $config = kpiShiftConfig();
    $months = kpiShiftTargetMonths($anchor);
    $url = kpiShiftSheetUrl($config['sheet_id'], $config['tab']);
    $rows = kpiShiftParseCsv(kpiShiftFetch($url));
    kpiShiftAssertLayout($rows);

    $days = [];
    $skipped = 0;
    foreach ($rows as $row) {
        $day = kpiShiftRow($row);
        if ($day === null) {
            $skipped++;
            continue;
        }
        if (!in_array(substr($day['date'], 0, 7), $months, true)) {
            continue;
        }
        $days[$day['date']] = $day;
    }
    ksort($days);

    $buckets = array_fill_keys($months, []);
    foreach ($days as $date => $day) {
        $buckets[substr($date, 0, 7)][] = $day;
    }

    // KHÁC bản gốc trong ticket-support-claude, cố ý.
    //
    // Sheet phân ca chỉ giữ từ tháng hiện tại trở đi. Cửa sổ snapshot lại trượt
    // theo `now`, nên tháng cũ nhất trong cửa sổ luôn kéo về rỗng — và bản gốc
    // ghi đè thẳng, xoá mất điểm ca của tháng đó. Bằng chứng: snapshot fetch
    // 25/08 có `2026-07` rỗng, chạy lại 08/09 thì tới lượt `2026-08` bị rỗng.
    //
    // Ở đây tháng nào sheet không còn trả về mà snapshot cũ đang có thì giữ
    // nguyên. Update trở thành thao tác cộng dồn, không phá dữ liệu đã chốt.
    $previous = kpiShiftLoadStore();
    $kept = [];
    foreach ($months as $month) {
        if ($buckets[$month] === [] && !empty($previous['days'][$month])) {
            $buckets[$month] = $previous['days'][$month];
            $kept[] = $month;
        }
    }

    $now = new DateTimeImmutable('now', kpiShiftTimezone());
    $store = [
        'source' => [
            'sheet_id' => $config['sheet_id'],
            'tab' => $config['tab'],
            'url' => $url,
        ],
        'fetched_at' => $now->format('Y-m-d H:i'),
        'timezone' => $now->getTimezone()->getName(),
        'points' => $config['points'],
        'agents' => $config['agents'],
        'months' => $months,
        'current_month' => $months[1],
        'days' => $buckets,
    ];
    kpiShiftWriteStore($store);

    $counts = [];
    foreach ($months as $month) {
        $counts[$month] = count($buckets[$month]);
    }
    return [
        'status' => 'success',
        'action' => 'update',
        'file' => kpiShiftStorePath(),
        'fetched_at' => $store['fetched_at'],
        'months' => $months,
        'days_per_month' => $counts,
        'total_days' => count($days),
        'rows_ignored' => $skipped,
        // Tháng giữ lại từ snapshot cũ vì sheet không còn dữ liệu.
        'kept_from_previous' => $kept,
    ];
}

function kpiShiftWriteStore(array $store): void
{
    $path = kpiShiftStorePath();
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        kpiShiftFail('Không thể tạo thư mục shift: ' . $directory);
    }
    $json = json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($path, $json . PHP_EOL) === false) {
        kpiShiftFail('Không thể ghi file shift: ' . $path);
    }
}

/** @return array|null null khi chưa từng chạy `update`. */
function kpiShiftLoadStore(): ?array
{
    $path = kpiShiftStorePath();
    if (!is_file($path)) {
        return null;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded) || !isset($decoded['days']) || !is_array($decoded['days'])) {
        kpiShiftFail('File shift hỏng, chạy lại `php bin/shift.php update`: ' . $path);
    }
    return $decoded;
}

/**
 * Trạng thái data đã lưu. `needs_update` = true thì Claude phải hỏi user trước
 * khi gọi `update`, không tự chạy.
 */
function kpiShiftStatus(?string $anchor = null): array
{
    $store = kpiShiftLoadStore();
    $currentMonth = kpiShiftCurrentMonthKey($anchor);
    if ($store === null) {
        return [
            'status' => 'success',
            'action' => 'status',
            'file' => kpiShiftStorePath(),
            'data' => 'missing',
            'current_month' => $currentMonth,
            'has_current_month' => false,
            'needs_update' => true,
            'reason' => 'Chưa có file shift, cần chạy update-shift.',
        ];
    }
    $stored = array_keys($store['days']);
    $daysCurrent = count($store['days'][$currentMonth] ?? []);
    $hasCurrent = $daysCurrent > 0;
    return [
        'status' => 'success',
        'action' => 'status',
        'file' => kpiShiftStorePath(),
        'data' => 'ok',
        'fetched_at' => $store['fetched_at'] ?? null,
        'months' => $stored,
        'days_per_month' => array_map('count', $store['days']),
        'current_month' => $currentMonth,
        'has_current_month' => $hasCurrent,
        'needs_update' => !$hasCurrent,
        'reason' => $hasCurrent
            ? 'Tháng hiện tại đã có trong data đã lưu.'
            : 'Tháng hiện tại chưa có ngày nào trong data đã lưu, cần hỏi user có update-shift không.',
    ];
}

function kpiShiftJson(array $payload): string
{
    return json_encode(
        $payload,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
    ) . PHP_EOL;
}

function kpiShiftFail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
