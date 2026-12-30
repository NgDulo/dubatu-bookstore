# Hướng dẫn đọc & học code — Nhà Sách DUBATU

Tài liệu này giúp cả nhóm nắm nhanh toàn bộ kiến trúc mã nguồn, thứ tự đọc code từ dễ đến khó và 4 luồng nghiệp vụ trọng tâm.

> File này đã được chặn truy cập HTTP trong `.htaccess` (tương tự `DEPLOY.md`) nên không lộ ra ngoài khi deploy.

---

## 1. Bản đồ thư mục & vai trò từng file

### A. Khởi tạo & Thư viện lõi (`config/`, `lib/`)
| File | Vai trò |
|---|---|
| `config/db.php` | Điểm khởi tạo duy nhất cho môi trường Deploy (Render / TiDB Cloud): nạp `lib/*`, mở Session bảo mật, đọc biến môi trường qua hàm `envVal()`, kết nối PDO MySQL/TiDB (TLS cổng 4000), tự tạo bảng/cột đối soát 1 lần/phiên. |
| `lib/Helpers.php` | Hàm tiện ích dùng chung: format tiền VND, phân quyền (`isLoggedIn`, `isAdmin`), CSRF token, đọc HTTP header, nhận diện QR (`isQrPaymentMethod`, `isWaitingQrStatus`), ký & kiểm tra chữ ký HMAC (`buildPaymentQrUrl`), nhãn màu trạng thái. |
| `lib/CartService.php` | Giỏ hàng chọn lọc (`selected`), đồng bộ giỏ hàng giữa Session và bảng `user_cart`, làm mới giá/tồn kho từ DB và dựng cây danh mục 2 cấp động. |
| `lib/OrderService.php` | **Trái tim nghiệp vụ:** `createOrderTransaction()` (đặt hàng ACID), `evaluatePromotion()` (kiểm tra voucher), `canAutoCancelOrder()` / `canRequestCancelOrder()` / `requestCancelLockedOrder()` / `cancelLockedOrder()` / `resolveOrderStatusBeforeCancel()` (hủy đơn bán tự động), `applyPaymentAmountToLockedOrder()` & `reconcileIncomingTransfer()` (đối soát thiếu/đủ/thừa lũy đẳng). |
| `lib/LocalQr.php` | Tự sinh chuỗi EMVCo QRCPS / NAPAS 247 và vẽ ảnh vector SVG mã QR 100% bằng PHP thuần (không gọi API bên thứ 3). |
| `lib/BankSync.php` | Phân tích thông báo biến động số dư, sao kê CSV/JSON và đồng bộ Pull Sync từ Bank Open API (nếu cấu hình). |

### B. Phân hệ Khách hàng (Storefront)
- `header.php`, `footer.php`, `components/book_card.php`, `assets/css/style.css`: khung giao diện dùng chung.
- `index.php`, `category.php`, `book-detail.php`: duyệt sách, lọc danh mục, tìm kiếm, xem chi tiết.
- `cart_add.php`, `cart.php`: thêm sách, tích chọn từng món, kiểm tra tồn kho, áp voucher.
- `checkout.php`: thu thập thông tin giao hàng, gọi `createOrderTransaction()`, hiển thị mã QR & polling trạng thái thanh toán mỗi 5 giây.
- `orders.php`: lịch sử/tra cứu đơn hàng (khách vãng lai bắt buộc khớp `order_code + phone`), mở lại QR bù thiếu, hủy đơn bán tự động.
- `login.php`, `register.php`, `logout.php`, `profile.php`: tài khoản độc giả.

### C. Phân hệ Quản trị (Admin Portal — tách biệt hoàn toàn)
- `admin_login.php`, `admin_logout.php`: cổng đăng nhập/đăng xuất riêng (không dùng `header.php`/`footer.php` của khách).
- `admin.php`: bộ điều phối chính (`?tab=orders|reconcile|books|promos|users`).
- `admin/actions.php`: điều phối 14 thao tác POST qua `switch ($formType)`, tách thành 4 nhóm hàm dễ đọc (`adminUpdateOrderStatus`, `adminApproveCancelOrder`, `adminRejectCancelOrder`, `adminSaveBook`, `adminDeleteBook`, `adminAddPromo`, `adminTogglePromo`, `adminDeletePromo`, `adminSimulateWebhook`, `adminImportStatement`, `adminPullBankSync`, `adminManualReconcileTx`, `adminConfirmRefund`).
- `admin/data.php`: nạp KPI và truy vấn dữ liệu **chỉ cho tab đang mở**.
- `admin/layout_header.php`, `admin/layout_footer.php`, `admin/views/*.php`: giao diện từng tab.

