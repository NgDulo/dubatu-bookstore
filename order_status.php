<?php
// File: order_status.php — API nội bộ kiểm tra nhanh trạng thái thanh toán VietQR (tự động cập nhật khi Webhook khớp tiền)
require_once __DIR__ . '/config/db.php';

header("Content-Type: application/json; charset=UTF-8");

$code  = strtoupper(trim($_GET['order_code'] ?? ''));
$phone = trim($_GET['phone'] ?? '');

if ($code === '' || $phone === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Thiếu mã đơn hàng hoặc số điện thoại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$stmt = $conn->prepare("
    SELECT order_id, order_code, final_amount, payment_method, payment_status
    FROM orders
    WHERE order_code = ? AND customer_phone = ?
    LIMIT 1
");
$stmt->execute([$code, $phone]);
$ord = $stmt->fetch();

if (!$ord) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'message' => 'Không tìm thấy đơn hàng.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$isPaid = in_array($ord['payment_status'], ['Đã thanh toán', 'Đang giao', 'Hoàn tất'], true);
echo json_encode([
    'ok'             => true,
    'order_code'     => $ord['order_code'],
    'payment_status' => $ord['payment_status'],
    'is_paid'        => $isPaid,
    'final_amount'   => (float)$ord['final_amount'],
], JSON_UNESCAPED_UNICODE);
exit;
?>
