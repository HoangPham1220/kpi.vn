<?php

declare(strict_types=1);

/**
 * Cấu hình kpi.vn.
 *
 * Site tự chạy độc lập: `bin/kpi-refresh.php` gọi Freshdesk và ghi RP, `public/`
 * đọc lại RP đó. Không require code của repo nào khác.
 *
 * Muốn đổi đường dẫn hay danh sách agent thì tạo `config/config.local.php` trả
 * về array ghi đè, không sửa file này.
 *
 * Thứ tự ưu tiên: biến môi trường > config.local.php > mặc định dưới đây.
 */

return (static function (): array {
    $defaults = [
        // Nơi bộ tool ticket-support ghi RP KPI và snapshot lịch trực.
        'data_dir' => '/var/www/html/ce249b/ticket-data',

        // File chứa Freshdesk API key, quyền 0600, KHÔNG nằm trong repo.
        // Chỉ cần cho nút Refresh / bin/kpi-refresh.php; chỉ xem thì bỏ trống.
        'api_key_file' => '',

        // Ghi đè map slug => giá trị `Rocket Agent`. Bỏ trống thì dùng đủ 24
        // choice khai trong lib/support.php.
        'rocket_agents' => [],

        // Thứ tự ưu tiên trên dropdown. Danh sách agent KHÔNG lấy từ đây —
        // trang tự phát hiện ai có RP trong data root. Khai ở đây chỉ để ghim
        // vài người lên đầu; ai không khai vẫn hiện, xếp sau theo nhãn.
        'agents' => [
            'steve' => 'Steve',
            'tony' => 'Tony',
        ],

        // Ghi đè nhãn dropdown. Bỏ trống thì lấy nguyên giá trị `Rocket Agent`
        // trong RP, tức khớp đúng chữ hiện trên Freshdesk.
        'agent_labels' => [],

        // Sheet phân ca cho bin/shift-update.php. KHÔNG để sheet_id ở đây —
        // khai trong config.local.php (đã gitignore) để repo không mang theo
        // đường vào bảng phân ca.
        'shift_sheet' => [
            'sheet_id' => '',
            'tab' => 'Bảng phân ca',
        ],

        // Slug KPI => tên trong sheet phân ca (khớp field trong shift.json).
        // Thiếu người nào thì người đó hiện `missing_person` và điểm ca 0 —
        // cố ý, để không nhầm "chưa tra" thành "không có ca nào".
        'shift_persons' => [
            'steve' => 'Hoàng PH',
            'tony' => 'Hữu HH',
            'logan' => 'Logan An',
            'dat' => 'Đạt Ace',
        ],

        // Đơn giá điểm ca. shift.json có thể ghi đè evening/weekend; holiday
        // hiện không được ghi trong snapshot nên lấy mặc định ở đây.
        'points' => [
            'evening' => 150,
            'weekend' => 300,
            'holiday' => 600,
        ],

        // Số tháng gần nhất hiển thị trên thanh chọn. Picker là segmented
        // control, quá nhiều tháng sẽ vỡ layout nên cắt bớt thay vì hiện hết.
        'months_limit' => 6,

        'timezone' => 'Asia/Ho_Chi_Minh',

        // Nút Refresh trên trang. Tắt bằng false nếu không muốn web chạm CLI.
        'refresh_enabled' => true,

        // User mà refresh.sh chạy dưới quyền — phải khớp dòng trong
        // /etc/sudoers.d/kpi-site. Đây là user sở hữu data root và API key.
        'refresh_run_as' => 'miles',

        // Chỉ loopback. Apache lắng nghe *:80 nên không nới cái này trừ khi
        // hiểu rõ hệ quả.
        'refresh_allow_ips' => ['127.0.0.1', '::1'],
    ];

    $local = __DIR__ . '/config.local.php';
    $config = is_file($local) ? array_replace($defaults, (array) require $local) : $defaults;

    // Chỉ ảnh hưởng tiến trình web. `sudo` có Defaults env_reset nên biến môi
    // trường KHÔNG đi qua được tới refresh.sh — chỗ đó phải khai bằng file.
    $env = getenv('KPI_SITE_DATA_DIR');
    if (is_string($env) && trim($env) !== '') {
        $config['data_dir'] = trim($env);
    }
    $config['data_dir'] = rtrim($config['data_dir'], '/');

    return $config;
})();
