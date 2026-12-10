# Shopee Product Data Hub

Backend Laravel 13 độc lập cho website hoàn tiền và Telegram Bot. Hub lưu sản phẩm, API Key, thiết lập và lịch sử trên cơ sở dữ liệu do bạn quản lý. Các nguồn dữ liệu gồm Shopee Affiliate Open API Việt Nam, Chrome Extension, CSV và chỉnh sửa thủ công. Có thể vận hành chỉ với CSV, extension và kho dữ liệu local.

## Chạy local

Cần PHP 8.4 trở lên, Composer 2, cURL, PDO và driver cơ sở dữ liệu tương ứng. Trang quản trị dùng Blade và CSS tĩnh.

Từ thư mục này, chạy các lệnh PowerShell sau. Với Bash, dùng `cp .env.example .env` thay cho `Copy-Item`.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php -r "touch('database/database.sqlite');"
php artisan migrate
php artisan hub:admin
php artisan serve --host=127.0.0.1 --port=8083
```

Đăng nhập tại [trang quản trị local](http://127.0.0.1:8083/admin) bằng tài khoản vừa tạo. `hub:admin` hỏi mật khẩu trong terminal và lưu bản băm. API Key được tạo ở mục **API Keys**, với quyền `read` cho website hoặc bot, `ingest` cho extension và `admin` cho công cụ nhập CSV. Có thể cấp nhiều quyền cho cùng một key. Sao chép key ngay sau khi tạo.

### MySQL hoặc MariaDB và Redis

Tạo cơ sở dữ liệu `shopee_hub` và một tài khoản DB dành cho Hub. Đổi các giá trị này trong `.env` trước khi chạy `php artisan migrate`. Chọn `DB_CONNECTION=mariadb` cho MariaDB. Bật extension PHP `redis` khi chọn Redis Cache.

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=shopee_hub
DB_USERNAME=shopee_hub
DB_PASSWORD=your-database-password

CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

Chọn `CACHE_STORE=database` nếu máy local chưa có Redis. Đây là mặc định và hoạt động với các bảng cache tạo bởi migration. Dùng cùng một cache store cho các instance của Hub để khóa đồng bộ và rate limit áp dụng chung.

Khi self-host production, trỏ web root vào `public/`, đặt `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` theo URL HTTPS thực tế và `SESSION_SECURE_COOKIE=true`. Cài dependency bằng `composer install --no-dev --optimize-autoloader`, chạy `php artisan migrate --force` rồi `php artisan config:cache`. Giữ riêng `APP_KEY` của Hub để có thể giải mã Secret đã lưu sau khi di chuyển máy. Đặt giới hạn upload PHP và reverse proxy cao hơn 5 MB để chấp nhận CSV tối đa 5 MB.

## Tra cứu và đồng bộ

Các endpoint dưới `/api/v1` nhận `X-API-Key`. Mỗi key có giới hạn riêng, mặc định 60 request/phút. HTTP `401` là key thiếu, sai hoặc đã tắt, `403` là thiếu quyền, `404` là sản phẩm chưa có, `422` là đầu vào không hợp lệ và `429` kèm `Retry-After` khi vượt giới hạn.

| Phương thức và đường dẫn | Scope | Đầu vào |
| --- | --- | --- |
| `GET /api/v1/product` | `read` | `item_id`, tùy chọn `country` và `shop_id`. Hoặc truyền riêng `url`. |
| `POST /api/v1/products/ingest` | `ingest` | Một object, mảng object, hoặc `{"products":[...]}`. Tối đa 200 sản phẩm mỗi request. |
| `POST /api/v1/products/import-csv` | `admin` | Multipart `file`, tùy chọn `country`. |

Mặc định quốc gia là `vn`. Hub tra theo cache → DB còn hạn → `productOfferV2` nếu cấu hình → DB cũ hoặc tên từ slug. `productInfo.dataSource` có giá trị `cache`, `db`, `open_api` hoặc `slug`. Dữ liệu cũ và tên tách từ slug có `stale: true`. Các giá trị chưa có là `null`, gồm cả `shopId` từ báo cáo CSV chỉ có mã sản phẩm. `price` và `commission` là số nguyên VND, `commissionRate` là phần trăm, `updatedAt` là ISO 8601. Trong mục **Cài đặt**, nhập App ID và Secret chính chủ, lưu rồi test với một `item_id` VN. TTL mặc định là 12 giờ.

Với ingest, bản ghi mới cần `item_id`, `shop_id` và `product_name`. Bản ghi đã có có thể cập nhật từng trường. `null` và chuỗi rỗng giữ giá trị đã lưu, số 0 là giá trị hợp lệ. API trả `updated` là số sản phẩm đã xử lý.

CSV nhận tiêu đề `Item ID` hoặc `Product ID` và `Item Name` hoặc `Product Name`, cùng các tên tiếng Việt như `Mã sản phẩm` và `Tên sản phẩm`. Các cột Shop ID và Shop Name là tùy chọn. Hỗ trợ dấu phẩy, chấm phẩy, tab, UTF-8 và UTF-16 có BOM. Tối đa 5 MB và 10.000 dòng. Kết quả trả `updated` là số mã sản phẩm khác nhau đã lưu và `skipped` là số dòng không hợp lệ. Mục **Sản phẩm** dùng chung bộ nhập CSV.

### Ví dụ cURL

Các ví dụ dùng Bash. Trên Windows, chạy `curl.exe` và dùng biến môi trường theo cú pháp PowerShell tương ứng.

```bash
HUB=http://127.0.0.1:8083

