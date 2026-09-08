<?php

declare(strict_types=1);

/**
 * Tính KPI cả một tháng cho MỌI Rocket Agent, kéo Freshdesk đúng một lượt mỗi
 * group. Đây là CLI duy nhất của kpi.vn — site không phụ thuộc repo nào khác.
 *
 * `lib/freshdesk-magento.php` / `lib/freshdesk-shopify.php` không lọc Rocket
 * Agent ở phía Freshdesk
 * — query chỉ có group + status + `closed_at`, việc lọc agent làm ở local. Nên
 * chạy chúng lần lượt cho N agent sẽ kéo lại đúng cùng một tập ticket N lần.
 * Với tháng 9/2026 (81 ticket Magento + 80 Shopify, 3 trang mỗi group) chạy 4
 * agent tốn 24 request và ~16 giây; script này dùng 6 request và ~4 giây, và
 * không tăng thêm khi có nhiều agent hơn.
 *
 * Logic tính điểm, CSV và RP nằm trong hai file lib/, copy nguyên văn từ
 * `ticket-support-claude` để RP sinh ra khớp từng byte với bản cũ.
 *
 * Dùng: php bin/kpi-refresh.php <month> [--only=slug1,slug2]
 */

require_once __DIR__ . '/../lib/support.php';
require_once __DIR__ . '/../lib/freshdesk-magento.php';
require_once __DIR__ . '/../lib/freshdesk-shopify.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    kpiMonthMain($argv);
}

