# kpi.vn

Trang KPI Rocket Agent (Magento + Shopify + điểm ca trực) — site PHP chạy độc
lập trên Apache, **không phụ thuộc repo nào khác**.

Khác biệt so với bản Artifact: trang **dựng lại số liệu ngay lúc request**, nên
mở ra là thấy kết quả của lần chạy CLI KPI gần nhất — không cần build lại, không
cần republish.

## Kiến trúc

```
kpi.vn/
├── public/
│   ├── index.php         ← DocumentRoot. Dựng payload rồi render.
│   └── refresh.php       ← Endpoint nút Refresh (POST, chỉ localhost)
├── bin/
│   ├── kpi-refresh.php   ← CLI: kéo Freshdesk, tính điểm, ghi RP
│   └── refresh.sh        ← Nút Refresh gọi CLI trên qua sudo
├── lib/
│   ├── freshdesk-magento.php ← Công thức điểm Magento + CSV + RP
│   ├── freshdesk-shopify.php ← Công thức điểm Shopify + CSV + RP
│   └── support.php       ← data_dir, api_key_file, map 24 Rocket Agent
├── app/
│   ├── KpiData.php       ← Đọc RP + CSV trong data root → payload
│   ├── Shift.php         ← Đọc shift.json → điểm ca
│   └── Render.php        ← Nhồi payload vào template, trang lỗi
├── config/
│   ├── config.php        ← Mặc định + merge config.local.php + env
│   └── config.local.php.example
├── templates/site.html   ← Bản template riêng của site (có __PAYLOAD__)
├── deploy/kpi.local.conf ← vhost mẫu
└── deploy/sudoers-kpi-site ← 1 dòng sudoers cho nút Refresh
```

### Nguồn dữ liệu

`bin/kpi-refresh.php` gọi Freshdesk và **ghi** các file dưới đây; phần `public/`
chỉ **đọc** lại chúng. Trang web không bao giờ tự gọi Freshdesk.

| File | Dùng để |
|---|---|
| `<data_dir>/kpi/YYYY_MM/{magento,shopify}_YYYY_MM_<agent>_rp.md` | Số tổng đã chốt + bảng chi tiết |
| `<data_dir>/kpi/YYYY_MM/{magento,shopify}_YYYY_MM_<agent>.csv` | Tag từng ticket (bonus, `after-hours`) |
| `<data_dir>/shift/shift.json` | Điểm ca trực |

Phần `public/` không tính điểm — nó đọc lại con số RP đã chốt. Công thức nằm
đúng một chỗ: `lib/freshdesk-{magento,shopify}.php`.

## Cập nhật số liệu

Trang tự tươi theo data root, nên chỉ cần chạy CLI như bình thường:

```bash
# Cả tháng, tất cả Rocket Agent
php bin/kpi-refresh.php 9

# Giới hạn vài người
php bin/kpi-refresh.php 9 --only=steve,tony
```

Hoặc bấm **nút Refresh** trên trang — chạy lại **cả tháng đang chọn cho tất cả
Rocket Agent**, rồi tự tải lại (~5 giây, không phụ thuộc số agent).

Xong thì F5 là thấy số mới.

### Điểm ca trực

```bash
php bin/shift-update.php status
php bin/shift-update.php update [--anchor=YYYY-MM]
```

**Không** nối vào nút Refresh: lịch trực chỉ làm mới khi bạn chủ động gõ lệnh.
Không có `shift.json` thì điểm ca là `0` và trang ghi rõ trạng thái
(`missing_month` / `missing_person`), không đoán số ca.

#### Một khác biệt cố ý so với bản gốc

Sheet phân ca chỉ giữ từ tháng hiện tại trở đi, trong khi cửa sổ snapshot trượt
theo `now`. Bản gốc ghi đè thẳng nên **mỗi lần update là xoá mất tháng cũ nhất**
— đó là lý do snapshot fetch 25/08 có `2026-07` rỗng.

Bản này giữ lại tháng nào sheet không còn trả về mà snapshot cũ đang có, và báo
ra ở `kept_from_previous`. Update thành thao tác cộng dồn, không phá dữ liệu đã
chốt.

