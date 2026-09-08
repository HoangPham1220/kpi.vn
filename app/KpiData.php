<?php

declare(strict_types=1);

require_once __DIR__ . '/Shift.php';

/**
 * Dựng payload cho trang KPI từ RP + CSV mà bộ tool ticket-support đã ghi ra
 * data root.
 *
 * Nguồn sự thật vẫn là các file trong `<data_dir>/kpi/YYYY_MM/`:
 *   magento_YYYY_MM_<agent>_rp.md   ← số tổng, bảng chi tiết
 *   magento_YYYY_MM_<agent>.csv     ← tag của từng ticket
 *   shopify_...                     ← tương tự
 * Site không tự tính điểm ticket, chỉ đọc lại con số RP đã chốt — tránh đẻ ra
 * một bộ công thức thứ hai lệch với CLI.
 */
final class KpiData
{
    private string $kpiDir;

    private Shift $shift;

    /** slug => giá trị `Rocket Agent` đọc từ RP, điền trong build(). */
    private array $labels = [];

    public function __construct(private array $config)
    {
        $this->kpiDir = $config['data_dir'] . '/kpi';
        $this->shift = new Shift($config['data_dir'], $config['points']);
    }

    public function build(): array
    {
        $timezone = new DateTimeZone($this->config['timezone']);
        $now = new DateTimeImmutable('now', $timezone);

        $months = [];
        foreach ($this->availableMonths() as $key) {
            [$year, $month] = array_map('intval', explode('-', $key));
            $entry = $this->month($year, $month);
            if ($entry !== null) {
                $months[$key] = $entry;
            }
        }

        // Nhãn picker chỉ kèm năm khi cửa sổ vắt qua hai năm, để "Tháng 12" và
        // "Tháng 1" không bị đọc nhầm là cùng một năm.
        $years = array_unique(array_map(static fn(array $m): int => $m['year'], $months));
        foreach ($months as $key => $entry) {
            $months[$key]['pickerLabel'] = count($years) > 1
                ? sprintf('Tháng %d/%s', $entry['month'], substr((string) $entry['year'], -2))
                : 'Tháng ' . $entry['month'];
        }

        // Danh sách agent suy ra từ chính data đã dựng: ai có RP thì có mặt.
        // Nhãn lấy nguyên giá trị `Rocket Agent` trong RP nên khớp Freshdesk.
        $this->labels = [];
        foreach ($months as $entry) {
            foreach ($entry as $slug => $value) {
                if (is_array($value) && isset($value['name'])) {
                    $this->labels[$slug] = (string) $value['name'];
                }
            }
        }

        return [
            'meta' => [
                'stamp' => $now->format('Y-m-d H:i'),
                'today' => $now->format('d/m'),
                'year' => (int) $now->format('Y'),
                'currentMonth' => $now->format('Y-m'),
                'rates' => $this->shift->rates(),
                'shiftFetchedAt' => $this->shift->fetchedAt(),
                'timezone' => $timezone->getName(),
            ],
            'agents' => $this->orderAgents($this->labels),
            'months' => $months,
        ];
    }

    /**
     * Các tháng có thư mục KPI, cũ → mới, cắt còn `months_limit` tháng gần nhất.
     *
     * @return list<string> khoá `YYYY-MM`
     */
    private function availableMonths(): array
    {
        if (!is_dir($this->kpiDir)) {
            return [];
        }
        $keys = [];
        foreach ((array) scandir($this->kpiDir) as $name) {
            if (is_string($name)
                && preg_match('/^(\d{4})_(\d{2})$/', $name, $m) === 1
                && is_dir($this->kpiDir . '/' . $name)
            ) {
                $keys[] = $m[1] . '-' . $m[2];
            }
        }
        sort($keys);
        $limit = max(1, (int) $this->config['months_limit']);

        return array_slice($keys, -$limit);
    }

