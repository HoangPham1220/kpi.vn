<?php

declare(strict_types=1);

/**
 * Điểm ca trực, đọc từ snapshot `shift/shift.json` trong data root.
 *
 * Site chỉ ĐỌC snapshot, không tự kéo lại sheet phân ca — đúng luật "data lịch
 * trực không tự làm mới". File `shift.json` do bên ngoài đặt vào data root;
 * thiếu nó thì điểm ca là 0 và trạng thái nói rõ lý do, không đoán số ca.
 */
final class Shift
{
    private ?array $store;

    private array $rates;

    public function __construct(string $dataDir, array $fallbackRates)
    {
        $this->store = self::loadStore($dataDir . '/shift/shift.json');
        $this->rates = [
            'evening' => (int) ($this->store['points']['evening'] ?? $fallbackRates['evening']),
            'weekend' => (int) ($this->store['points']['weekend'] ?? $fallbackRates['weekend']),
            // shift.json hiện không ghi đơn giá lễ nên hầu như luôn rơi về config.
            'holiday' => (int) ($this->store['points']['holiday'] ?? $fallbackRates['holiday']),
        ];
    }

    public function rates(): array
    {
        return $this->rates;
    }

    public function fetchedAt(): ?string
    {
        $value = $this->store['fetched_at'] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Điểm ca của một người trong một tháng.
     *
     * `status`:
     *  - `missing_data`  : chưa có file snapshot
     *  - `missing_month` : có file nhưng tháng đó rỗng (ngoài cửa sổ 3 tháng)
     *  - `ok`            : tính được
     */
    public function points(string $monthKey, string $person): array
    {
        $empty = [
            'status' => 'missing_data',
            'month' => $monthKey,
            'person' => $person,
            'evening_shifts' => 0,
            'weekend_shifts' => 0,
            'holiday_shifts' => 0,
            'evening_points' => 0,
            'weekend_points' => 0,
            'holiday_points' => 0,
            'points' => 0,
            'detail' => ['evening' => [], 'weekend' => [], 'holiday' => []],
        ];

        if ($this->store === null) {
            return $empty;
        }

        $days = $this->store['days'][$monthKey] ?? null;
        if (!is_array($days) || $days === []) {
            return ['status' => 'missing_month'] + $empty;
        }

        $detail = ['evening' => [], 'weekend' => [], 'holiday' => []];
        foreach ($days as $day) {
            if (!is_array($day)) {
                continue;
            }
            $tier = self::dayTier($day);
            $suffix = $tier === 'holiday' ? ' lễ' : ' T7/CN';

            if (trim((string) ($day['morning'] ?? '')) === $person) {
                // Ca sáng chỉ tồn tại ở ngày lễ / cuối tuần. Ngày thường lỡ có
                // thì vẫn giữ giá cuối tuần thay vì bỏ qua mất điểm.
                $detail[$tier ?? 'weekend'][] = ($day['date'] ?? '') . ' sáng' . $suffix;
            }
            if (trim((string) ($day['evening'] ?? '')) === $person) {
                $detail[$tier ?? 'evening'][] = ($day['date'] ?? '') . ($tier === null ? ' tối' : ' chiều' . $suffix);
            }
        }

        $shifts = array_map('count', $detail);
        $points = [];
        foreach ($shifts as $tier => $count) {
            $points[$tier] = $count * $this->rates[$tier];
        }

        return [
            'status' => 'ok',
            'month' => $monthKey,
            'person' => $person,
            'evening_shifts' => $shifts['evening'],
            'weekend_shifts' => $shifts['weekend'],
            'holiday_shifts' => $shifts['holiday'],
            'evening_points' => $points['evening'],
            'weekend_points' => $points['weekend'],
            'holiday_points' => $points['holiday'],
            'points' => array_sum($points),
            'detail' => $detail,
        ];
    }

    /** Lễ được xét trước nên lễ rơi vào T7/CN vẫn ăn giá lễ. */
    private static function dayTier(array $day): ?string
    {
        if ((bool) ($day['holiday'] ?? false)) {
            return 'holiday';
        }
        $weekday = strtolower(substr(trim((string) ($day['weekday'] ?? '')), 0, 3));
        if (in_array($weekday, ['sat', 'sun'], true) || (bool) ($day['weekend'] ?? false)) {
            return 'weekend';
        }

        return null;
    }

    private static function loadStore(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || !isset($decoded['days']) || !is_array($decoded['days'])) {
            // File hỏng được coi như thiếu data: trang vẫn lên với điểm ca 0 và
            // báo rõ, thay vì đổ trắng màn hình.
            return null;
        }

        return $decoded;
    }
}
