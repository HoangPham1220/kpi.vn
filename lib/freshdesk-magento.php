<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

const KPI_MAGENTO_DOMAIN = 'mageplaza.freshdesk.com';
const KPI_MAGENTO_GROUP_ID = 6000128465;
const KPI_MAGENTO_PAGE_SIZE = 30;
const KPI_MAGENTO_MAX_PAGES = 10;

function parseMonth(?string $value): int
{
    if ($value === null || !preg_match('/^(0?[1-9]|1[0-2])$/', $value)) {
        fail('Cú pháp: php bin/kpi-magento.php <month> <agent-slug>, month từ 1 đến 12.');
    }
    return (int) $value;
}

function resolveRocketAgent(string $slug): string
{
    $agents = supportRocketAgents();
    if (!isset($agents[$slug])) {
        fail('Agent không hợp lệ: ' . $slug . '. Các slug hợp lệ: ' . implode(', ', array_keys($agents)) . '.');
    }
    return $agents[$slug];
}

function loadApiKey(string $path): string
{
    $key = is_file($path) ? trim((string) file_get_contents($path)) : '';
    if ($key === '') {
        fail("API key không tồn tại hoặc không hợp lệ: {$path}. Tạo từ .freshdesk_api_key.example và chmod 600.");
    }
    return $key;
}

function fetchSearchTickets(string $apiKey, string $query): array
{
    $tickets = [];
    $total = null;
    for ($page = 1; $page <= KPI_MAGENTO_MAX_PAGES; $page++) {
        $url = sprintf(
            'https://%s/api/v2/search/tickets?query=%s&page=%d',
            KPI_MAGENTO_DOMAIN,
            rawurlencode('"' . $query . '"'),
            $page
        );
        $response = httpGetJson($url, $apiKey);
        if (!isset($response['results']) || !is_array($response['results'])) {
            fail("Freshdesk trả về search ticket không hợp lệ ở page {$page}.");
        }
        $total ??= (int) ($response['total'] ?? 0);
        foreach ($response['results'] as $ticket) {
            if (is_array($ticket)) {
                $tickets[] = $ticket;
            }
        }
        if (count($response['results']) < KPI_MAGENTO_PAGE_SIZE) {
            return $tickets;
        }
    }
    if ($total !== null && $total > KPI_MAGENTO_MAX_PAGES * KPI_MAGENTO_PAGE_SIZE) {
        fail('Freshdesk có quá 10 pages, dừng để tránh bỏ sót ticket.');
    }
    fail('Freshdesk search đạt giới hạn 10 pages, dừng để tránh bỏ sót ticket.');
}

function httpGetJson(string $url, string $apiKey): array
{
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $apiKey . ':X',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $error = curl_error($handle);
    curl_close($handle);
    if ($body === false || $status < 200 || $status >= 300) {
        fail("Freshdesk API lỗi HTTP {$status}" . ($error !== '' ? ": {$error}" : '') . '.');
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded)) {
        fail('Freshdesk API trả JSON không hợp lệ.');
    }
    return $decoded;
}

function loadClassification(string $path): array
{
    $handle = fopen($path, 'rb');
    if ($handle === false) {
        fail('Không thể đọc file extension classification: ' . $path);
    }
    $headers = fgetcsv($handle);
    $map = [];
    while (($row = fgetcsv($handle)) !== false) {
        foreach ($headers ?: [] as $index => $class) {
            $extension = trim((string) ($row[$index] ?? ''));
            if ($extension !== '') {
                $map[mb_strtolower($extension)] = $class;
            }
        }
    }
    fclose($handle);
    return $map;
}

