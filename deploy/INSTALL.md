# Cài kpi.vn trên máy mới

Site này **chỉ đọc** data do `ticket-support-claude` sinh ra. Nên phải dựng đủ
hai repo, và máy đó phải có Freshdesk API key riêng.

## 0. Cần sẵn

- PHP 8.1+ (`php-curl`, `php-mbstring`), Apache + mod_php (hoặc php-fpm)
- Git, `acl` (cho `setfacl` ở bước 6)
- Quyền `sudo` trên máy đó

## 1. Clone hai repo

Đường dẫn dưới đây là mặc định; đặt chỗ khác cũng được, chỉ cần khai lại ở bước 3.

```bash
git clone <URL>/ticket-support-claude.git /var/www/html/ticket-support-claude
git clone <URL>/kpi.vn.git                /var/www/html/personal-project/kpi.vn
```

## 2. Cấu hình ticket-support-claude

```bash
cd /var/www/html/ticket-support-claude
cp config/local.example.php config/local.php
$EDITOR config/local.php          # sửa data_dir, api_key_file, sites
```

Tạo file API key Freshdesk — **không** nằm trong repo. Đường dẫn đúng bằng
`api_key_file` vừa khai; tạo bằng editor rồi `chmod 600`, đừng để key lọt vào
shell history:

```bash
$EDITOR <api_key_file>
chmod 600 <api_key_file>
```

Tạo data root (thư mục chứa RP/CSV/KPI, khai ở `data_dir`):

```bash
mkdir -p <data_dir>/kpi <data_dir>/shift
```

Chép `TS Formula KPI - Extension Classification.csv` vào `<data_dir>/kpi/` —
thiếu file này thì KPI Magento không phân loại được extension.

## 3. Cấu hình kpi.vn

```bash
cd /var/www/html/personal-project/kpi.vn
cp config/config.local.php.example config/config.local.php
$EDITOR config/config.local.php
```

Bỏ comment và sửa những khoá lệch máy này:

| Khoá | Ý nghĩa |
|---|---|
| `data_dir` | Trùng `data_dir` của ticket-support-claude |
| `tool_root` | Nơi clone ticket-support-claude |
| `refresh_run_as` | User sở hữu data root + API key (máy gốc là `miles`) |
| `shift_persons` | Slug => tên trong sheet phân ca |

Thử ngay, chưa cần Apache:

```bash
php -S 127.0.0.1:8399 -t public
```

## 4. Sinh data lần đầu

Repo không chứa data. Chạy cho tháng cần xem:

```bash
php /var/www/html/ticket-support-claude/bin/kpi-month.php 9
```

## 5. Vhost Apache

```bash
sudo cp deploy/kpi.local.conf /etc/apache2/sites-available/
sudo $EDITOR /etc/apache2/sites-available/kpi.local.conf   # sửa DocumentRoot nếu clone chỗ khác
sudo a2ensite kpi.local.conf
sudo systemctl reload apache2
echo '127.0.0.1  kpi.local' | sudo tee -a /etc/hosts
```

Mở `http://kpi.local`.

> Không đặt `ServerName kpi.vn`: đó là domain có thật đang hoạt động
> (`112.78.10.82`), trỏ về `127.0.0.1` sẽ che mất site thật trên máy đó.

## 6. Quyền cho Apache đọc data root

Apache chạy dưới `www-data`, phải đi xuyên được tới data root. Dùng ACL thay vì
nới `chmod` cho cả thế giới:

```bash
sudo setfacl -m u:www-data:x <data_dir>
getfacl -p <data_dir> | grep www-data     # phải thấy user:www-data:--x
```

Các thư mục con và file bên dưới cần `o+r` (mặc định đã có).

## 7. Nút Refresh (tuỳ chọn)

Bỏ qua bước này thì trang vẫn chạy, chỉ là phải cập nhật bằng CLI.

`www-data` **không** được ghi data root và **không** đọc được API key. Cầu nối là
đúng một dòng sudoers cho phép nó chạy `bin/refresh.sh` dưới quyền user ở
`refresh_run_as`:

```bash
$EDITOR deploy/sudoers-kpi-site        # sửa user + đường dẫn cho khớp máy này
visudo -c -f deploy/sudoers-kpi-site   # kiểm cú pháp TRƯỚC khi cài
sudo install -m 0440 -o root -g root deploy/sudoers-kpi-site /etc/sudoers.d/kpi-site
sudo visudo -c
```

Kiểm tra:

```bash
sudo -l -U www-data
```

Phải ra **đúng một dòng** trỏ tới `bin/refresh.sh`. Nhiều hơn thế thì dừng lại
và xem lại file sudoers.

`bin/refresh.sh` phải thuộc user ở `refresh_run_as` và **không** được `www-data`
ghi (`0755`) — nếu không, dòng sudoers trở thành lỗ hổng chạy lệnh tuỳ ý.

## Cạm bẫy hay gặp

| Triệu chứng | Nguyên nhân |
|---|---|
| HTTP 500 "Không thấy data root" | `data_dir` sai, hoặc thiếu ACL ở bước 6 |
| HTTP 503 "chưa tháng nào có RP" | Chưa chạy bước 4 |
| Bấm Refresh báo "Chưa cài dòng sudoers" | Chưa làm bước 7, hoặc user trong sudoers khác `refresh_run_as` |
| Bấm Refresh báo không thấy `kpi-month.php` | `tool_root` sai |
| Dropdown trống / thiếu người | Tháng đó chưa chạy bước 4 |
| Điểm ca = 0, trạng thái `missing_person` | Chưa khai `shift_persons` cho người đó |
| Điểm ca = 0, trạng thái `missing_month` | `shift.json` chỉ giữ 3 tháng quanh mốc snapshot |
| Trang trắng, log Apache báo lỗi PHP | Thiếu `php-curl` hoặc `php-mbstring` |
