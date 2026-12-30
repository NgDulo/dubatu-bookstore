<?php
// =============================================================================
// File: qr_image.php
// Vai trò: Endpoint tự sinh ảnh mã QR vector SVG 100% nội bộ tại máy chủ DUBATU.
// Bảo mật: KHÔNG gửi STK, số tiền hay mã đơn ra bên thứ 3; xác thực chữ ký HMAC.
// Thông minh: Nếu đơn đang 'Thanh toán thiếu', tự sinh QR đúng SỐ TIỀN CÒN THIẾU.
// Ánh xạ báo cáo: FR-06, BR-05, BR-07, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

header("X-Content-Type-Options: nosniff");
header("X-QR-Generator: DUBATU-LocalQr-SelfHosted");

$type = strtolower(trim($_GET['type'] ?? 'order'));

// 1. Sinh QR thông tin sách (thay cho api.qrserver.com)
if ($type === 'book') {
    $bookId = intval($_GET['id'] ?? 0);
    if ($bookId <= 0) {
        http_response_code(400);
        exit('Invalid book id');
    }
    $stmt = $conn->prepare("SELECT title, isbn, author, publisher, discount_price FROM books WHERE book_id = ? LIMIT 1");
    $stmt->execute([$bookId]);
    $book = $stmt->fetch();
    if (!$book) {
        http_response_code(404);
        exit('Book not found');
    }
    $lines = [
        "DUBATU BOOKSTORE",
        "Ten: " . $book['title'],
        "ISBN: " . $book['isbn'],
        "Tac gia: " . $book['author'],
        "NXB: " . $book['publisher'],
        "Gia: " . formatVND($book['discount_price']),
    ];
    $svg = LocalQr::renderSvg(implode("\n", $lines));
    header("Content-Type: image/svg+xml; charset=UTF-8");
    header("Cache-Control: public, max-age=3600");
    echo $svg;
    exit;
}

// 2. Sinh QR thanh toán chuyển khoản EMVCo / NAPAS 247 nội bộ cho đơn hàng (xác thực chữ ký HMAC)
$orderCode = strtoupper(trim($_GET['order_code'] ?? ''));
$sig       = trim($_GET['sig'] ?? '');

if ($orderCode === '' || !verifyPaymentQrSignature($orderCode, $sig)) {
    http_response_code(403);
    exit('Forbidden: invalid QR signature');
}

$stmt = $conn->prepare("
    SELECT order_code, final_amount, paid_amount, payment_status
    FROM orders
    WHERE order_code = ?
    LIMIT 1
");
$stmt->execute([$orderCode]);
$order = $stmt->fetch();

if (!$order) {
    http_response_code(404);
    exit('Order not found');
}

$finalAmount = max(0, (int)round((float)$order['final_amount']));
$paidAmount  = max(0, (int)round((float)($order['paid_amount'] ?? 0)));

// Nếu khách đã chuyển thiếu một phần -> tự động sinh QR mới đúng bằng SỐ TIỀN CÒN THIẾU để khách quét bù!
$amountToPay = ($paidAmount > 0 && $paidAmount < $finalAmount)
    ? ($finalAmount - $paidAmount)
    : $finalAmount;

$memo    = "THANH TOAN " . $order['order_code'];
$payload = LocalQr::buildNapasEmvPayload(VIETQR_BANK_ID, VIETQR_ACCOUNT_NO, $amountToPay, $memo);
$svg     = LocalQr::renderSvg($payload);

header("Content-Type: image/svg+xml; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
echo $svg;
exit;