function kpiMonthMain(array $argv): void
{
    $month = kpiRefreshParseMonth($argv[1] ?? null);
    $only = kpiMonthOnly(array_slice($argv, 2));

    $timezone = new DateTimeZone(getenv('SUPPORT_TIMEZONE') ?: 'Asia/Ho_Chi_Minh');
    $now = new DateTimeImmutable('now', $timezone);
    $year = (int) $now->format('Y');
    $mm = str_pad((string) $month, 2, '0', STR_PAD_LEFT);
    $start = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), $timezone);
    $end = $start->modify('+1 month');

    $dataDir = resolveSupportDataDir();
    $kpiDir = $dataDir . "/kpi/{$year}_{$mm}";
    $apiKey = loadApiKey(supportDefaultApiKeyFile());

    $magentoQuery = kpiMonthQuery(KPI_MAGENTO_GROUP_ID, $start, $end);
    $shopifyQuery = kpiMonthQuery(KPI_SHOPIFY_GROUP_ID, $start, $end);

    // Hai lượt kéo duy nhất của cả script.
    $magentoAll = fetchSearchTickets($apiKey, $magentoQuery);
    $shopifyAll = kpiShopifySearch($apiKey, $shopifyQuery);
    unset($apiKey);

    $agents = supportRocketAgents();
    $slugByName = array_flip($agents);

    $targets = kpiMonthTargets($magentoAll, $shopifyAll, $slugByName, $kpiDir, $year, $mm, $only);
    if ($targets['slugs'] === []) {
        kpiMonthFail('Tháng ' . $month . ' không có ticket nào gắn Rocket Agent hợp lệ.');
    }

    if (!is_dir($kpiDir) && !mkdir($kpiDir, 0775, true) && !is_dir($kpiDir)) {
        kpiMonthFail('Không thể tạo thư mục KPI: ' . $kpiDir);
    }

    $classification = loadClassification($dataDir . '/kpi/TS Formula KPI - Extension Classification.csv');
    $report = [];

    foreach ($targets['slugs'] as $slug) {
        $rocketAgent = $agents[$slug];

        $magentoTickets = kpiMonthPick($magentoAll, $rocketAgent);
        $magentoResult = calculateTickets($magentoTickets, $classification);
        writeCsv("{$kpiDir}/magento_{$year}_{$mm}_{$slug}.csv", $magentoTickets);
        writeReport(
            "{$kpiDir}/magento_{$year}_{$mm}_{$slug}_rp.md",
            $magentoResult,
            $year,
            $month,
            $magentoQuery,
            $now,
            $rocketAgent
        );

        $shopifyTickets = kpiMonthPick($shopifyAll, $rocketAgent);
        $shopifyResult = kpiShopifyCalculate($shopifyTickets);
        kpiShopifyCsv("{$kpiDir}/shopify_{$year}_{$mm}_{$slug}.csv", $shopifyTickets);
        kpiShopifyReport(
            "{$kpiDir}/shopify_{$year}_{$mm}_{$slug}_rp.md",
            $shopifyResult,
            $year,
            $month,
            $shopifyQuery,
            $now,
            $rocketAgent
        );

        $report[] = [
            'slug' => $slug,
            'rocket_agent' => $rocketAgent,
            'magento_tickets' => count($magentoTickets),
            'magento_points' => $magentoResult['totalPoints'],
            'shopify_tickets' => count($shopifyTickets),
            'shopify_points' => $shopifyResult['total'],
            'ticket_points' => $magentoResult['totalPoints'] + $shopifyResult['total'],
        ];
    }

    echo json_encode([
        'status' => 'success',
        'scope' => ['year' => $year, 'month' => $month],
        'fetched' => [
            'magento_tickets' => count($magentoAll),
            'shopify_tickets' => count($shopifyAll),
            'requests' => (int) ceil(count($magentoAll) / KPI_MAGENTO_PAGE_SIZE)
                + (int) ceil(count($shopifyAll) / KPI_SHOPIFY_PAGE_SIZE),
        ],
        'agents' => $report,
        'skipped' => $targets['skipped'],
        'generated_at' => $now->format('Y-m-d H:i'),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . PHP_EOL;
}

/** Dùng parser riêng để câu lỗi in đúng tên script này, không phải kpi-magento. */
function kpiRefreshParseMonth(?string $value): int
{
    if ($value === null || preg_match('/^(0?[1-9]|1[0-2])$/', $value) !== 1) {
        kpiMonthFail('Cú pháp: php bin/kpi-refresh.php <month> [--only=slug1,slug2], month từ 1 đến 12.');
    }
    return (int) $value;
}

/** `--only=steve,tony` để giới hạn, bỏ trống thì làm mọi agent tìm được. */
function kpiMonthOnly(array $arguments): ?array
{
    foreach ($arguments as $argument) {
        if (preg_match('/^--only=(.+)$/', $argument, $matches) === 1) {
            $slugs = array_values(array_filter(array_map('trim', explode(',', strtolower($matches[1])))));
            if ($slugs === []) {
                kpiMonthFail('--only rỗng.');
            }
            return $slugs;
        }
        kpiMonthFail('Option không hợp lệ: ' . $argument);
    }
    return null;
}

function kpiMonthQuery(int $groupId, DateTimeImmutable $start, DateTimeImmutable $end): string
{
    return sprintf(
        'status:5 AND group_id:%d AND closed_at:>\'%s\' AND closed_at:<\'%s\'',
        $groupId,
        $start->format('Y-m-d'),
        $end->format('Y-m-d')
    );
}

/**
 * Agent cần xuất RP = ai có ticket trong tháng, CỘNG ai đã có RP sẵn của tháng
 * đó. Vế sau là để RP cũ không bị bỏ lại số cũ khi ticket của họ đã chuyển hết
 * sang người khác — lúc đó phải ghi lại thành 0, không phải để nguyên.
 *
 * @param array<string,string> $slugByName  'Steve (Hoàng)' => 'steve'
 * @return array{slugs: list<string>, skipped: list<array{rocket_agent: string, tickets: int}>}
 */
function kpiMonthTargets(
    array $magentoAll,
    array $shopifyAll,
    array $slugByName,
    string $kpiDir,
    int $year,
    string $mm,
    ?array $only
): array {
    $seen = [];
    $unknown = [];
    foreach ([...$magentoAll, ...$shopifyAll] as $ticket) {
        $name = $ticket['custom_fields']['rocket_agent'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            continue;
        }
        if (isset($slugByName[$name])) {
            $seen[$slugByName[$name]] = true;
            continue;
        }
        // Giá trị lạ so với danh sách 24 choice: không tự đặt slug, báo ra để
        // người dùng bổ sung `rocket_agents` trong config/local.php.
        $unknown[$name] = ($unknown[$name] ?? 0) + 1;
    }

    foreach (glob("{$kpiDir}/{magento,shopify}_{$year}_{$mm}_*_rp.md", GLOB_BRACE) ?: [] as $file) {
        if (preg_match('/^(?:magento|shopify)_\d{4}_\d{2}_([a-z0-9_-]+)_rp\.md$/', basename($file), $m) === 1) {
            $seen[$m[1]] = true;
        }
    }

    $slugs = array_keys($seen);
    if ($only !== null) {
        $slugs = array_values(array_intersect($slugs, $only));
    }
    sort($slugs);

    $skipped = [];
    foreach ($unknown as $name => $count) {
        $skipped[] = ['rocket_agent' => $name, 'tickets' => $count];
    }

    return ['slugs' => $slugs, 'skipped' => $skipped];
}

/** @return list<array<string,mixed>> ticket của một Rocket Agent, mới nhất trước. */
function kpiMonthPick(array $tickets, string $rocketAgent): array
{
    $picked = array_values(array_filter(
        $tickets,
        static fn(array $ticket): bool => ($ticket['custom_fields']['rocket_agent'] ?? null) === $rocketAgent
    ));
    usort($picked, static fn(array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));

    return $picked;
}

function kpiMonthFail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
