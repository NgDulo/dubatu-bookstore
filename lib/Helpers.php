<?php
// =============================================================================
// File: lib/Helpers.php
// Vai trò: Các hàm tiện ích dùng chung toàn hệ thống (Tiền tệ, Phân quyền, CSRF,
//          HTTP Header, Sinh chữ ký QR nội bộ & Nhãn màu trạng thái).
// Ánh xạ báo cáo: NFR-02 (Bảo mật CSRF/XSS), NFR-03 (Session), BR-05 (Mã QR).
// =============================================================================

/**
 * Định dạng số tiền sang chuẩn Việt Nam Đồng (VD: 129600 -> "129.600đ").
 */
function formatVND($num): string
{
    return number_format((float)$num, 0, ',', '.') . 'đ';
}

/**
 * Tính phần trăm giảm giá giữa giá bìa ($price) và giá bán ($discountPrice).
 */
function calcDiscountPercent($price, $discountPrice): int
{
    $p = (float)$price;
    $d = (float)$discountPrice;
    if ($p <= 0 || $d >= $p) {
        return 0;
    }
    return (int)round((1 - ($d / $p)) * 100);
}

// -----------------------------------------------------------------------------
// 1. KIỂM TRA ĐĂNG NHẬP & PHÂN QUYỀN (FR-08, FR-09)
// -----------------------------------------------------------------------------

function isLoggedIn(): bool
{
    return isset($_SESSION['user']) && !empty($_SESSION['user']['user_id']);
}

function isAdmin(): bool
{
    return isLoggedIn() && (($_SESSION['user']['role'] ?? '') === 'admin');
}

function currentUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

// -----------------------------------------------------------------------------
// 2. BẢO VỆ CHỐNG GIẢ MẠO YÊU CẦU CSRF (NFR-02)
// -----------------------------------------------------------------------------

/**
 * Sinh hoặc lấy lại CSRF token 64 ký tự hex lưu trong Session.
 */
function csrfToken(): string
{
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

/**
 * Xuất thẻ <input type="hidden" name="_csrf"> để gắn vào mọi form POST.
 */
function csrfField(): string
{
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Đối chiếu CSRF token bằng hash_equals() (chống tấn công Timing Attack).
 */
function verifyCsrfToken(?string $token = null): bool
{
    $provided = $token ?? ($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $expected = $_SESSION['_csrf_token'] ?? '';
    return $expected !== '' && is_string($provided) && hash_equals($expected, $provided);
}

// -----------------------------------------------------------------------------
// 3. TIỆN ÍCH HTTP HEADER & ĐƯỜNG DẪN DEPLOY (HTTPS / REVERSE PROXY)
// -----------------------------------------------------------------------------

/**
 * Đọc giá trị HTTP Header không phân biệt hoa/thường (dùng cho API & Webhook).
 */
function getHttpHeader(string $name): string
{
    $target = strtolower($name);
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower((string)$k) === $target) {
                return trim((string)$v);
            }
        }
    }
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$serverKey]) ? trim((string)$_SERVER[$serverKey]) : '';
}

/**
 * Kiểm tra request hiện tại có đang chạy qua HTTPS (bao gồm Reverse Proxy của Render).
 */
function isHttpsRequest(): bool
{
    return (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ||
        ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
    );
}

/**
 * Tạo URL tuyệt đối (https://domain/...) từ đường dẫn tương đối.
 */
function buildAbsoluteAppUrl(string $relativePath): string
{
    $scheme  = isHttpsRequest() ? 'https' : 'http';
    $hostHdr = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\');
    return $scheme . '://' . $hostHdr . ($baseDir ? $baseDir : '') . '/' . ltrim($relativePath, '/');
}

// -----------------------------------------------------------------------------
// 4. TỰ SINH MÃ QR THANH TOÁN NỘI BỘ & CHỮ KÝ HMAC (KHÔNG QUA BÊN THỨ 3)
// -----------------------------------------------------------------------------

/**
 * Tạo chữ ký HMAC-SHA256 bảo vệ đường dẫn qr_image.php chống giả mạo mã đơn.
 */
function buildPaymentQrSignature(string $orderCode): string
{
    return substr(hash_hmac('sha256', 'DUBATU_QR|' . strtoupper(trim($orderCode)), WEBHOOK_SECRET), 0, 32);
}

/**
 * Xác thực chữ ký HMAC cho qr_image.php bằng hash_equals().
 */
function verifyPaymentQrSignature(string $orderCode, string $sig): bool
{
    if ($orderCode === '' || $sig === '') {
        return false;
    }
    return hash_equals(buildPaymentQrSignature($orderCode), $sig);
}

/**
 * Tạo đường dẫn ảnh QR SVG nội bộ (trỏ thẳng tới qr_image.php trên chính server DUBATU).
 */
function buildPaymentQrUrl(string $orderCode): string
{
    $code = strtoupper(trim($orderCode));
    return 'qr_image.php?order_code=' . rawurlencode($code) . '&sig=' . buildPaymentQrSignature($code);
}

/**
 * Kiểm tra phương thức thanh toán có phải chuyển khoản QR không.
 * Vẫn nhận cả giá trị cũ 'VIETQR' để tương thích với đơn hàng cũ trong DB.
 */
function isQrPaymentMethod(string $method): bool
{
    return in_array(strtoupper(trim($method)), ['BANK_QR', 'VIETQR'], true);
}

