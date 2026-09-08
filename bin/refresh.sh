#!/usr/bin/env bash
#
# Chạy lại KPI của MỘT THÁNG cho TẤT CẢ Rocket Agent, rồi in JSON ra stdout.
#
# Việc nặng do `ticket-support-claude/bin/kpi-month.php` làm: nó kéo Freshdesk
# đúng một lượt mỗi group rồi xuất RP cho mọi agent, thay vì chạy
# kpi-magento/kpi-shopify lặp cho từng người (24 request → 6, ~16s → ~4s).
#
# Script này được www-data gọi qua sudo dưới quyền `miles` (xem
# deploy/sudoers-kpi-site). www-data KHÔNG bao giờ đọc API key và KHÔNG ghi gì
# vào data root — mọi thứ đó xảy ra ở đây, dưới quyền miles.
#
# BẢO MẬT: dòng sudoers cho phép www-data chạy script này với tham số bất kỳ,
# nên tham số phải được kiểm ở đây, không tin gì từ phía web. Danh sách agent
# không đến từ web mà do kpi-month.php tự suy từ ticket kéo về.
# File này phải thuộc miles:miles và KHÔNG được www-data ghi (0755).
#
# Dùng: refresh.sh <month 1-12>
# Exit: 0 ok | 2 tham số sai | 4 đang có lượt chạy khác | 5 CLI lỗi

set -uo pipefail

SITE_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LOCK_FILE="/tmp/kpi-site-refresh.lock"
PHP_BIN="/usr/bin/php"

json_str() {
    printf '%s' "$1" | "$PHP_BIN" -r 'echo json_encode(trim(stream_get_contents(STDIN)), JSON_UNESCAPED_UNICODE);'
}

die() {
    printf '{"status":"error","code":%s,"message":%s}\n' "$1" "$(json_str "$2")"
    exit "$1"
}

[ "$#" -eq 1 ] || die 2 "Cần đúng 1 tham số: <month>"

MONTH="$1"

# Tháng: chỉ 1..12, không chấp nhận gì khác.
[[ "$MONTH" =~ ^(0?[1-9]|1[0-2])$ ]] || die 2 "Tháng không hợp lệ: $MONTH"
MONTH="$((10#$MONTH))"

# Vị trí repo tool lấy từ config để chạy được trên máy khác, không hardcode.
TOOL_ROOT="$("$PHP_BIN" -r '$c = require $argv[1] . "/config/config.php"; echo $c["tool_root"];' "$SITE_ROOT")"
[ -f "$TOOL_ROOT/bin/kpi-month.php" ] || die 5 "Không thấy $TOOL_ROOT/bin/kpi-month.php — kiểm tra 'tool_root' trong config"

# Một lượt chạy tại một thời điểm — tránh nhiều tab bấm cùng lúc rồi đấm
# Freshdesk song song và ghi đè lẫn nhau.
exec 9>"$LOCK_FILE" || die 5 "Không mở được lock file"
flock -n 9 || die 4 "Đang có lượt refresh khác chạy, thử lại sau"

STDERR_LOG="$(mktemp)"
trap 'rm -f "$STDERR_LOG"' EXIT

OUT="$("$PHP_BIN" "$TOOL_ROOT/bin/kpi-month.php" "$MONTH" 2>"$STDERR_LOG")"
CODE=$?

if [ "$CODE" -ne 0 ]; then
    die 5 "kpi-month.php lỗi: $(tail -c 400 "$STDERR_LOG")"
fi

# kpi-month.php đã in JSON có "status":"success" — chuyển thẳng lên, chỉ gắn
# thêm mốc giờ để nút hiển thị.
printf '%s\n' "$OUT"