### D. Thanh toán QR nội bộ, Webhook & REST API
- `qr_image.php`: xuất ảnh SVG mã QR (xác thực chữ ký HMAC cho QR đơn hàng; tự sinh QR đúng **số tiền còn thiếu** nếu đơn đang `Thanh toán thiếu`).
- `order_status.php`: JSON API cho frontend polling mỗi 5 giây (`WAITING`, `PARTIAL_PAID`, `PAID`, `OVERPAID`, `CANCEL_PENDING`, `CANCELLED`).
- `webhook_payment.php`: nhận biến động số dư tự động từ **SePay**, Casso hoặc Self-Hosted Notification (`Authorization: Apikey`, `secure-token`, hoặc `X-Webhook-Secret`).
- `bank_sync.php`: endpoint CLI/POST chạy Pull Sync từ Bank Open API chính chủ.
- `api.php`: REST API đối tác (`init`, `check_promo`, `create_order` — dùng chung `createOrderTransaction()` với web).

### E. Triển khai (Deploy)
- `Dockerfile`, `docker-compose.yml`, `render.yaml`, `.env.example`, `.github/workflows/ci-cd.yml`, `database/bookstoredb_deploy.sql`, `DEPLOY.md`.

---

## 2. Thứ tự đọc code từ dễ đến khó (8 bước)

1. **`config/db.php`** — hiểu cách dự án nạp thư viện, mở Session và đọc biến môi trường.
2. **`lib/Helpers.php`** — nắm các hàm tiện ích nhỏ (CSRF, HTTP header, chữ ký QR, nhãn trạng thái).
3. **`database/bookstoredb_deploy.sql`** — xem cấu trúc bảng (`categories`, `books`, `users`, `user_cart`, `promotions`, `orders`, `order_items`, `payment_transactions`).
4. **`lib/CartService.php` → `cart.php`** — hiểu luồng giỏ hàng chọn lọc và đồng bộ DB.
5. **`lib/OrderService.php`** — đọc lần lượt: `evaluatePromotion()` → `createOrderTransaction()` → nhóm hàm hủy đơn → `applyPaymentAmountToLockedOrder()` → `reconcileIncomingTransfer()`.
6. **`checkout.php` & `api.php`** — thấy cách web và REST API dùng chung 1 hàm đặt hàng `createOrderTransaction()`.
7. **`qr_image.php` → `webhook_payment.php` → `order_status.php` → `orders.php`** — hiểu trọn vòng đời từ lúc sinh QR đến lúc SePay bắn tiền về và cập nhật màn hình khách.
8. **`admin.php` → `admin/actions.php` → `admin/data.php` → `admin/views/orders.php` & `reconcile.php`** — hiểu cách tách gọn trang quản trị.

---

## 3. Tóm tắt 4 luồng nghiệp vụ trọng tâm

### Luồng 1: Đặt hàng nguyên tử ACID chống Deadlock (`createOrderTransaction`)
1. Gom số lượng theo `book_id` và `ksort()` tăng dần để hai người mua cùng lúc luôn khóa sách theo cùng thứ tự → chống Deadlock.
2. Mở `beginTransaction()` và `SELECT ... FROM books WHERE book_id = ? FOR UPDATE` để khóa dòng tồn kho → chống bán vượt kho.
3. Lấy **giá từ CSDL** (`discount_price`), tuyệt đối không tin giá client gửi lên.
4. Kiểm tra lại voucher bằng `evaluatePromotion()` (bao gồm điều kiện đơn đầu tiên).
5. Sinh mã đơn `DBTxxxxxx`, lưu `orders` + `order_items`, trừ `stock` / cộng `sold_count`, rồi `commit()` (có lỗi thì `rollBack()`).

