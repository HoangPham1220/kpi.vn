<?php

declare(strict_types=1);

require_once __DIR__ . '/support.php';

const KPI_SHOPIFY_DOMAIN = 'mageplaza.freshdesk.com';
const KPI_SHOPIFY_GROUP_ID = 24000010010;
const KPI_SHOPIFY_PAGE_SIZE = 30;
const KPI_SHOPIFY_MAX_PAGES = 10;

function kpiShopifyMonth(?string $value): int
{
    if ($value === null || !preg_match('/^(0?[1-9]|1[0-2])$/', $value)) {
        kpiShopifyFail('Cú pháp: php bin/kpi-shopify.php <month> <agent-slug>, month từ 1 đến 12.');
    }
    return (int) $value;
}

function kpiShopifyAgent(string $slug): string
{
    $agents = supportRocketAgents();
    if (!isset($agents[$slug])) {
        kpiShopifyFail('Agent không hợp lệ: ' . $slug . '. Các slug hợp lệ: ' . implode(', ', array_keys($agents)) . '.');
    }
    return $agents[$slug];
}

function kpiShopifyApiKey(string $path): string
{
    $key = is_file($path) ? trim((string) file_get_contents($path)) : '';
    if ($key === '') {
        kpiShopifyFail("API key không tồn tại hoặc không hợp lệ: {$path}.");
    }
    return $key;
}

function kpiShopifySearch(string $apiKey, string $query): array
{
    $tickets = [];
    for ($page = 1; $page <= KPI_SHOPIFY_MAX_PAGES; $page++) {
        $url = sprintf(
            'https://%s/api/v2/search/tickets?query=%s&page=%d',
            KPI_SHOPIFY_DOMAIN,
            rawurlencode('"' . $query . '"'),
            $page
        );
        $response = kpiShopifyGet($url, $apiKey);
        $rows = $response['results'] ?? null;
        if (!is_array($rows)) {
            kpiShopifyFail("Freshdesk search không hợp lệ ở page {$page}.");
        }
        foreach ($rows as $row) {
            if (is_array($row)) {
                $tickets[] = $row;
            }
        }
        if (count($rows) < KPI_SHOPIFY_PAGE_SIZE) {
            return $tickets;
        }
    }
    kpiShopifyFail('Freshdesk search đạt giới hạn 10 pages, dừng để tránh bỏ sót ticket.');
}

function kpiShopifyGet(string $url, string $apiKey): array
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
    curl_close($handle);
    if ($body === false || $status < 200 || $status >= 300) {
        kpiShopifyFail("Freshdesk API lỗi HTTP {$status}.");
    }
    $json = json_decode((string) $body, true);
    if (!is_array($json)) {
        kpiShopifyFail('Freshdesk API trả JSON không hợp lệ.');
    }
    return $json;
}

function kpiShopifyCalculate(array $tickets): array
{
    $points = ['Question' => 8, 'Issue' => 15, 'Problem' => 25];
    $details = [];
    $typeCounts = [];
    $breakdown = [
        'Question' => ['normal' => 0, 'night' => 0],
        'Issue' => ['normal' => 0, 'night' => 0],
        'Problem' => ['normal' => 0, 'night' => 0],
    ];
    $base = 0.0;
    $bonus = 0.0;
    $total = 0.0;
    $unclassified = [];
    foreach ($tickets as $ticket) {
        $type = (string) ($ticket['type'] ?? '');
        $extension = trim((string) ($ticket['custom_fields']['extension'] ?? ''));
        $tags = array_map('strtolower', array_map('trim', $ticket['tags'] ?? []));
        if (!array_key_exists($type, $points)) {
            $unclassified[] = ['id' => (int) ($ticket['id'] ?? 0), 'extension' => $extension, 'type' => $type];
            continue;
        }
        $hasAfterHours = in_array('after_hours', $tags, true) || in_array('after-hours', $tags, true);
        $basePoint = (float) $points[$type];
        $bonusPoint = $hasAfterHours ? $basePoint : 0.0;
        $point = $basePoint + $bonusPoint;
        $base += $basePoint;
        $bonus += $bonusPoint;
        $total += $point;
        $typeCounts[$type] = ($typeCounts[$type] ?? 0) + 1;
        $breakdown[$type][$hasAfterHours ? 'night' : 'normal']++;
        $details[] = [
            'ticket' => $ticket,
            'extension' => $extension,
            'type' => $type,
            'point' => $point,
            'status' => 'Tính điểm',
        ];
    }
    foreach ($unclassified as $ticket) {
        $typeCounts[$ticket['type']] = ($typeCounts[$ticket['type']] ?? 0) + 1;
    }
    return compact('details', 'typeCounts', 'breakdown', 'base', 'bonus', 'total', 'unclassified') + ['counted' => count($details)];
}