function calculateTickets(array $tickets, array $classification): array
{
    $typePoints = ['Question' => 10, 'Issue' => 20];
    $classPoints = [
        'Simple' => 45,
        'Simple-medium' => 51,
        'Medium' => 57,
        'Medium-complex' => 63,
        'Complex' => 69,
    ];
    $bonusRates = [
        'mp_cloud' => 2.0,
        'mp_ultimate' => 0.5,
        'mp_enterprise' => 1.0,
        'hard_problem' => 1.0,
        'mp_weekend' => 1.0,
        'after_hours' => 1.0,
        'after-hours' => 1.0,
        'mp_holiday' => 2.0,
    ];
    $aliases = [
        'configurable preselect' => 'configurable product preselect',
        'google xml sitemap' => 'sitemap',
    ];
    $details = [];
    $basePoints = 0.0;
    $bonusPoints = 0.0;
    $totalPoints = 0.0;
    $unclassified = [];
    $zeroPointTickets = [];
    $countedTickets = 0;

    foreach ($tickets as $ticket) {
        $type = (string) ($ticket['type'] ?? '');
        $extension = trim((string) ($ticket['custom_fields']['extension'] ?? ''));
        $tags = array_map('strtolower', array_map('trim', $ticket['tags'] ?? []));
        $isReopen = in_array('reopen', $tags, true) || in_array('ticket_reopen', $tags, true);
        $isRefund = $type === 'Refund';
        $class = null;
        $base = $typePoints[$type] ?? null;
        if (in_array($type, ['Problem', 'Installation'], true)) {
            $lookup = mb_strtolower($extension);
            $lookup = $aliases[$lookup] ?? $lookup;
            $class = $classification[$lookup] ?? null;
            $base = $class !== null ? ($classPoints[$class] ?? null) : null;
        }
        if (!$isRefund && !$isReopen && $base === null) {
            $unclassified[] = [
                'id' => (int) ($ticket['id'] ?? 0),
                'extension' => $extension,
                'type' => $type,
            ];
            continue;
        }
        if ($isRefund || $isReopen) {
            $zeroPointTickets[] = (int) ($ticket['id'] ?? 0);
            $details[] = compact('ticket', 'extension', 'type', 'class') + [
                'point' => 0.0,
                'bonus_tag' => $isReopen ? 'reopen' : 'Refund',
                'status' => '0 điểm',
            ];
            continue;
        }
        $selectedRate = 0.0;
        $selectedTag = '';
        foreach ($tags as $tag) {
            if (($bonusRates[$tag] ?? 0.0) > $selectedRate) {
                $selectedRate = $bonusRates[$tag];
                $selectedTag = $tag;
            }
        }
        $point = $base * (1 + $selectedRate);
        $basePoints += $base;
        $bonusPoints += $base * $selectedRate;
        $totalPoints += $point;
        $countedTickets++;
        $details[] = compact('ticket', 'extension', 'type', 'class', 'base') + [
            'point' => $point,
            'bonus_tag' => $selectedTag,
            'status' => 'Tính điểm',
        ];
    }
    return compact(
        'details',
        'basePoints',
        'bonusPoints',
        'totalPoints',
        'unclassified',
        'zeroPointTickets',
        'countedTickets'
    );
}

function writeCsv(string $path, array $tickets): void
{
    $handle = fopen($path, 'wb');
    if ($handle === false) {
        fail('Không thể ghi CSV: ' . $path);
    }
    fputcsv($handle, ['ID', 'Type', 'Extension', 'Group', 'Rocket Agent', 'Tags']);
    foreach ($tickets as $ticket) {
        fputcsv($handle, [
            $ticket['id'] ?? '',
            $ticket['type'] ?? '',
            $ticket['custom_fields']['extension'] ?? '',
            'Magento TS',
            $ticket['custom_fields']['rocket_agent'] ?? '',
            implode(';', $ticket['tags'] ?? []),
        ]);
    }
    fclose($handle);
}

