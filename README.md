# Shopee Aff Web

Website hoàn tiền Shopee, chuyển đổi affiliate links, săn deal/voucher, ví hoàn tiền và quản trị Filament.

Production: https://hoantienshopee.online

## Development

Yêu cầu: PHP 8.5 (Laravel Herd trên Windows), Composer 2, Node.js 24, MariaDB/MySQL.

1. Chạy `composer install` và `npm ci`.
2. Sao chép `.env.example` thành `.env` nếu chưa tồn tại; chạy `php artisan key:generate` chỉ cho cài đặt mới.
3. Tạo database local riêng, cấu hình `.env`, chạy `php artisan migrate` và `npm run build`.
4. Herd phục vụ project tại https://shopee-aff-web.test; `npm run dev` chạy Vite.

Nếu Windows CLI dùng sai PHP, đặt PATH cho terminal hiện tại:
```powershell
$env:PATH="$env:USERPROFILE\.config\herd\bin\php85;$env:PATH"
```

## Verification

```bash
composer validate --strict --no-check-publish
composer audit --locked
vendor/bin/pint --test
npm run lint
npm run typecheck
npm run build
php artisan test --compact
npx playwright install chromium
npm run test:browser
```

PHPUnit mặc định dùng SQLite in-memory. CI cũng kiểm thử MariaDB 11.8 LTS độc lập; production đang chạy MariaDB 13.1. Browser tests dùng database SQLite tạm; không dùng production.

## Production & recovery

GitHub Actions kiểm tra PR và main; chỉ deploy main sau khi toàn bộ CI thành công. LG Termux chạy Caddy, PHP-FPM, MariaDB, queue, scheduler và Cloudflare Tunnel. Tailscale chỉ dùng cho SSH/deployment.

- Shared data: `~/apps/shopee-aff-web/.env` và `storage/`.
- Releases: `~/apps/shopee-aff-web/releases/`; `current` là symlink tới release đang chạy.
- Database backup: `~/apps/shopee-aff-web/backups/`, gzip + SHA-256, giữ 30 ngày; chạy mỗi ngày qua GitHub Actions. Backup chứa dữ liệu nhạy cảm; cần bản sao mã hóa ngoài thiết bị.
- Deploy: backup trước migration, kiểm tra origin và HTTPS public, rollback code nếu kích hoạt lỗi. Giữ tối đa 5 releases.
- Manual rollback: workflow Rollback production, nhập release ID chính xác. Chỉ đổi code; migration và dữ liệu không tự rollback. Kiểm tra tương thích schema trước khi chạy. Phục hồi DB phải thực hiện riêng sau khi xác minh backup và lập kế hoạch tránh mất giao dịch mới.
- Manual backup trên LG: `bash ~/apps/shopee-aff-web/ops/backup-database.sh`.

Monitoring public chạy mỗi 6 giờ qua GitHub Actions; xem Actions khi có lỗi. GitHub schedule có thể trễ; không thay thế dịch vụ uptime realtime.

Không commit `.env`, database dump, token hoặc private key. Cấu hình Google OAuth và Telegram theo domain production. Giữ `APP_DEBUG=false` và HTTPS cookie.