### Luồng 2: Sinh mã QR nội bộ EMVCo/NAPAS + HMAC (`qr_image.php`, `lib/LocalQr.php`)
- Link ảnh QR luôn kèm chữ ký `sig = HMAC-SHA256("DUBATU_QR|" . $orderCode, WEBHOOK_SECRET)` để người lạ không đoán/giả mạo link mã đơn khác.
- `qr_image.php` đọc `final_amount - paid_amount` từ DB để nếu khách **chuyển thiếu**, mã QR mới tự động mang đúng **số tiền còn thiếu**.
- Toàn bộ QR được render thành `<svg>` ngay trên server DUBATU, không gửi STK hay mã đơn sang web QR bên thứ 3.

### Luồng 3: Đối soát SePay lũy đẳng — Thiếu / Đủ / Thừa (`webhook_payment.php`, `reconcileIncomingTransfer`)
1. Xác thực khóa bí mật bằng `hash_equals()` (SePay gửi `Authorization: Apikey <WEBHOOK_SECRET>`).
2. Bỏ qua giao dịch tiền ra (`transferType != 'in'`).
3. Kiểm tra trùng `gateway_tx_id` trong `payment_transactions` → nếu SePay gửi lặp webhook thì trả `TRUNG_GIAO_DICH`, không cộng tiền 2 lần.
4. Dùng Regex `\b(DBT\d{6})\b` tách mã đơn từ nội dung chuyển khoản rồi gọi `applyPaymentAmountToLockedOrder()`:
   - Không thấy mã / sai mã → lưu `KHONG_KHOP_MA` để Admin khớp tay.
   - Lũy kế `< final_amount` → `Thanh toán thiếu` (chờ khách quét bù).
   - Lũy kế `== final_amount` → `Đã thanh toán`.
   - Lũy kế `> final_amount` → `Đã thanh toán` + đưa phần dư vào `CHO_HOAN_TIEN`.
   - Chuyển vào đơn `Đã hủy` → đưa 100% vào `CHO_HOAN_TIEN` (`CHUYEN_SAU_HUY`).
   - Chuyển vào đơn `Chờ xác nhận hủy` → vẫn cộng dồn tránh mất tiền (`CHUYEN_KHI_CHO_HUY`) và cập nhật `prev_payment_status`.

### Luồng 4: Hủy đơn bán tự động (`orders.php`, `lib/OrderService.php`, `admin/actions.php`)
- **Tự hủy ngay (`canAutoCancelOrder`):** chỉ áp dụng khi là đơn chuyển khoản QR đang chờ **và** `paid_amount <= 0` → gọi `cancelLockedOrder()` hủy sang `Đã hủy` và hoàn tồn kho.
- **Chờ Admin duyệt (`canRequestCancelOrder`):** đơn COD hoặc đơn QR đã chuyển một phần/toàn bộ → gọi `requestCancelLockedOrder()` lưu `prev_payment_status`, `cancel_reason`, `cancel_requested_at` rồi chuyển sang `Chờ xác nhận hủy`.
- **Admin xử lý:**
  - `approve_cancel` → gọi `cancelLockedOrder()` (hoàn kho + tự đưa số tiền đã chuyển vào `CHO_HOAN_TIEN`).
  - `reject_cancel` → gọi `resolveOrderStatusBeforeCancel()` để khôi phục đúng trạng thái trước khi khách xin hủy.

---

## 4. Các kỹ thuật bảo mật đang áp dụng

- **Chống SQL Injection:** dùng PDO Prepared Statements (`?`) và tắt `ATTR_EMULATE_PREPARES`.
- **Chống XSS:** escape đầu ra HTML bằng `htmlspecialchars(...)`.
- **Chống CSRF:** mọi form POST và AJAX đổi dữ liệu đều kiểm tra `verifyCsrfToken()` bằng `hash_equals()`.
- **Chống Timing Attack:** so sánh API Key, Webhook Secret và chữ ký QR bằng `hash_equals()`.
- **Bảo mật phiên đăng nhập:** `HttpOnly`, `SameSite=Lax`, tự bật `Secure` trên HTTPS và gọi `session_regenerate_id(true)` sau khi đăng nhập.
- **Bảo vệ file nội bộ:** `.htaccess` chặn truy cập trực tiếp vào `config/`, `lib/`, `admin/`, `database/`, `components/`, `Dockerfile`, `render.yaml`, `DEPLOY.md`, `CODE_GUIDE.md` và mọi file `.sql` / `.env`.
- **Quyền riêng tư tra cứu:** khách vãng lai phải nhập đúng đồng thời `order_code` + `customer_phone` trên `orders.php` và `order_status.php`.
