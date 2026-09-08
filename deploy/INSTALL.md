# Cài kpi.vn trên máy mới

Site tự chạy độc lập — chỉ cần clone **một** repo này.

## 0. Cần sẵn

- PHP 8.1+ (`php-curl`, `php-mbstring`), Apache + mod_php (hoặc php-fpm)
- Git, `acl` (cho `setfacl` ở bước 4)
- Quyền `sudo` (chỉ cần cho vhost và nút Refresh)

## 1. Clone

```bash
git clone https://github.com/HoangPham1220/kpi.vn.git /var/www/html/personal-project/kpi.vn
cd /var/www/html/personal-project/kpi.vn
```

## 2. Cấu hình

```bash
cp config/config.local.php.example config/config.local.php
$EDITOR config/config.local.php
```

| Khoá | Bắt buộc | Ý nghĩa |
|---|---|---|
| `data_dir` | ✓ | Thư mục chứa RP/CSV/shift.json. Tự tạo nếu chưa có. |
| `api_key_file` | Chỉ khi muốn tự sinh data | File chứa Freshdesk API key, `chmod 600` |
| `shift_persons` | Nếu muốn có điểm ca | Slug => tên trong sheet phân ca |
| `refresh_run_as` | Chỉ khi dùng nút Refresh | User sở hữu data root + API key |

Tạo data root và chép file phân loại extension vào:

```bash
mkdir -p <data_dir>/kpi <data_dir>/shift
cp "TS Formula KPI - Extension Classification.csv" <data_dir>/kpi/
```

Thiếu file classification thì KPI Magento không phân loại được extension.

## 3. Sinh data lần đầu

Repo không chứa data.

```bash
php bin/kpi-refresh.php 9        # tháng 9, tất cả Rocket Agent
```

Thử ngay, chưa cần Apache:

```bash
php -S 127.0.0.1:8399 -t public
```

## 4. Vhost Apache

```bash
sudo cp deploy/kpi.local.conf /etc/apache2/sites-available/
sudo $EDITOR /etc/apache2/sites-available/kpi.local.conf   # sửa DocumentRoot nếu clone chỗ khác
sudo a2ensite kpi.local.conf
sudo systemctl reload apache2
echo '127.0.0.1  kpi.local' | sudo tee -a /etc/hosts
```

Apache chạy dưới `www-data`, phải đi xuyên được tới data root:

```bash
sudo setfacl -m u:www-data:x <data_dir>
getfacl -p <data_dir> | grep www-data     # phải thấy user:www-data:--x
```

Mở `http://kpi.local`.

> Không đặt `ServerName kpi.vn`: đó là domain có thật đang hoạt động
> (`112.78.10.82`), trỏ về `127.0.0.1` sẽ che mất site thật trên máy đó.

## 5. Nút Refresh (tuỳ chọn)

Bỏ qua thì trang vẫn chạy, chỉ là phải cập nhật bằng `bin/kpi-refresh.php`.

`www-data` **không** được ghi data root và **không** đọc được API key. Cầu nối là
đúng một dòng sudoers cho phép nó chạy `bin/refresh.sh` dưới quyền user ở
`refresh_run_as`:

```bash
$EDITOR deploy/sudoers-kpi-site        # sửa user + đường dẫn cho khớp máy này
visudo -c -f deploy/sudoers-kpi-site   # kiểm cú pháp TRƯỚC khi cài
sudo install -m 0440 -o root -g root deploy/sudoers-kpi-site /etc/sudoers.d/kpi-site
sudo visudo -c
sudo -l -U www-data                    # phải ra ĐÚNG một dòng trỏ tới refresh.sh
```

`bin/refresh.sh` phải thuộc user ở `refresh_run_as` và **không** được `www-data`
ghi (`0755`) — nếu không, dòng sudoers trở thành lỗ hổng chạy lệnh tuỳ ý.

## 6. Điểm ca trực (tuỳ chọn)

Khai `shift_sheet.sheet_id` trong `config.local.php` rồi:

```bash
php bin/shift-update.php status    # xem đang có tháng nào
php bin/shift-update.php update    # kéo lại từ Google Sheet
```

Lệnh này **cố ý không nối vào nút Refresh** — lịch trực chỉ làm mới khi bạn chủ
động gõ. Không có `shift.json` thì mọi thứ vẫn chạy, chỉ là điểm ca = 0 kèm
trạng thái nói rõ lý do.

Snapshot giữ ba tháng: trước, hiện tại, sau.

## Cạm bẫy hay gặp

| Triệu chứng | Nguyên nhân |
|---|---|
| HTTP 500 "Không thấy data root" | `data_dir` sai, hoặc thiếu `setfacl` ở bước 4 |
| HTTP 503 "chưa tháng nào có RP" | Chưa chạy bước 3 |
| CLI báo "Chưa khai api_key_file" | Thiếu `api_key_file` trong config.local.php |
| Bấm Refresh báo "Chưa cài dòng sudoers" | Chưa làm bước 5, hoặc user sudoers khác `refresh_run_as` |
| Dropdown trống / thiếu người | Tháng đó chưa chạy bước 3 |
| Điểm ca 0, `missing_person` | Chưa khai `shift_persons` cho người đó |
| Điểm ca 0, `missing_month` | `shift.json` không có tháng đó |
| Đặt biến môi trường mà nút Refresh không đổi | `sudo` có `env_reset`, biến không đi qua — phải khai bằng file config |
| Trang trắng, log Apache báo lỗi PHP | Thiếu `php-curl` hoặc `php-mbstring` |