curl -fsS -G "$HUB/api/v1/product" \
  -H "X-API-Key: $HUB_READ_KEY" --data-urlencode 'item_id=45364504028'

curl -fsS -G "$HUB/api/v1/product" \
  -H "X-API-Key: $HUB_READ_KEY" \
  --data-urlencode 'url=https://shopee.vn/product/1806348695/45364504028'

curl -fsS "$HUB/api/v1/products/ingest" \
  -H "X-API-Key: $HUB_INGEST_KEY" -H 'Content-Type: application/json' \
  --data '{"item_id":45364504028,"shop_id":1806348695,"product_name":"Bình giữ nhiệt","price_vnd":122200}'

curl -fsS "$HUB/api/v1/products/import-csv" \
  -H "X-API-Key: $HUB_ADMIN_KEY" -F 'file=@shopee-conversions.csv' -F 'country=vn'
```

## Kết nối website hoàn tiền và Telegram Bot

Ở website hiện có, mở **Cài đặt hệ thống** → phần **Shopee Data API**. Nhập URL đầy đủ `https://hub.example.com/api/v1/product` và key quyền `read`. Hoặc điền các giá trị fallback trong `.env` **của website**:

```dotenv
SHOPEE_DATA_API_URL=https://hub.example.com/api/v1/product
SHOPEE_DATA_API_KEY=your-hub-read-key
```

Nếu website đang lưu URL/key trong DB, cập nhật ở Admin vì các giá trị đó ưu tiên hơn `.env`. Luồng website hiện tại gọi Open API trực tiếp trước Data API khi website đã cấu hình Open API. Để Hub tự quản lý nguồn này, chuyển thông tin Open API sang Hub rồi gỡ thông tin Open API tại website. Website gửi `item_id` và `X-API-Key` phía máy chủ. Telegram Bot cùng website dùng chung luồng tra cứu này. Bot độc lập có thể gọi endpoint từ máy chủ với `url` hoặc `item_id` và một key `read` riêng. Dùng hostname mà máy chạy website và bot có thể truy cập.

## Chrome Extension

1. Mở `chrome://extensions`, bật **Chế độ nhà phát triển** và chọn **Tải tiện ích đã giải nén**. Chọn thư mục `extension/` của Hub.
2. Từ popup, mở **Cài đặt kết nối**. Lưu URL gốc và key `ingest` rồi cấp quyền cho hostname Hub. URL production dùng HTTPS. Local chấp nhận HTTP ở `localhost` hoặc `127.0.0.1`.
3. Mở trang chi tiết sản phẩm trên Shopee Việt Nam và bấm **Đồng bộ sản phẩm**. Tải lại tab nếu đã mở trước lúc cài extension. Bật **Tự đồng bộ khi mở sản phẩm** nếu muốn gửi mỗi sản phẩm sau khi trang hiển thị. Extension lấy dữ liệu hiện có trong DOM của tab và để trống trường nào trang chưa cung cấp.

## Kiểm thử

```sh
php artisan test --compact
vendor/bin/pint --format agent
```

Feature tests dùng SQLite trong bộ nhớ và mock Shopee HTTP. Dashboard tính tỷ lệ cache hit trên lượt tra cứu hợp lệ trong 7 ngày gần nhất, gồm ngày hiện tại. Số request tính các lượt được key cho phép vào endpoint, kể cả khi đầu vào bị từ chối.