function kpiShopifyCsv(string $path, array $tickets): void
{
    $handle = fopen($path, 'wb');
    if ($handle === false) {
        kpiShopifyFail('Không thể ghi CSV: ' . $path);
    }
    fputcsv($handle, ['ID', 'Type', 'Extension', 'Group', 'Rocket Agent', 'Tags']);
    foreach ($tickets as $ticket) {
        fputcsv($handle, [
            $ticket['id'] ?? '',
            $ticket['type'] ?? '',
            $ticket['custom_fields']['extension'] ?? '',
            'Shopify TS',
            $ticket['custom_fields']['rocket_agent'] ?? '',
            implode(';', $ticket['tags'] ?? []),
        ]);
    }
    fclose($handle);
}

function kpiShopifyReport(string $path, array $result, int $year, int $month, string $query, DateTimeImmutable $now, string $rocketAgent): void
{
    $format = static fn(float $value): string => fmod($value, 1.0) === 0.0 ? (string) (int) $value : number_format($value, 1, '.', '');
    $order = ['Problem' => 1, 'Issue' => 2, 'Question' => 3];
    usort($result['details'], static function (array $a, array $b) use ($order): int {
        $type = ($order[$a['type']] ?? 4) <=> ($order[$b['type']] ?? 4);
        return $type !== 0 ? $type : ((int) $b['ticket']['id'] <=> (int) $a['ticket']['id']);
    });
    uksort($result['typeCounts'], static fn(string $a, string $b): int => ($order[$a] ?? 4) <=> ($order[$b] ?? 4));
    $monthName = str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $lines = [
        "# RP KPI Shopify tháng {$monthName}/{$year}", '',
        '## Phạm vi', '',
        '- Rocket Agent: **' . $rocketAgent . '**',
        '- Group: **Shopify TS**',
        '- Status: **Closed**, đóng trong tháng được chọn',
        '- Số ticket: **' . (count($result['details']) + count($result['unclassified'])) . '**',
        '- Cập nhật: `' . $now->format('Y-m-d H:i') . '`', '',
        '## Kết quả', '',
        '| ID | Extension | Type | Point |',
        '|---:|---|---|---:|',
    ];
    foreach ($result['details'] as $detail) {
        $lines[] = sprintf(
            '| %d | %s | %s | %s |',
            (int) $detail['ticket']['id'],
            str_replace('|', '\\|', $detail['extension'] ?: '-'),
            $detail['type'],
            $format((float) $detail['point'])
        );
    }
    foreach ($result['unclassified'] as $ticket) {
        $lines[] = sprintf('| %d | %s | %s | Chưa phân loại |', $ticket['id'], $ticket['extension'] ?: '-', $ticket['type']);
    }
    $breakdown = $result['breakdown'];
    $lines = array_merge($lines, [
        '',
        '## Shopify Detail', '',
        '| Agent | Question | Question Night | Issue | Issue Night | Problem | Problem Night | Shopify Total |',
        '|---|---:|---:|---:|---:|---:|---:|---:|',
        sprintf(
            '| %s | %d | %d | %d | %d | %d | %d | %s |',
            $rocketAgent,
            $breakdown['Question']['normal'],
            $breakdown['Question']['night'],
            $breakdown['Issue']['normal'],
            $breakdown['Issue']['night'],
            $breakdown['Problem']['normal'],
            $breakdown['Problem']['night'],
            $format((float) $result['total'])
        ),
    ]);
    $lines = array_merge($lines, [
        '',
        '- Ticket được tính: **' . count($result['details']) . '**',
        '- Ticket chưa phân loại: **' . count($result['unclassified']) . '**',
        '- Điểm cơ bản: **' . $format((float) $result['base']) . '**',
        '- Bonus ngoài giờ: **' . $format((float) $result['bonus']) . '**',
        '- **Tổng point: ' . $format((float) $result['total']) . '**', '',
        '## Context kỹ thuật', '',
        '- Query Freshdesk: `' . $query . '`',
        '- Rule: `ticket-data/kpi/shopify_point_rules.md`',
        '- Bonus `after_hours`/`after-hours` = 100% điểm cơ bản.',
    ]);
    if ($result['unclassified'] !== []) {
        $lines[] = '- Ticket chưa phân loại: `' . implode('`, `', array_column($result['unclassified'], 'id')) . '`.';
    }
    if (file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL) === false) {
        kpiShopifyFail('Không thể ghi RP: ' . $path);
    }
}

function kpiShopifyFail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
