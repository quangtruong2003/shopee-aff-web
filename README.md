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
- Backup (`~/apps/shopee-aff-web/backups/`, gzip + SHA-256, giữ 30 ngày, chạy hằng ngày qua GitHub Actions):
  - `*.sql.gz.gpg`: dump MariaDB (`--databases`).
  - `*.app-keys.gpg`: `APP_KEY`, `previous_keys` và cipher.
  - `*.secrets.tar.gz.gpg`: `.env` và các file bí mật đang tồn tại (`storage/app/private/google-service-account.json`, `ga4-api-secret`, `cloudflare-admin-access.json`, `lg-browser-worker/token`).
  - Tất cả được mã hóa GPG bằng public key `~/apps/shopee-aff-web/backup-recipient.asc`.
  - **Custody khóa backup:** private key GPG tương ứng (`BACKUP_GPG_PRIVATE_KEY`) chỉ được giữ trong kho offline/password manager và GitHub Actions secret; tuyệt đối không lưu, không backup, không copy lên LG hay bất kỳ artifact nào. Nếu mất private key, toàn bộ backup sẽ không thể giải mã; nếu lộ private key, hãy xoay cặp khóa mới, thay `backup-recipient.asc`, cập nhật GitHub secret, chạy backup mới và chạy lại Restore drill (marker `backup-restore-recipient.sha256` gắn với recipient hiện tại).
  - Offsite: workflow Backup tải bản mã hóa lên GitHub artifact `encrypted-backup-*` (giữ 90 ngày). Có thể cấu hình thêm remote `rclone` bằng file `~/apps/shopee-aff-web/backup-offsite.remote` (ví dụ `r2:tên-bucket/backups`).
- Restore DB/secrets (dừng `php-fpm`, queue, scheduler trước; thao tác thay thế dữ liệu):
  1. Lấy đủ 4 file của một backup (`*.sql.gz.gpg`, `*.app-keys.gpg`, `*.secrets.tar.gz.gpg`, `*.gpg.sha256`) về máy có private key; import private key vào một GPG homedir tạm và đặt `BACKUP_GPG_HOMEDIR`.
  2. Kiểm tra trước: `bash .github/scripts/restore-backup.sh --verify-only <đường-dẫn-prefix>` (xác minh checksum, giải mã dump DB, giải mã và kiểm tra JSON `app-keys` có `key`/`cipher`/`previous_keys`, và kiểm tra archive secrets).
  3. Phục hồi: `bash .github/scripts/restore-backup.sh --confirm <đường-dẫn-prefix>` (thêm `--secrets` để phục hồi `.env` và file private; bản hiện tại được lưu vào `backups/pre-restore-*`).
  4. Chạy `php artisan optimize:clear`, kiểm tra ứng dụng rồi khởi động lại dịch vụ. Nếu `APP_KEY` bị mất, khôi phục từ `*.app-keys.gpg` trước khi giải mã dữ liệu.
- Restore drill: workflow `Restore drill` chạy hằng tuần (và thủ công), giải mã backup mới nhất, nạp vào MariaDB dùng một lần để kiểm tra bảng lõi, xác nhận archive secrets, rồi ghi marker `backup-restore-recipient.sha256`. Nếu GitHub secret `BACKUP_GPG_PRIVATE_KEY` chưa cấu hình, workflow tự bỏ qua an toàn thay vì làm fail pipeline. Deploy trước migration mã hóa ngân hàng yêu cầu marker này.
- Deploy: backup trước migration, kiểm tra origin và HTTPS public, rollback code nếu kích hoạt lỗi. Giữ tối đa 5 releases.
- Cấu hình nghiệp vụ & tích hợp (GA4, SEO, khóa API, SMTP, Telegram, affiliate, bảo mật…) được quản lý trong **Cài đặt quản trị** (AppSetting). Biến `.env`/GitHub variables chỉ dùng làm fallback; deploy không bắt buộc GA4.
- Admin passkey gate: deploy chạy `ops/verify-admin-passkeys.php` trên LG sau khi kích hoạt release; deploy thất bại nếu tài khoản `is_admin` chưa bật passkey và chưa được đánh dấu `admin_passkey_disabled_at`. Deploy không tạo/xóa tài khoản admin hiện hữu.
- Lệnh `php artisan admin:create <email> --name="..."` chỉ là công cụ khôi phục khẩn cấp (sinh mật khẩu ngẫu nhiên, không ghi đè email đã tồn tại); không phải bước bắt buộc khi deploy.
- Session epoch: claim tài khoản Google tăng `users.session_epoch` để vô hiệu hóa phiên của kẻ chiếm chỗ trên mọi thiết bị; hoạt động với mọi session driver, không cần hard-code `SESSION_DRIVER` trong `.env`.
- Manual rollback: workflow Rollback production, nhập release ID chính xác. Chỉ đổi code; migration và dữ liệu không tự rollback. Kiểm tra tương thích schema trước khi chạy. Phục hồi DB phải thực hiện riêng sau khi xác minh backup và lập kế hoạch tránh mất giao dịch mới.
- Manual backup trên LG: `bash ~/apps/shopee-aff-web/ops/backup-database.sh`.

Monitoring public chạy mỗi 6 giờ qua GitHub Actions; xem Actions khi có lỗi. GitHub schedule có thể trễ; không thay thế dịch vụ uptime realtime. Lỗi queue và lệnh scheduled (kể cả chạy nền) gửi thông báo vào Admin.

Không commit `.env`, database dump, token hoặc private key. Cấu hình Google OAuth và Telegram theo domain production. Giữ `APP_DEBUG=false` và HTTPS cookie.
