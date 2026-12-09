# Hướng dẫn Deploy Nhà Sách DUBATU bằng Docker

## 1. Chạy thử toàn bộ hệ thống (Web + MariaDB + phpMyAdmin) bằng Docker Compose
```bash
docker compose up -d --build
```
- Website: `http://localhost:8080`
- phpMyAdmin: `http://localhost:8081` (User: `dubatu`, Pass: `dubatu_secret_2026`, DB: `bookstoredb`)
- Dữ liệu mẫu (`database/bookstoredb_deploy.sql` — 140 sách, 10 danh mục, 4 voucher, 2 tài khoản) được **tự động nạp** khi khởi tạo container DB lần đầu.
- Tắt hệ thống: `docker compose down` (thêm `-v` nếu muốn xóa dữ liệu DB để nạp lại từ đầu).

---

## 2. Deploy công khai miễn phí lên Render (Docker) + TiDB Cloud (MySQL)
Phù hợp nhất khi giảng viên chấm cả **giao diện web** lẫn **REST API (`api.php`) trên Postman** (có HTTPS, không bị tường lửa chặn API).

### Bước 1: Tạo MySQL miễn phí trên TiDB Cloud (không cần thẻ tín dụng)
1. Đăng ký tài khoản tại https://tidbcloud.com → bấm **Create Cluster** → chọn gói **Serverless (Free)**, Region **Singapore**.
2. Vào Cluster → **Connect** → tạo mật khẩu và lưu lại 4 thông số: `Host`, `Port` (`4000`), `Username`, `Password`.
3. Mở **SQL Editor** trên TiDB Cloud → chạy:
   ```sql
   CREATE DATABASE bookstoredb CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
   USE bookstoredb;
   ```
   sau đó dán/import nội dung file `database/bookstoredb_deploy.sql`.

### Bước 2: Đẩy mã nguồn lên GitHub
```bash
git init
git add .
git commit -m "Deploy DUBATU Bookstore with Docker"
git branch -M main
git remote add origin https://github.com/<USERNAME>/<TEN-REPO>.git
git push -u origin main
```

### Bước 3: Deploy lên Render (https://render.com)
1. Chọn **New → Blueprint** (tự nhận `render.yaml`) hoặc **New → Web Service** → chọn repo GitHub → Runtime: **Docker**.
2. Điền các **Environment Variables**:
   - `DB_HOST` = host TiDB Cloud (VD: `gateway01.ap-southeast-1.prod.aws.tidbcloud.com`)
   - `DB_PORT` = `4000`
   - `DB_NAME` = `bookstoredb`
   - `DB_USER` = username TiDB Cloud
   - `DB_PASS` = mật khẩu TiDB Cloud
   - `DB_SSL`  = `1`
   - `PARTNER_API_KEY` = `DUBATU-PARTNER-2026`
3. Bấm **Create Web Service** → chờ ~2 phút là có link công khai `https://dubatu-bookstore.onrender.com`.

---

## 3. Deploy lên VPS (Ubuntu / Linux) chỉ với 1 lệnh
1. Cài Docker + Docker Compose trên VPS.
2. Clone repo từ GitHub vào VPS, tạo `.env` từ `.env.example` (đổi `WEB_PORT=80` và đặt mật khẩu mạnh cho `DB_PASS`, `DB_ROOT_PASS`).
3. Chạy `docker compose up -d --build` → truy cập bằng IP/domain của VPS.

---

## Tài khoản kiểm thử mặc định
- **Admin:** `admin` / `123456`
- **Khách hàng:** `user1` / `123456`
