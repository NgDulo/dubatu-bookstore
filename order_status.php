<?php
// =============================================================================
// File: order_status.php
// Vai trò: API nội bộ cho trang khách polling mỗi 5 giây để tự cập nhật trạng thái
//          thanh toán (WAITING / PARTIAL_PAID + QR bù / PAID / OVERPAID / CANCELLED).
// Ánh xạ báo cáo: FR-06, FR-10, NFR-04 (bắt buộc khớp cặp order_code + phone).
// =============================================================================
require_once __DIR__ . '/config/db.php';

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

// Bước 1: Kiểm tra bảo mật — bắt buộc truyền đủ cặp order_code + customer_phone (NFR-04)
$code  = strtoupper(trim($_GET['order_code'] ?? ''));
$phone = trim($_GET['phone'] ?? '');

if ($code === '' || $phone === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Thiếu mã đơn hàng hoặc số điện thoại.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$stmt = $conn->prepare("
    SELECT order_id, order_code, final_amount, paid_amount, overpaid_amount,
           refund_status, refund_note, payment_method, payment_status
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

$finalAmount    = (float)$ord['final_amount'];
$paidAmount     = (float)($ord['paid_amount'] ?? 0);
$overpaidAmount = (float)($ord['overpaid_amount'] ?? 0);
$isPaid          = in_array($ord['payment_status'], ['Đã thanh toán', 'Đang giao', 'Hoàn tất'], true);
$isCancelled     = ($ord['payment_status'] === 'Đã hủy');
$isCancelPending = ($ord['payment_status'] === 'Chờ xác nhận hủy');

// Nếu đơn đã được Admin xác nhận thủ công trước đó (paid_amount = 0 nhưng status = Đã thanh toán)
if ($isPaid && $paidAmount <= 0) {
    $paidAmount = $finalAmount;
}

$remainingAmount = $isPaid ? 0.0 : max(0.0, $finalAmount - $paidAmount);
$isPartial       = (!$isPaid && !$isCancelled && !$isCancelPending && $paidAmount > 0 && $remainingAmount > 0);
$isOverpaid      = ($overpaidAmount > 0);

// Bước 2: Quy đổi sang 6 trạng thái gọn cho JavaScript polling mỗi 5 giây:
// CANCELLED | CANCEL_PENDING | OVERPAID | PAID | PARTIAL_PAID | WAITING
if ($isCancelled) {
    $reconcileState = 'CANCELLED';
} elseif ($isCancelPending) {
    $reconcileState = 'CANCEL_PENDING';
} elseif ($isPaid && $isOverpaid) {
    $reconcileState = 'OVERPAID';
} elseif ($isPaid) {
    $reconcileState = 'PAID';
} elseif ($isPartial) {
    $reconcileState = 'PARTIAL_PAID';
} else {
    $reconcileState = 'WAITING';
}

// Lịch sử các lần chuyển khoản đã ghi nhận cho đơn hàng này
$txStmt = $conn->prepare("
    SELECT gateway_tx_id, gateway_name, transfer_amount, transfer_time, match_status
    FROM payment_transactions
    WHERE order_id = ?
    ORDER BY tx_id ASC
");
$txStmt->execute([(int)$ord['order_id']]);
$txList = $txStmt->fetchAll();

// URL ảnh QR nội bộ tự cập nhật đúng số tiền còn thiếu (thêm &v= để tránh cache ảnh khi chuyển bù)
$qrUrl = buildPaymentQrUrl($ord['order_code']) . '&v=' . (int)round($paidAmount);

echo json_encode([
    'ok'               => true,
    'order_code'       => $ord['order_code'],
    'payment_status'   => $ord['payment_status'],
    'reconcile_state'  => $reconcileState,
    'is_paid'          => $isPaid,
    'is_partial'       => $isPartial,
    'is_overpaid'      => $isOverpaid,
    'final_amount'     => $finalAmount,
    'paid_amount'      => $paidAmount,
    'remaining_amount' => $remainingAmount,
    'overpaid_amount'  => $overpaidAmount,
    'refund_status'    => $ord['refund_status'] ?? 'NONE',
    'refund_note'      => $ord['refund_note'] ?? '',
    'qr_url'           => $qrUrl,
    'transactions'     => $txList,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