    /**
     * Slug có RP trong một thư mục tháng, suy từ tên file.
     *
     * @return list<string>
     */
    private static function slugsInDir(string $dir): array
    {
        $slugs = [];
        foreach ((array) scandir($dir) as $name) {
            if (is_string($name)
                && preg_match('/^(?:magento|shopify)_\d{4}_\d{2}_([a-z0-9_-]+)_rp\.md$/', $name, $m) === 1
            ) {
                $slugs[$m[1]] = true;
            }
        }
        $slugs = array_keys($slugs);
        sort($slugs);

        return $slugs;
    }

    /**
     * Slug có data trong cửa sổ tháng đang hiển thị. Dùng cho endpoint refresh:
     * chỉ cho refresh người đã có mặt trên trang.
     *
     * @return list<string>
     */
    public static function slugsWithData(array $config): array
    {
        $self = new self($config);
        $slugs = [];
        foreach ($self->availableMonths() as $key) {
            [$year, $month] = array_map('intval', explode('-', $key));
            $dir = sprintf('%s/%04d_%02d', $self->kpiDir, $year, $month);
            if (is_dir($dir)) {
                $slugs = array_merge($slugs, self::slugsInDir($dir));
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * Thứ tự dropdown: ai được khai trong config đứng trước theo đúng thứ tự đó,
     * còn lại xếp theo nhãn — để steve/tony không nhảy chỗ khi thêm người mới.
     *
     * @param array<string,string> $labels
     * @return list<array{key:string,label:string}>
     */
    private function orderAgents(array $labels): array
    {
        $preferred = array_keys($this->config['agents'] ?? []);
        $head = [];
        foreach ($preferred as $slug) {
            if (isset($labels[$slug])) {
                $head[] = $slug;
                unset($labels[$slug]);
            }
        }
        $tail = array_keys($labels);
        usort($tail, static fn(string $a, string $b): int => strcoll($labels[$a], $labels[$b]));

        $out = [];
        foreach ([...$head, ...$tail] as $slug) {
            $out[] = ['key' => $slug, 'label' => $this->labelFor($slug)];
        }

        return $out;
    }

    /** Nhãn hiển thị: ưu tiên override trong config, mặc định lấy từ RP. */
    private function labelFor(string $slug): string
    {
        $override = $this->config['agent_labels'][$slug] ?? null;

        return is_string($override) && $override !== '' ? $override : ($this->labels[$slug] ?? $slug);
    }

    /** Trả `null` nếu tháng chưa có RP nào — bỏ qua hẳn thay vì dựng bảng rỗng. */
    private function month(int $year, int $month): ?array
    {
        $mm = str_pad((string) $month, 2, '0', STR_PAD_LEFT);
        $dir = sprintf('%s/%04d_%s', $this->kpiDir, $year, $mm);
        if (!is_dir($dir)) {
            return null;
        }

        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $entry = [
            'label' => sprintf('Tháng %d/%d', $month, $year),
            'month' => $month,
            'mm' => $mm,
            'year' => $year,
            'from' => $start->format('Y-m-d'),
            'to' => $start->modify('+1 month')->format('Y-m-d'),
        ];

        $slugs = self::slugsInDir($dir);
        foreach ($slugs as $slug) {
            $entry[$slug] = $this->agent($dir, $year, $mm, $slug);
        }

        return $slugs === [] ? null : $entry;
    }

    private function agent(string $dir, int $year, string $mm, string $slug): array
    {
        $magentoMd = self::read(sprintf('%s/magento_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug));
        $shopifyMd = self::read(sprintf('%s/shopify_%04d_%s_%s_rp.md', $dir, $year, $mm, $slug));
        $magentoTags = self::csvTags(sprintf('%s/magento_%04d_%s_%s.csv', $dir, $year, $mm, $slug));
        $shopifyTags = self::csvTags(sprintf('%s/shopify_%04d_%s_%s.csv', $dir, $year, $mm, $slug));

        $magentoRows = array_map(
            static function (array $row) use ($magentoTags): array {
                $row['tag'] = $magentoTags[$row['id']] ?? '';

                return $row;
            },
            self::rpRows($magentoMd)
        );

        $shopifyRows = array_map(
            static function (array $row) use ($shopifyTags): array {
                $tag = strtolower($shopifyTags[$row['id']] ?? '');

                return [
                    'id' => $row['id'],
                    'type' => $row['type'],
                    'pt' => $row['pt'],
                    'night' => str_contains($tag, 'after-hours') || str_contains($tag, 'after_hours'),
                ];
            },
            self::rpRows($shopifyMd)
        );

        // Không có tên trong sheet phân ca thì KHÔNG tra: tra bằng slug sẽ ra 0 ca
        // và trông y hệt "đã tra, không có ca nào" — hai chuyện khác nhau.
        $person = $this->config['shift_persons'][$slug] ?? null;
        $shift = $person === null
            ? ['status' => 'missing_person', 'evening_shifts' => 0, 'weekend_shifts' => 0,
               'holiday_shifts' => 0, 'evening_points' => 0, 'weekend_points' => 0,
               'holiday_points' => 0, 'points' => 0, 'detail' => []]
            : $this->shift->points(sprintf('%04d-%s', $year, $mm), $person);

        $magentoPoints = self::rpNumber($magentoMd, 'Tổng point');
        $shopifyPoints = self::rpNumber($shopifyMd, 'Tổng point');

        return [
            'name' => self::rocketAgent($magentoMd) ?? self::rocketAgent($shopifyMd) ?? $slug,
            'shiftPerson' => $person ?? '—',
            'updated' => self::rpStamp($magentoMd) ?? self::rpStamp($shopifyMd),
            'magento' => [
                'tickets' => (int) self::rpNumber($magentoMd, 'Số ticket'),
                'points' => $magentoPoints,
                'base' => self::rpNumber($magentoMd, 'Điểm cơ bản'),
                'bonus' => self::rpNumber($magentoMd, 'Bonus'),
                'unclassified' => (int) self::rpNumber($magentoMd, 'Ticket chưa phân loại'),
                'zero' => (int) self::rpNumber($magentoMd, 'Ticket 0 điểm'),
                'types' => self::rpTypes($magentoMd),
                'rows' => $magentoRows,
            ],
            'shopify' => [
                'tickets' => (int) self::rpNumber($shopifyMd, 'Số ticket'),
                'points' => $shopifyPoints,
                'base' => self::rpNumber($shopifyMd, 'Điểm cơ bản'),
                'bonus' => self::rpNumber($shopifyMd, 'Bonus ngoài giờ'),
                'unclassified' => (int) self::rpNumber($shopifyMd, 'Ticket chưa phân loại'),
                'detail' => self::rpShopifyDetail($shopifyMd),
                'rows' => $shopifyRows,
            ],
            'shift' => [
                'status' => $shift['status'],
                'evening' => $shift['evening_shifts'],
                'weekend' => $shift['weekend_shifts'],
                'holiday' => $shift['holiday_shifts'],
                'eveningPts' => $shift['evening_points'],
                'weekendPts' => $shift['weekend_points'],
                'holidayPts' => $shift['holiday_points'],
                'points' => $shift['points'],
                'specialDays' => $this->specialDays($shift),
            ],
            'ticketPoints' => $magentoPoints + $shopifyPoints,
            'total' => $magentoPoints + $shopifyPoints + $shift['points'],
        ];
    }

    /**
     * Ca cuối tuần và ngày lễ để liệt kê dưới thẻ điểm ca.
     * Chuỗi trong `detail` có dạng `2026-09-01 chiều lễ`.
     */
    private function specialDays(array $shift): array
    {
        $weekdays = [
            'Mon' => 'T2', 'Tue' => 'T3', 'Wed' => 'T4', 'Thu' => 'T5',
            'Fri' => 'T6', 'Sat' => 'T7', 'Sun' => 'CN',
        ];
        $rates = $this->shift->rates();
        $days = [];
        foreach (['holiday', 'weekend'] as $tier) {
            foreach ($shift['detail'][$tier] ?? [] as $line) {
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\s+(sáng|chiều|tối)/u', (string) $line, $m) !== 1) {
                    continue;
                }
                $date = new DateTimeImmutable("{$m[1]}-{$m[2]}-{$m[3]}");
                $days[] = [
                    'd' => $m[3] . '/' . $m[2],
                    'w' => $weekdays[$date->format('D')] ?? $date->format('D'),
                    'kind' => $tier === 'holiday' ? 'Lễ' : 'Cuối tuần',
                    'slot' => 'Ca ' . $m[4],
                    'pt' => $rates[$tier],
                ];
            }
        }
        usort($days, static fn(array $a, array $b): int => strcmp($a['d'], $b['d']));

        return $days;
    }

    private static function read(string $path): string
    {
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** Bảng `## Kết quả` của RP: `| ID | Extension | Type | Point |`. */
    private static function rpRows(string $markdown): array
    {
        if (preg_match('/## Kết quả\R\R(.*?)\R\R/su', $markdown, $matches) !== 1) {
            return [];
        }
        $rows = [];
        foreach (explode("\n", trim($matches[1])) as $line) {
            if (preg_match('/^\|\s*(\d+)\s*\|(.*?)\|(.*?)\|\s*([\d.]+)\s*\|$/u', trim($line), $cells) !== 1) {
                continue;
            }
            $extension = trim($cells[2]);
            $rows[] = [
                'id' => (int) $cells[1],
                'ext' => ($extension === '-' || $extension === 'N/a') ? '' : $extension,
                'type' => trim($cells[3]),
                'pt' => 0 + $cells[4],
            ];
        }

        return $rows;
    }

    /** Nhãn số trong RP có hai dạng: `- Nhãn: **12**` và `- **Nhãn: 12**`. */
    private static function rpNumber(string $markdown, string $label): float
    {
        $pattern = '/' . preg_quote($label, '/') . ':\s*\*{0,2}([\d.]+)\*{0,2}/u';

        return preg_match($pattern, $markdown, $matches) === 1 ? 0 + $matches[1] : 0.0;
    }

    private static function rpStamp(string $markdown): ?string
    {
        return preg_match('/Cập nhật:\s*`([^`]+)`/u', $markdown, $matches) === 1 ? $matches[1] : null;
    }

    private static function rocketAgent(string $markdown): ?string
    {
        return preg_match('/Rocket Agent:\s*\*\*(.+?)\*\*/u', $markdown, $matches) === 1 ? $matches[1] : null;
    }

    /** Bảng `## Số lượng ticket theo Type`. */
    private static function rpTypes(string $markdown): array
    {
        if (preg_match('/## Số lượng ticket theo Type\R\R(.*?)\R\R/su', $markdown, $matches) !== 1) {
            return [];
        }
        $types = [];
        foreach (explode("\n", trim($matches[1])) as $line) {
            if (preg_match('/^\|\s*(Problem|Issue|Question)\s*\|\s*(\d+)\s*\|$/u', trim($line), $cells) === 1) {
                $types[$cells[1]] = (int) $cells[2];
            }
        }

        return $types;
    }

    /** Bảng `## Shopify Detail`: 6 cột đếm trước cột tổng. */
    private static function rpShopifyDetail(string $markdown): array
    {
        $keys = ['Question', 'Question Night', 'Issue', 'Issue Night', 'Problem', 'Problem Night'];
        if (preg_match('/^\|\s*[^|]*\([^|]*\)\s*\|(.+)\|$/mu', $markdown, $matches) !== 1) {
            return array_fill_keys($keys, 0);
        }
        $cells = array_map('trim', explode('|', $matches[1]));
        $detail = [];
        foreach ($keys as $index => $key) {
            $detail[$key] = (int) ($cells[$index] ?? 0);
        }

        return $detail;
    }

    /** Tag từng ticket lấy từ CSV (cột 6), dùng để gắn nhãn bonus và cờ ngoài giờ. */
    private static function csvTags(string $path): array
    {
        if (!is_file($path) || ($handle = fopen($path, 'r')) === false) {
            return [];
        }
        fgetcsv($handle);
        $tags = [];
        while (($row = fgetcsv($handle)) !== false) {
            if (isset($row[0]) && ctype_digit((string) $row[0])) {
                $tags[(int) $row[0]] = trim((string) ($row[5] ?? ''));
            }
        }
        fclose($handle);

        return $tags;
    }
}
