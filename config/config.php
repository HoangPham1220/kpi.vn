<?php

declare(strict_types=1);

/**
 * Cấu hình kpi.vn.
 *
 * Site này đọc data do bộ tool ticket-support-claude sinh ra, nhưng **không**
 * require code của bộ đó — chỉ đọc file trong data root. Muốn đổi đường dẫn hay
 * danh sách agent thì tạo `config/config.local.php` trả về array ghi đè, không
 * sửa file này.
 *
 * Thứ tự ưu tiên: biến môi trường > config.local.php > mặc định dưới đây.
 */

return (static function (): array {
    $defaults = [
        // Nơi bộ tool ticket-support ghi RP KPI và snapshot lịch trực.
        'data_dir' => '/var/www/html/ce249b/ticket-data',

        // Repo ticket-support-claude. Nút Refresh gọi <tool_root>/bin/kpi-month.php.
        // Máy khác đặt repo ở chỗ khác thì khai lại trong config.local.php.
        'tool_root' => '/var/www/html/ticket-support-claude',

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

    foreach (['KPI_SITE_DATA_DIR' => 'data_dir', 'KPI_SITE_TOOL_ROOT' => 'tool_root'] as $var => $key) {
        $env = getenv($var);
        if (is_string($env) && trim($env) !== '') {
            $config[$key] = trim($env);
        }
    }
    $config['data_dir'] = rtrim($config['data_dir'], '/');
    $config['tool_root'] = rtrim($config['tool_root'], '/');

    return $config;
})();