/**
 * Kiểm tra đơn hàng có đang ở trạng thái chờ khách quét QR không.
 * Vẫn nhận tên cũ 'Chờ quét VietQR' để tương thích với dữ liệu cũ trong DB.
 */
function isWaitingQrStatus(string $status): bool
{
    return in_array($status, ['Chờ thanh toán QR', 'Chờ quét VietQR'], true);
}

/**
 * Sinh chuỗi EMVCo QRCPS / NAPAS 247 nội bộ (không gửi thông tin cá nhân ra bên thứ 3).
 */
function buildLocalQrPayload($amount, string $orderCode): string
{
    $amountInt = max(0, (int)round((float)$amount));
    $memo      = 'THANH TOAN ' . strtoupper(trim($orderCode));
    return LocalQr::buildNapasEmvPayload(PAYMENT_BANK_ID, PAYMENT_ACCOUNT_NO, $amountInt, $memo);
}

/**
 * Tạo URL ảnh QR thông tin sách nội bộ (phục vụ REST API đối tác).
 */
function buildBookQrUrl(array $book): string
{
    return 'qr_image.php?type=book&id=' . (int)($book['book_id'] ?? 0);
}

// -----------------------------------------------------------------------------
// 5. NHÃN MÀU HIỂN THỊ TRẠNG THÁI (ĐƠN HÀNG / ĐỐI SOÁT / HOÀN TIỀN)
// -----------------------------------------------------------------------------

function getOrderStatusMeta(string $status): array
{
    switch ($status) {
        case 'Chờ thanh toán QR':
        case 'Chờ quét VietQR':
            return ['bg' => 'bg-amber-50 text-amber-800 border-amber-200', 'dot' => 'bg-amber-500', 'icon' => 'fa-qrcode'];
        case 'Thanh toán thiếu':
            return ['bg' => 'bg-orange-50 text-orange-800 border-orange-300', 'dot' => 'bg-orange-500', 'icon' => 'fa-circle-half-stroke'];
        case 'Đã thanh toán':
            return ['bg' => 'bg-emerald-50 text-emerald-800 border-emerald-200', 'dot' => 'bg-emerald-500', 'icon' => 'fa-circle-check'];
        case 'Thanh toán COD':
            return ['bg' => 'bg-sky-50 text-sky-800 border-sky-200', 'dot' => 'bg-sky-500', 'icon' => 'fa-truck'];
        case 'Chờ xác nhận hủy':
            return ['bg' => 'bg-purple-50 text-purple-800 border-purple-300', 'dot' => 'bg-purple-500', 'icon' => 'fa-hourglass-half'];
        case 'Đang giao':
            return ['bg' => 'bg-indigo-50 text-indigo-800 border-indigo-200', 'dot' => 'bg-indigo-500', 'icon' => 'fa-truck-fast'];
        case 'Hoàn tất':
            return ['bg' => 'bg-[#EDF4F0] text-[#1B4332] border-[#C6DDD0]', 'dot' => 'bg-[#1B4332]', 'icon' => 'fa-check-double'];
        case 'Đã hủy':
            return ['bg' => 'bg-rose-50 text-rose-700 border-rose-200', 'dot' => 'bg-rose-500', 'icon' => 'fa-ban'];
        default:
            return ['bg' => 'bg-stone-100 text-stone-700 border-stone-200', 'dot' => 'bg-stone-400', 'icon' => 'fa-clock'];
    }
}

function getReconcileStatusMeta(string $matchStatus): array
{
    switch ($matchStatus) {
        case 'KHOP_THANH_TOAN':
            return ['label' => 'Khớp đủ tiền', 'bg' => 'bg-emerald-50 text-emerald-800 border-emerald-200'];
        case 'DU_TIEN':
            return ['label' => 'Chuyển thừa (Chờ hoàn)', 'bg' => 'bg-sky-50 text-sky-800 border-sky-200'];
        case 'THIEU_TIEN':
            return ['label' => 'Chuyển thiếu (Chờ bù)', 'bg' => 'bg-orange-50 text-orange-800 border-orange-300'];
        case 'KHONG_KHOP_MA':
            return ['label' => 'Không khớp mã đơn', 'bg' => 'bg-rose-50 text-rose-700 border-rose-200'];
        case 'DA_THANH_TOAN_TRUOC':
            return ['label' => 'Chuyển thêm đơn đã TT', 'bg' => 'bg-purple-50 text-purple-800 border-purple-200'];
        case 'CHUYEN_SAU_HUY':
            return ['label' => 'Chuyển vào đơn đã hủy', 'bg' => 'bg-rose-50 text-rose-800 border-rose-300'];
        case 'CHUYEN_KHI_CHO_HUY':
            return ['label' => 'Chuyển khi chờ duyệt hủy', 'bg' => 'bg-purple-50 text-purple-800 border-purple-300'];
        default:
            return ['label' => $matchStatus, 'bg' => 'bg-stone-100 text-stone-700 border-stone-200'];
    }
}

function getRefundStatusMeta(string $refundStatus): array
{
    switch ($refundStatus) {
        case 'CHO_HOAN_TIEN':
            return ['label' => 'Chờ hoàn tiền', 'bg' => 'bg-rose-50 text-rose-700 border-rose-200'];
        case 'DA_HOAN_TIEN':
            return ['label' => 'Đã hoàn tiền', 'bg' => 'bg-emerald-50 text-emerald-800 border-emerald-200'];
        default:
            return ['label' => 'Không cần hoàn', 'bg' => 'bg-stone-100 text-stone-500 border-stone-200'];
    }
}
