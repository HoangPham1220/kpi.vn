# kpi.vn

Trang KPI Rocket Agent (Magento + Shopify + điểm ca trực), tách ra từ trang
Artifact cũ thành site PHP chạy độc lập trên Apache.

Khác biệt so với bản Artifact: trang **dựng lại số liệu ngay lúc request**, nên
mở ra là thấy kết quả của lần chạy CLI KPI gần nhất — không cần build lại, không
cần republish.

## Kiến trúc

```
kpi.vn/
├── public/
│   ├── index.php         ← DocumentRoot. Dựng payload rồi render.
│   └── refresh.php       ← Endpoint nút Refresh (POST, chỉ localhost)
├── bin/refresh.sh        ← Gọi kpi-month.php dưới quyền miles qua sudo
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

Site **chỉ đọc**, không gọi Freshdesk, không gọi Google Sheet, không ghi gì vào
data root. Nguồn là các file do `ticket-support-claude` sinh ra:

| File | Dùng để |
|---|---|
| `<data_dir>/kpi/YYYY_MM/{magento,shopify}_YYYY_MM_<agent>_rp.md` | Số tổng đã chốt + bảng chi tiết |
| `<data_dir>/kpi/YYYY_MM/{magento,shopify}_YYYY_MM_<agent>.csv` | Tag từng ticket (bonus, `after-hours`) |
| `<data_dir>/shift/shift.json` | Điểm ca trực |

Điểm ticket **không** được tính lại ở đây — site đọc lại con số RP đã chốt, để
không đẻ ra bộ công thức thứ hai lệch với CLI.

## Cập nhật số liệu

Trang tự tươi theo data root, nên chỉ cần chạy CLI như bình thường:

```bash
# Một tháng, một agent
php /var/www/html/ticket-support-claude/bin/kpi-magento.php 9 steve
php /var/www/html/ticket-support-claude/bin/kpi-shopify.php 9 steve

# Hoặc cả hai nền tảng + điểm ca
php /var/www/html/ticket-support-claude/bin/kpi-total.php 9 steve
```

Hoặc bấm **nút Refresh** trên trang — chạy lại **cả tháng đang chọn cho tất cả
Rocket Agent**, rồi tự tải lại (~5 giây, không phụ thuộc số agent).

Xong thì F5 là thấy số mới. Lịch trực vẫn theo luật cũ — **không tự làm mới**,
chỉ chạy khi bạn chủ động gõ:

```bash
php /var/www/html/ticket-support-claude/bin/shift.php update
```

Tháng nào không có trong `shift.json` thì trang hiện điểm ca `0` và ghi rõ trạng
thái `missing_month`, chứ không đoán số ca.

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
php /var/www/html/ticket-support-claude/bin/kpi-total.php 9 nghia
```

Slug hợp lệ khai trong `supportRocketAgents()` ở
`ticket-support-claude/config/paths.php` — đủ 24 giá trị của custom field
`rocket_agent`, lấy từ `GET /api/v2/ticket_fields`. Quy ước slug: phần tên trước
dấu ngoặc, bỏ dấu, viết thường (`Nghĩa (Karlis)` → `nghia`).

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

## Quan hệ với bản Artifact cũ

Hai bên **độc lập hoàn toàn** kể từ lần tách này:

- Template đã copy riêng sang `templates/site.html`. Sửa giao diện ở đây không
  ảnh hưởng `ticket-support-claude/templates/kpi-site.html` và ngược lại.
- `bin/kpi-site.php` vẫn chạy được như cũ để build file tĩnh và publish Artifact.

Khác biệt template so với bản gốc:

1. Thêm skeleton `<!doctype html>` / `<html>` / `<head>` / `<body>` và
   `body{margin:0}` — bản gốc là fragment, dựa vào Artifact tự bọc.
2. Thêm favicon 🚀 inline.
3. Nhãn picker dùng `pickerLabel`, tự kèm năm khi cửa sổ tháng vắt qua hai năm
   (`Tháng 12/26` vs `Tháng 1/27`).

## Nút Refresh

Trang **không tự gọi Freshdesk**. Có hai tầng, chỉ tầng dưới tự động:

```
Freshdesk ──[ CLI hoặc nút Refresh ]──> data root ──[ tự động mỗi request ]──> trang
```

### Vì sao không để web chạy thẳng CLI

Apache chạy dưới `www-data`, mà:

- `www-data` **không ghi được** data root (`kpi/` là `drwxrwxr-x miles:miles`).
- Freshdesk API key là `0600 miles:miles`. Nới quyền cho `www-data` đọc đồng
  nghĩa với việc **mọi site khác trên Apache này** (`ce247`, `ce248*`, `ce249*`,
  `destinationlighting`…) cũng đọc được key. Không đánh đổi.

Nên web chỉ *đặt yêu cầu*; phần chạy thật do `bin/refresh.sh` đảm nhiệm dưới
quyền `miles` qua đúng một dòng sudoers. Key giữ nguyên `0600`, `www-data` không
cần thêm quyền nào trên data root.

### Cài

```bash
sudo install -m 0440 -o root -g root \
  /var/www/html/personal-project/kpi.vn/deploy/sudoers-kpi-site \
  /etc/sudoers.d/kpi-site
sudo visudo -c
```

Chưa cài thì nút vẫn hiện nhưng bấm sẽ báo *"Chưa cài dòng sudoers"*.

### Các lớp chặn của `refresh.php`

| Lớp | Chặn gì |
|---|---|
| Chỉ `POST` | Prefetch, link, ảnh nhúng |
| Chỉ loopback (`refresh_allow_ips`) | Máy khác trong LAN — Apache lắng nghe `*:80` |
| `Origin` phải cùng host | Fetch từ site khác |
| Header `X-KPI-Refresh: 1` | Form POST chéo site (form không gửi được header tuỳ ý) |
| Chỉ nhận tháng 1–12 | Tham số rác |
| Agent do `refresh.sh` tự đọc từ đĩa | Web không chỉ định được chạy cho ai |
| `flock` trong `refresh.sh` | Nhiều tab bấm cùng lúc đấm Freshdesk song song |

### Phạm vi một lần bấm

Một lần bấm = **tháng đang chọn × tất cả Rocket Agent × 2 nền tảng**. Web chỉ
gửi lên `month`; danh sách agent do `kpi-month.php` tự suy từ ticket kéo về, nên
phía web không chỉ định được chạy cho ai.

Việc nặng nằm ở `ticket-support-claude/bin/kpi-month.php`: kéo Freshdesk **một
lượt mỗi group** rồi lọc Rocket Agent ở local. `kpi-magento.php`/`kpi-shopify.php`
vốn cũng kéo cả group rồi mới lọc, nên chạy lặp cho N agent là kéo lại đúng cùng
tập ticket N lần — tháng 9 tốn 24 request và ~16 giây cho 4 agent. Bản mới dùng
6 request, ~5 giây, cho 8 agent, và không chậm thêm khi có nhiều người hơn.

Agent nào có ticket trong tháng đều được xuất RP, kể cả người chưa từng có mặt
trên trang — nên dropdown tự lớn lên sau mỗi lần bấm.

`refresh.sh` **kiểm lại toàn bộ tham số** chứ không tin gì từ web, vì dòng
sudoers cho phép `www-data` gọi script với tham số bất kỳ. Script thuộc
`miles:miles 0755` nên `www-data` không sửa được nội dung.

Tắt hẳn nút: đặt `'refresh_enabled' => false` trong `config/config.local.php`.
