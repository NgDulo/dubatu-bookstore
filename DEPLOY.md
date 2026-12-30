# Hướng dẫn Deploy Nhà Sách DUBATU (Docker / Render / TiDB Cloud)

> Dự án đã được chuẩn hóa chỉ chạy môi trường Deploy (đã gỡ bỏ cấu hình XAMPP cục bộ, `seed_data.php`, `config/env.example.php` và service dev `phpMyAdmin`).

## 1. Kiến trúc mã nguồn (đã tách biệt rõ ràng)
- **Phân hệ Khách hàng (Storefront):** `index.php`, `category.php`, `book-detail.php`, `cart.php`, `cart_add.php`, `checkout.php`, `orders.php`, `login.php`, `register.php`, `logout.php`, `profile.php`, `header.php`, `footer.php`.
- **Phân hệ Quản trị (Admin Portal độc lập):** `admin_login.php`, `admin_logout.php`, `admin.php` + các module nội bộ `admin/` (`layout_header.php`, `layout_footer.php`, `actions.php`, `data.php`, `views/*.php`).
- **Tích hợp Thanh toán QR nội bộ & API:** `lib/LocalQr.php`, `qr_image.php` (tự sinh SVG EMVCo/NAPAS, không gọi bên thứ 3), `lib/BankSync.php`, `bank_sync.php`, `webhook_payment.php`, `order_status.php`, `api.php`.
- **Thư viện lõi:** `config/db.php` (chỉ đọc biến môi trường Deploy), `lib/Helpers.php`, `lib/CartService.php`, `lib/OrderService.php`.

## 2. Chạy stack Deploy (Web + MariaDB) bằng Docker Compose
```bash
docker compose up -d --build --remove-orphans
```
- **Cửa hàng khách hàng:** `http://localhost:8080`
- **Cổng quản trị (Admin Portal):** `http://localhost:8080/admin_login.php`
- Dữ liệu mẫu (`database/bookstoredb_deploy.sql` — 140 sách, 10 danh mục, 4 voucher, 2 tài khoản) được **tự động nạp** khi khởi tạo volume MariaDB lần đầu.
- Tắt hệ thống: `docker compose down` (thêm `-v` nếu muốn xóa sạch dữ liệu để nạp lại).

## 3. Deploy công khai lên Render (Docker) + TiDB Cloud (MySQL/TLS)
1. Tạo Cluster **Serverless (Free)** vùng **Singapore** trên https://tidbcloud.com, tạo database `bookstoredb` và import file `database/bookstoredb_deploy.sql`.
2. Đẩy mã nguồn lên GitHub nhánh `main` (GitHub Actions CI/CD tự động lint PHP 8.2, kiểm thử tách biệt Admin/Khách, bảo mật `.htaccess`, QR nội bộ và luồng thanh toán thiếu/bù/thừa).
3. Trên https://render.com chọn **New → Blueprint** (tự nhận `render.yaml`) → điền các biến môi trường `DB_HOST`, `DB_USER`, `DB_PASS` (tùy chọn `BANK_SYNC_API_URL`, `BANK_SYNC_API_TOKEN`) → **Deploy**.

## 4. Tài khoản mặc định
- **Admin Portal (`/admin_login.php`):** `admin` / `123456`
- **Khách hàng (`/login.php`):** `user1` / `123456`
