# Hướng dẫn Deploy — Nhà Sách DUBATU (Render Docker + TiDB Cloud + SePay)

> Dự án chạy **trực tiếp trên môi trường Deploy** (không dùng XAMPP cục bộ). Nếu muốn hiểu nhanh từng file để học, xem thêm `CODE_GUIDE.md`.

## 1. Kiến trúc hệ thống
- **Cửa hàng khách hàng (Storefront):** `index.php`, `category.php`, `book-detail.php`, `cart.php`, `cart_add.php`, `checkout.php`, `orders.php`, `login.php`, `register.php`, `logout.php`, `profile.php`, `header.php`, `footer.php`.
- **Cổng quản trị (Admin Portal độc lập):** `admin_login.php`, `admin_logout.php`, `admin.php` + thư mục `admin/`.
- **Thanh toán QR nội bộ, SePay Webhook & API:** `lib/LocalQr.php`, `qr_image.php`, `webhook_payment.php`, `order_status.php`, `lib/BankSync.php`, `bank_sync.php`, `api.php`.
- **Lõi cấu hình & nghiệp vụ:** `config/db.php`, `lib/Helpers.php`, `lib/CartService.php`, `lib/OrderService.php`.

## 2. Triển khai trên Render + TiDB Cloud + SePay
1. **TiDB Cloud:** Tạo Cluster Serverless, tạo database `bookstoredb` và import `database/bookstoredb_deploy.sql`.
2. **Render (Docker Web Service):** Kết nối repo GitHub nhánh `main` (bật Auto-Deploy), cấu hình các biến môi trường `DB_HOST`, `DB_PORT=4000`, `DB_NAME=bookstoredb`, `DB_USER`, `DB_PASS`, `DB_SSL=1` (tùy chọn `WEBHOOK_SECRET` khi chạy bán hàng thật).
3. **SePay Webhook:** Liên kết tài khoản MB Bank `009343021111` (`NGUYEN DUC LONG`) → tạo Webhook `Tiền vào` trỏ tới:
   - **URL:** `https://<ten-service>.onrender.com/webhook_payment.php`
   - **Auth:** `API Key` khớp với biến `WEBHOOK_SECRET` trên Render (mặc định `DUBATU-WEBHOOK-2026`).
4. **GitHub Actions CI/CD (`.github/workflows/ci-cd.yml`):** Tự động lint PHP 8.2 và chạy smoke test bằng `docker-compose.yml` mỗi khi push lên `main`.

## 3. Tài khoản mặc định
- **Admin Portal (`/admin_login.php`):** `admin` / `123456`
- **Khách hàng (`/login.php`):** `user1` / `123456`