## Cài đặt

`sudo` cần password nên hai bước dưới phải chạy tay:

```bash
sudo cp /var/www/html/personal-project/kpi.vn/deploy/kpi.local.conf /etc/apache2/sites-available/
sudo a2ensite kpi.local.conf
sudo systemctl reload apache2
echo '127.0.0.1  kpi.local' | sudo tee -a /etc/hosts
```

Mở `http://kpi.local`.

### Vì sao tên miền là `kpi.local` chứ không phải `kpi.vn`

`kpi.vn` là domain **có thật đang hoạt động** (`112.78.10.82`). Trỏ nó về
`127.0.0.1` trong `/etc/hosts` sẽ che mất site thật trên máy này. Thư mục project
vẫn giữ tên `kpi.vn`, chỉ `ServerName` dùng `.local`.

Quyền truy cập đã sẵn sàng, không cần sửa gì thêm: `ticket-data` có ACL
`user:www-data:--x` cho phép Apache đi xuyên qua, các thư mục và file bên dưới
đều `o+r`.

## Cấu hình

Sửa trong `config/config.local.php` (copy từ file `.example`), hoặc đặt biến môi
trường `KPI_SITE_DATA_DIR`. Thứ tự ưu tiên: env > `config.local.php` > mặc định.

| Khoá | Mặc định | Ý nghĩa |
|---|---|---|
| `data_dir` | `/var/www/html/ce249b/ticket-data` | Data root |
| `agents` | `steve`, `tony` | Ghim thứ tự đầu dropdown (không phải danh sách agent) |
| `agent_labels` | rỗng | Ghi đè nhãn dropdown |
| `shift_persons` | 4 người | Slug => tên trong `shift.json` |
| `points` | 150 / 300 / 600 | Đơn giá ca tối / cuối tuần / lễ |
| `months_limit` | `6` | Số tháng gần nhất hiện trên picker |

### Danh sách Rocket Agent

Dropdown **tự phát hiện** từ data root: ai có file `*_YYYY_MM_<slug>_rp.md` trong
cửa sổ tháng đang hiển thị thì có mặt. Nhãn lấy nguyên giá trị `Rocket Agent`
trong RP nên khớp đúng chữ trên Freshdesk (`Steve (Hoàng)`, `Logan (An)`…).

Muốn thêm người mới vào dropdown thì sinh data cho họ trước:

```bash
php bin/kpi-refresh.php 9 --only=nghia
```

Slug hợp lệ khai trong `supportRocketAgents()` ở `lib/support.php` — đủ 24 giá
trị của custom field `rocket_agent`, lấy từ `GET /api/v2/ticket_fields`. Quy ước
slug: phần tên trước dấu ngoặc, bỏ dấu, viết thường (`Nghĩa (Karlis)` → `nghia`).
Ghi đè bằng khoá `rocket_agents` trong `config/config.local.php`.

Thêm người vào dropdown thì nên khai luôn `shift_persons`, không thì họ hiện
`missing_person` và điểm ca 0.

## Debug

- `http://kpi.local/?json=1` — payload thô, đúng dữ liệu trang đang hiển thị.
- Data root sai → HTTP 500 kèm đường dẫn đang dùng.
- Data root đúng nhưng chưa có RP nào → HTTP 503 kèm lệnh cần chạy.
- Log lỗi: `/var/log/apache2/kpi.local-error.log`.

Chạy thử không cần Apache:

```bash
php -S 127.0.0.1:8399 -t /var/www/html/personal-project/kpi.vn/public
```

## Nguồn gốc code tính điểm

`lib/freshdesk-magento.php` và `lib/freshdesk-shopify.php` copy nguyên văn từ
`ticket-support-claude/bin/kpi-{magento,shopify}.php`, chỉ bỏ phần CLI và đổi
dòng `require`. Đã kiểm chứng: chạy hai bên trên cùng tháng cho ra **32 file RP
và CSV giống nhau từng byte**.

Sửa công thức điểm ở đây sẽ không đồng bộ ngược lại repo kia, và ngược lại.