function writeReport(string $path, array $result, int $year, int $month, string $query, DateTimeImmutable $now, string $rocketAgent): void
{
    $format = static fn(float $value): string => fmod($value, 1.0) === 0.0 ? (string) (int) $value : number_format($value, 1, '.', '');
    $monthName = str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $typeOrder = [
        'Problem' => 1,
        'Installation' => 1,
        'Issue' => 2,
        'Question' => 3,
    ];
    $reportDetails = $result['details'];
    usort($reportDetails, static function (array $left, array $right) use ($typeOrder): int {
        $leftType = (string) $left['type'];
        $rightType = (string) $right['type'];
        $typeComparison = ($typeOrder[$leftType] ?? 4) <=> ($typeOrder[$rightType] ?? 4);
        return $typeComparison !== 0
            ? $typeComparison
            : ((int) ($left['ticket']['id'] ?? 0) <=> (int) ($right['ticket']['id'] ?? 0)) * -1;
    });
    $typeCounts = [];
    foreach (array_merge($reportDetails, $result['unclassified']) as $item) {
        $type = (string) ($item['type'] ?? 'Unknown');
        $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
    }
    uksort($typeCounts, static function (string $left, string $right) use ($typeOrder): int {
        return ($typeOrder[$left] ?? 4) <=> ($typeOrder[$right] ?? 4);
    });
    $lines = [
        "# RP KPI Magento tháng {$monthName}/{$year}", '',
        '## Phạm vi', '',
        '- Rocket Agent: **' . $rocketAgent . '**',
        '- Group: **Magento TS**',
        '- Status: **Closed**, đóng trong tháng được chọn',
        '- Số ticket: **' . (count($result['details']) + count($result['unclassified'])) . '**',
        '- Cập nhật: `' . $now->format('Y-m-d H:i') . '`', '',
        '## Kết quả', '',
        '| ID | Extension | Type | Point |',
        '|---:|---|---|---:|',
    ];
    foreach ($reportDetails as $detail) {
        $ticket = $detail['ticket'];
        $lines[] = sprintf(
            '| %d | %s | %s | %s |',
            (int) ($ticket['id'] ?? 0),
            str_replace('|', '\\|', (string) $detail['extension'] ?: '-'),
            (string) $detail['type'],
            $format((float) $detail['point'])
        );
    }
    foreach ($result['unclassified'] as $ticket) {
        $lines[] = sprintf('| %d | %s | %s | Chưa phân loại |', $ticket['id'], $ticket['extension'] ?: '-', $ticket['type']);
    }
    $lines = array_merge($lines, [
        '',
        '## Số lượng ticket theo Type', '',
        '| Type | Số lượng |',
        '|---|---:|',
    ]);
    foreach ($typeCounts as $type => $count) {
        $lines[] = sprintf('| %s | %d |', $type, $count);
    }
    $lines = array_merge($lines, [
        '',
        '- Tổng ticket: **' . (count($result['details']) + count($result['unclassified'])) . '**',
        '- Ticket được tính: **' . $result['countedTickets'] . '**',
        '- Ticket 0 điểm: **' . count($result['zeroPointTickets']) . '**',
        '- Ticket chưa phân loại: **' . count($result['unclassified']) . '**',
        '- Điểm cơ bản: **' . $format((float) $result['basePoints']) . '**',
        '- Bonus: **' . $format((float) $result['bonusPoints']) . '**',
        '- **Tổng point: ' . $format((float) $result['totalPoints']) . '**', '',
        '## Context kỹ thuật', '',
        '- Query Freshdesk: `' . $query . '`',
        '- Rule: `ticket-data/kpi/magento_point_rules.md`',
        '- Classification: `ticket-data/kpi/TS Formula KPI - Extension Classification.csv`',
        '- Không dùng Freshdesk responder/agent để xác định Rocket Agent.',
    ]);
    if ($result['zeroPointTickets'] !== []) {
        $lines[] = '- Ticket 0 điểm: `' . implode('`, `', $result['zeroPointTickets']) . '`';
    }
    if ($result['unclassified'] !== []) {
        $lines[] = '- Cần bổ sung classification cho: `' . implode('`, `', array_column($result['unclassified'], 'id')) . '`.';
    }
    if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL) === false) {
        fail('Không thể ghi RP: ' . $path);
    }
}

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
