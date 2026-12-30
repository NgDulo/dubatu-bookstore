<?php
// =============================================================================
// File: lib/OrderService.php
// Vai trò: Toàn bộ nghiệp vụ lõi về Đơn hàng, Khuyến mãi, Tồn kho & Đối soát dòng tiền.
// Ánh xạ báo cáo:
//   - BR-01: Chốt giá máy chủ (order_items.unit_price).
//   - BR-02 & BR-03: Kiểm tra voucher & điều kiện đơn đầu tiên (WELCOME20).
//   - BR-04: Đặt hàng nguyên tử ACID + ksort(book_id) chống Deadlock + SELECT ... FOR UPDATE.
//   - BR-05: Sinh mã đơn duy nhất DBTxxxxxx.
//   - BR-06: Hủy đơn hoàn tồn kho & khóa trạng thái kết thúc ('Hoàn tất', 'Đã hủy').
//   - BR-07: Đối soát dòng tiền lũy đẳng (UNIQUE gateway_tx_id), cộng dồn chuyển thiếu & ghi nhận hoàn thừa.
// =============================================================================

/**
 * Sinh mã đơn hàng duy nhất định dạng DBT + 6 chữ số (BR-05).
 */
function generateUniqueOrderCode(PDO $conn): string
{
    $checkStmt = $conn->prepare("SELECT 1 FROM orders WHERE order_code = ? LIMIT 1");
    for ($attempt = 0; $attempt < 15; $attempt++) {
        $candidate = 'DBT' . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $checkStmt->execute([$candidate]);
        if (!$checkStmt->fetch()) {
            return $candidate;
        }
    }
    throw new Exception("Không thể sinh mã đơn hàng duy nhất. Vui lòng thử lại.");
}

/**
 * Kiểm tra & tính toán chiết khấu Voucher tập trung phía máy chủ (BR-02, BR-03).
 * Dùng chung cho cả cart.php, checkout.php và api.php để tránh lặp code.
 */
function evaluatePromotion(PDO $conn, string $promoCode, float $subTotal, string $customerPhone = '', ?int $userId = null): array
{
    $code = strtoupper(trim($promoCode));
    if ($code === '') {
        return ['ok' => false, 'code' => 400, 'reason' => 'empty', 'discount' => 0.0, 'final' => max(0.0, $subTotal), 'promo' => null, 'message' => 'Chưa nhập mã khuyến mãi.'];
    }

    $stmt = $conn->prepare("
        SELECT * FROM promotions
        WHERE promo_code = ? AND is_active = 1 AND end_date >= CURDATE()
        LIMIT 1
    ");
    $stmt->execute([$code]);
    $promo = $stmt->fetch();

    if (!$promo) {
        return ['ok' => false, 'code' => 422, 'reason' => 'not_found', 'discount' => 0.0, 'final' => max(0.0, $subTotal), 'promo' => null, 'message' => "Mã giảm giá \"{$code}\" không tồn tại hoặc đã hết hạn."];
    }

    // Kiểm tra quy tắc đơn hàng đầu tiên (BR-03): chỉ tính các đơn khác trạng thái 'Đã hủy'
    if (!empty($promo['first_order_only']) && ($customerPhone !== '' || ($userId !== null && $userId > 0))) {
        $conds  = [];
        $params = [];
        if ($customerPhone !== '') {
            $conds[]  = 'customer_phone = ?';
            $params[] = $customerPhone;
        }
        if ($userId !== null && $userId > 0) {
            $conds[]  = 'user_id = ?';
            $params[] = $userId;
        }
        $chkSql  = "SELECT COUNT(*) FROM orders WHERE (" . implode(' OR ', $conds) . ") AND payment_status != 'Đã hủy'";
        $chkStmt = $conn->prepare($chkSql);
        $chkStmt->execute($params);
        if ((int)$chkStmt->fetchColumn() > 0) {
            return [
                'ok'       => false,
                'code'     => 422,
                'reason'   => 'first_order_used',
                'discount' => 0.0,
                'final'    => max(0.0, $subTotal),
                'promo'    => $promo,
                'message'  => "Mã {$code} chỉ áp dụng cho đơn hàng đầu tiên (tài khoản hoặc số điện thoại này đã từng đặt hàng).",
            ];
        }
    }

    if ($subTotal <= 0) {
        return ['ok' => false, 'code' => 422, 'reason' => 'empty_subtotal', 'discount' => 0.0, 'final' => 0.0, 'promo' => $promo, 'message' => "Hãy chọn sản phẩm muốn mua để áp dụng mã {$code}."];
    }

    if ($subTotal < (float)$promo['min_order_value']) {
        return [
            'ok'       => false,
            'code'     => 422,
            'reason'   => 'min_order',
            'discount' => 0.0,
            'final'    => max(0.0, $subTotal),
            'promo'    => $promo,
            'message'  => "Đơn hàng cần tối thiểu " . formatVND($promo['min_order_value']) . " để dùng mã {$code}.",
        ];
    }

    // Công thức BR-02: giảm = min(max_discount, round(tạm_tính * % / 100))
    $discount = round($subTotal * ((float)$promo['discount_percent'] / 100));
    if ($discount > (float)$promo['max_discount']) {
        $discount = (float)$promo['max_discount'];
    }

    return [
        'ok'       => true,
        'code'     => 200,
        'reason'   => 'ok',
        'discount' => $discount,
        'final'    => max(0.0, $subTotal - $discount),
        'promo'    => $promo,
        'message'  => "Đã áp dụng mã {$code}: giảm " . formatVND($discount),
    ];
}

/**
 * Tạo đơn hàng nguyên tử ACID dùng chung cho cả Web (checkout.php) và REST API (api.php).
 * Luồng 5 bước:
 *   1) ksort($items) theo book_id để chống Deadlock (BR-04).
 *   2) Mở Transaction + khóa dòng SELECT ... FOR UPDATE kiểm tra tồn kho (NFR-01).
 *   3) Tính lại tổng tiền hoàn toàn từ discount_price trong CSDL (BR-01).
 *   4) Kiểm tra mã giảm giá qua evaluatePromotion() (BR-02, BR-03).
 *   5) Sinh mã DBTxxxxxx (BR-05), lưu orders/order_items, trừ stock & COMMIT.
 *
 * Tham số $input:
 *   - user_id (?int), customer_name, customer_phone, customer_address, payment_method
 *   - promo_code (?string), items (array book_id => qty), strict_promo (bool)
 */
function createOrderTransaction(PDO $conn, array $input): array
{
    $userId          = isset($input['user_id']) && (int)$input['user_id'] > 0 ? (int)$input['user_id'] : null;
    $customerName    = trim((string)($input['customer_name'] ?? ''));
    $customerPhone   = trim((string)($input['customer_phone'] ?? ''));
    $customerAddress = trim((string)($input['customer_address'] ?? ''));
    $paymentMethod   = strtoupper(trim((string)($input['payment_method'] ?? 'BANK_QR')));
    $promoCode       = strtoupper(trim((string)($input['promo_code'] ?? '')));
    $strictPromo     = !empty($input['strict_promo']);

    // Chuẩn hóa danh sách sách [book_id => qty] và sắp xếp tăng dần chống Deadlock
    $orderedItems = [];
    foreach (($input['items'] ?? []) as $bid => $qty) {
        $bidInt = (int)$bid;
        $qtyInt = (int)$qty;
        if ($bidInt > 0 && $qtyInt > 0) {
            $orderedItems[$bidInt] = ($orderedItems[$bidInt] ?? 0) + $qtyInt;
        }
    }
    ksort($orderedItems);

    if (empty($orderedItems)) {
        return ['ok' => false, 'http_code' => 400, 'reason' => 'empty_items', 'message' => 'Danh sách sản phẩm đặt hàng không hợp lệ.'];
    }

    try {
        $conn->beginTransaction();

        // Bước 2 & 3: Khóa tồn kho và chốt giá trực tiếp từ CSDL
        $totalAmount   = 0.0;
        $verifiedItems = [];
        $lockStmt      = $conn->prepare("SELECT book_id, title, discount_price, stock, image_url FROM books WHERE book_id = ? FOR UPDATE");

        foreach ($orderedItems as $bid => $qty) {
            $lockStmt->execute([$bid]);
            $book = $lockStmt->fetch();

            if (!$book) {
                $conn->rollBack();
                return ['ok' => false, 'http_code' => 404, 'reason' => 'not_found', 'message' => "Không tìm thấy sách có book_id = {$bid}."];
            }
            if ((int)$book['stock'] < $qty) {
                $conn->rollBack();
                return [
                    'ok'        => false,
                    'http_code' => 409,
                    'reason'    => 'out_of_stock',
                    'message'   => "Sản phẩm '{$book['title']}' chỉ còn {$book['stock']} cuốn trong kho, không đủ số lượng {$qty}.",
                ];
            }

            $unitPrice    = (float)$book['discount_price'];
            $totalAmount += $unitPrice * $qty;
            $verifiedItems[] = [
                'book_id'    => (int)$book['book_id'],
                'title'      => $book['title'],
                'image'      => $book['image_url'],
                'qty'        => $qty,
                'price'      => $unitPrice,
                'unit_price' => $unitPrice,
            ];
        }

        // Bước 4: Xác thực & tính chiết khấu voucher phía máy chủ
        $discountAmount = 0.0;
        $appliedCode    = null;
        if ($promoCode !== '') {
            $promoCheck = evaluatePromotion($conn, $promoCode, $totalAmount, $customerPhone, $userId);
            if ($promoCheck['ok']) {
                $discountAmount = (float)$promoCheck['discount'];
                $appliedCode    = $promoCheck['promo']['promo_code'];
            } elseif ($strictPromo) {
                $conn->rollBack();
                return [
                    'ok'        => false,
                    'http_code' => (int)$promoCheck['code'],
                    'reason'    => $promoCheck['reason'] ?? 'invalid_promo',
                    'message'   => $promoCheck['message'],
                ];
            } elseif (($promoCheck['reason'] ?? '') === 'first_order_used') {
                $conn->rollBack();
                return [
                    'ok'        => false,
                    'http_code' => 422,
                    'reason'    => 'first_order_used',
                    'message'   => $promoCheck['message'] . ' Hệ thống đã gỡ mã, vui lòng kiểm tra lại tổng tiền và xác nhận đặt hàng.',
                ];
            }
        }

        // Bước 5: Sinh mã đơn, lưu orders/order_items và cập nhật tồn kho
        $finalAmount   = max(0.0, $totalAmount - $discountAmount);
        $orderCode     = generateUniqueOrderCode($conn);
        $isQrMethod    = isQrPaymentMethod($paymentMethod);
        $qrRelativeUrl = $isQrMethod ? buildPaymentQrUrl($orderCode) : null;
        $paymentStatus = $isQrMethod ? 'Chờ thanh toán QR' : 'Thanh toán COD';

        $insertOrder = $conn->prepare("
            INSERT INTO orders (
                order_code, user_id, customer_name, customer_phone, customer_address,
                promo_code, total_amount, discount_amount, final_amount,
                payment_method, payment_status, vietqr_url
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insertOrder->execute([
            $orderCode, $userId, $customerName, $customerPhone, $customerAddress,
            $appliedCode, $totalAmount, $discountAmount, $finalAmount,
            $paymentMethod, $paymentStatus, $qrRelativeUrl,
        ]);
        $orderId = (int)$conn->lastInsertId();

        $insertItem = $conn->prepare("INSERT INTO order_items (order_id, book_id, quantity, unit_price) VALUES (?, ?, ?, ?)");
        $updateBook = $conn->prepare("UPDATE books SET stock = stock - ?, sold_count = sold_count + ? WHERE book_id = ?");
        foreach ($verifiedItems as $vi) {
            $insertItem->execute([$orderId, $vi['book_id'], $vi['qty'], $vi['unit_price']]);
            $updateBook->execute([$vi['qty'], $vi['qty'], $vi['book_id']]);
        }

        $conn->commit();
        return [
            'ok'              => true,
            'order_id'        => $orderId,
            'order_code'      => $orderCode,
            'total_amount'    => $totalAmount,
            'discount_amount' => $discountAmount,
            'final_amount'    => $finalAmount,
            'promo_code'      => $appliedCode,
            'payment_method'  => $paymentMethod,
            'payment_status'  => $paymentStatus,
            'is_qr_method'    => $isQrMethod,
            'qr_relative_url' => $qrRelativeUrl,
            'items'           => $verifiedItems,
        ];
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'http_code' => 500, 'reason' => 'server_error', 'message' => 'Lỗi xử lý đơn hàng: ' . $e->getMessage()];
    }
}

/**
 * Hoàn trả tồn kho và trừ lượt bán khi đơn hàng bị hủy (BR-06).
 * Luôn được gọi bên trong PDO Transaction đang mở.
 */
function restoreOrderStock(PDO $conn, int $orderId): void
{
    $itemsStmt = $conn->prepare("SELECT book_id, quantity FROM order_items WHERE order_id = ? ORDER BY book_id ASC");
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll();

    $restoreStmt = $conn->prepare("
        UPDATE books
        SET stock = stock + ?, sold_count = GREATEST(0, sold_count - ?)
        WHERE book_id = ?
    ");
    foreach ($items as $it) {
        $qty = max(0, (int)$it['quantity']);
        if ($qty > 0) {
            $restoreStmt->execute([$qty, $qty, (int)$it['book_id']]);
        }
    }
}

/**
 * Kiểm tra đơn có được phép tự hủy ngay không (không cần Admin duyệt).
 * CHỈ cho phép tự hủy khi là chuyển khoản QR đang chờ thanh toán VÀ chưa nhận đồng nào (paid_amount <= 0).
 */
function canAutoCancelOrder(array $order): bool
{
    $method = (string)($order['payment_method'] ?? '');
    $status = (string)($order['payment_status'] ?? '');
    $paid   = (float)($order['paid_amount'] ?? 0);

    return isQrPaymentMethod($method)
        && $paid <= 0
        && isWaitingQrStatus($status);
}

/**
 * Kiểm tra đơn có cần gửi yêu cầu hủy chờ Admin xác nhận không (bán tự động).
 * Áp dụng cho: COD, đơn QR đã chuyển một phần/toàn bộ (paid_amount > 0 hoặc 'Thanh toán thiếu'/'Đã thanh toán').
 */
function canRequestCancelOrder(array $order): bool
{
    $status = (string)($order['payment_status'] ?? '');
    if (in_array($status, ['Đang giao', 'Hoàn tất', 'Đã hủy', 'Chờ xác nhận hủy'], true)) {
        return false;
    }
    if (canAutoCancelOrder($order)) {
        return false;
    }
    return in_array($status, ['Thanh toán COD', 'Thanh toán thiếu', 'Đã thanh toán'], true)
        || isWaitingQrStatus($status);
}

/**
 * Suy luận trạng thái hợp lệ để khôi phục khi Admin từ chối yêu cầu hủy đơn.
 */
function resolveOrderStatusBeforeCancel(array $ord): string
{
    $allowed = ['Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao'];
    $prev    = trim((string)($ord['prev_payment_status'] ?? ''));
    if ($prev !== '' && in_array($prev, $allowed, true)) {
        return $prev;
    }

    $paid   = (float)($ord['paid_amount'] ?? 0);
    $final  = (float)($ord['final_amount'] ?? 0);
    $method = (string)($ord['payment_method'] ?? '');
    if ($paid >= $final && $final > 0) {
        return 'Đã thanh toán';
    }
    if ($paid > 0) {
        return 'Thanh toán thiếu';
    }
    return isQrPaymentMethod($method) ? 'Chờ thanh toán QR' : 'Thanh toán COD';
}

/**
 * Chuyển đơn hàng ĐÃ KHÓA DÒNG (FOR UPDATE) sang trạng thái 'Chờ xác nhận hủy' để Admin duyệt.
 * Luôn được gọi bên trong PDO Transaction đang mở khi canRequestCancelOrder($ord) == true.
 */
function requestCancelLockedOrder(PDO $conn, array $ord, string $reason): array
{
    $cleanReason = mb_substr(trim($reason), 0, 250, 'UTF-8');
    $conn->prepare("
        UPDATE orders
        SET prev_payment_status = ?,
            payment_status = 'Chờ xác nhận hủy',
            cancel_reason = ?,
            cancel_requested_at = NOW()
        WHERE order_id = ?
    ")->execute([$ord['payment_status'], $cleanReason, (int)$ord['order_id']]);

    $hasPaid = ((float)($ord['paid_amount'] ?? 0) > 0 || $ord['payment_status'] === 'Đã thanh toán');
    return ['has_paid' => $hasPaid, 'reason' => $cleanReason];
}

/**
 * Hủy đơn hàng ĐÃ ĐƯỢC KHÓA DÒNG (FOR UPDATE), hoàn tồn kho & tự ghi nhận chờ hoàn tiền nếu đã thanh toán.
 * Luôn được gọi bên trong PDO Transaction đang mở.
 */
function cancelLockedOrder(PDO $conn, array $ord): array
{
    $orderId   = (int)$ord['order_id'];
    $curStatus = (string)($ord['payment_status'] ?? '');
    if (in_array($curStatus, ['Đã hủy', 'Hoàn tất'], true)) {
        throw new Exception("Đơn #{$ord['order_code']} đã ở trạng thái kết thúc ('{$curStatus}'), không thể hủy lại.");
    }

    $paidBefore = (float)($ord['paid_amount'] ?? 0);
    $effectivePrevStatus = ($curStatus === 'Chờ xác nhận hủy')
        ? (string)($ord['prev_payment_status'] ?? '')
        : $curStatus;

    $refundAmount = $paidBefore;
    if ($paidBefore <= 0 && $effectivePrevStatus === 'Đã thanh toán') {
        $refundAmount = (float)($ord['final_amount'] ?? 0);
    }

    if ($refundAmount > 0) {
        $conn->prepare("UPDATE orders SET payment_status = 'Đã hủy', paid_amount = ?, overpaid_amount = ?, refund_status = 'CHO_HOAN_TIEN' WHERE order_id = ?")
             ->execute([$refundAmount, $refundAmount, $orderId]);
    } else {
        $conn->prepare("UPDATE orders SET payment_status = 'Đã hủy' WHERE order_id = ?")
             ->execute([$orderId]);
    }

    restoreOrderStock($conn, $orderId);
    return ['refund_amount' => $refundAmount];
}

/**
 * Nạp danh sách chi tiết sách (order_items) cho nhiều đơn bằng 1 câu SQL WHERE IN (tránh N+1 query).
 */
function fetchOrderItemsMap(PDO $conn, array $orders): array
{
    if (empty($orders)) {
        return [];
    }
    $ids          = array_map(fn($o) => (int)$o['order_id'], $orders);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt         = $conn->prepare("
        SELECT oi.*, b.title, b.image_url, b.author
        FROM order_items oi
        LEFT JOIN books b ON oi.book_id = b.book_id
        WHERE oi.order_id IN ({$placeholders})
        ORDER BY oi.item_id ASC
    ");
    $stmt->execute($ids);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['order_id']][] = $row;
    }
    return $map;
}

/**
 * Áp dụng số tiền vừa nhận vào 1 đơn hàng ĐÃ ĐƯỢC KHÓA DÒNG (FOR UPDATE).
 * Xử lý đầy đủ 5 nhánh nghiệp vụ:
 *  1) Đơn đã hủy nhưng khách vẫn chuyển -> đưa 100% vào CHO_HOAN_TIEN.
 *  2) Đơn đã thanh toán/đang giao/hoàn tất -> cộng phần chuyển thêm vào CHO_HOAN_TIEN.
 *  3) Lũy kế < cần thu -> 'Thanh toán thiếu' (mã QR tự cập nhật phần thiếu).
 *  4) Lũy kế == cần thu -> Khớp đủ 100% -> tự xác nhận 'Đã thanh toán'.
 *  5) Lũy kế > cần thu -> Tự xác nhận 'Đã thanh toán' + đưa phần dư vào CHO_HOAN_TIEN.
 */
function applyPaymentAmountToLockedOrder(PDO $conn, array $order, float $amount): array
{
    $orderId   = (int)$order['order_id'];
    $code      = $order['order_code'];
    $expected  = (float)$order['final_amount'];
    $prevPaid  = (float)($order['paid_amount'] ?? 0);
    $curStatus = $order['payment_status'];

    // Nhánh 1: Đơn đã hủy trước đó
    if ($curStatus === 'Đã hủy') {
        $newPaid = $prevPaid + $amount;
        $conn->prepare("UPDATE orders SET paid_amount = ?, overpaid_amount = ?, refund_status = 'CHO_HOAN_TIEN' WHERE order_id = ?")
             ->execute([$newPaid, $newPaid, $orderId]);
        return [
            'match_status'  => 'CHUYEN_SAU_HUY',
            'note'          => "Đơn #{$code} đã bị hủy trước đó; khách chuyển thêm " . formatVND($amount) . " → tổng " . formatVND($newPaid) . " đã đưa vào danh sách CHỜ HOÀN TIỀN.",
            'order_updated' => false,
            'paid_amount'   => $newPaid,
            'remaining'     => 0.0,
            'overpaid'      => $newPaid,
            'refund_status' => 'CHO_HOAN_TIEN',
        ];
    }

    // Nhánh 1b: Đơn đang chờ Admin xác nhận hủy (vẫn cộng dồn tránh mất tiền, cập nhật prev_payment_status)
    if ($curStatus === 'Chờ xác nhận hủy') {
        $newPaid          = $prevPaid + $amount;
        $nextPrevStatus   = ($newPaid >= $expected) ? 'Đã thanh toán' : 'Thanh toán thiếu';
        $surplus          = max(0.0, $newPaid - $expected);
        $nextRefundStatus = ($surplus > 0) ? 'CHO_HOAN_TIEN' : ($order['refund_status'] ?? 'NONE');
        $conn->prepare("UPDATE orders SET paid_amount = ?, prev_payment_status = ?, overpaid_amount = GREATEST(overpaid_amount, ?), refund_status = ? WHERE order_id = ?")
             ->execute([$newPaid, $nextPrevStatus, $surplus, $nextRefundStatus, $orderId]);
        return [
            'match_status'  => 'CHUYEN_KHI_CHO_HUY',
            'note'          => "Đơn #{$code} đang Chờ xác nhận hủy; khách chuyển thêm " . formatVND($amount)
                             . " → lũy kế " . formatVND($newPaid) . " / cần " . formatVND($expected)
                             . " (trạng thái dự phòng: {$nextPrevStatus}). Admin vui lòng kiểm tra trước khi duyệt/từ chối hủy.",
            'order_updated' => false,
            'paid_amount'   => $newPaid,
            'remaining'     => max(0.0, $expected - $newPaid),
            'overpaid'      => $surplus,
            'refund_status' => $nextRefundStatus,
        ];
    }

    // Nhánh 2: Đơn đã xác nhận thanh toán trước đó
    if (in_array($curStatus, ['Đã thanh toán', 'Đang giao', 'Hoàn tất'], true)) {
        $effectivePrev = max($prevPaid, $expected);
        $newPaid       = $effectivePrev + $amount;
        $surplus       = max(0.0, $newPaid - $expected);
        $conn->prepare("UPDATE orders SET paid_amount = ?, overpaid_amount = ?, refund_status = 'CHO_HOAN_TIEN' WHERE order_id = ?")
             ->execute([$newPaid, $surplus, $orderId]);
        return [
            'match_status'  => 'DA_THANH_TOAN_TRUOC',
            'note'          => "Đơn #{$code} đã ở trạng thái '{$curStatus}'; khách chuyển thêm " . formatVND($amount) . " → tổng tiền thừa cần hoàn: " . formatVND($surplus) . ".",
            'order_updated' => false,
            'paid_amount'   => $newPaid,
            'remaining'     => 0.0,
            'overpaid'      => $surplus,
            'refund_status' => 'CHO_HOAN_TIEN',
        ];
    }

    // Nhánh 3-5: Đơn đang chờ thanh toán / Thanh toán thiếu / COD -> cộng dồn lũy kế
    $newPaid = $prevPaid + $amount;

    if ($newPaid < $expected) {
        $remaining = $expected - $newPaid;
        $conn->prepare("UPDATE orders SET paid_amount = ?, payment_status = 'Thanh toán thiếu' WHERE order_id = ?")
             ->execute([$newPaid, $orderId]);
        $prefix = ($prevPaid > 0) ? "Nhận bổ sung " . formatVND($amount) . " — " : "";
        return [
            'match_status'  => 'THIEU_TIEN',
            'note'          => $prefix . "Lũy kế nhận " . formatVND($newPaid) . " / cần " . formatVND($expected)
                             . " (còn thiếu " . formatVND($remaining) . "). Mã QR bù đã tự cập nhật đúng phần thiếu.",
            'order_updated' => true,
            'paid_amount'   => $newPaid,
            'remaining'     => $remaining,
            'overpaid'      => 0.0,
            'refund_status' => $order['refund_status'] ?? 'NONE',
        ];
    }

    if ($newPaid > $expected) {
        $surplus = $newPaid - $expected;
        $conn->prepare("UPDATE orders SET paid_amount = ?, overpaid_amount = ?, refund_status = 'CHO_HOAN_TIEN', payment_status = 'Đã thanh toán' WHERE order_id = ?")
             ->execute([$newPaid, $surplus, $orderId]);
        return [
            'match_status'  => 'DU_TIEN',
            'note'          => "Đã tự động xác nhận Đã thanh toán đơn #{$code} (lũy kế nhận " . formatVND($newPaid) . " / cần " . formatVND($expected)
                             . "); khách chuyển thừa " . formatVND($surplus) . " — Đã chuyển sang danh sách CHỜ HOÀN TIỀN.",
            'order_updated' => true,
            'paid_amount'   => $newPaid,
            'remaining'     => 0.0,
            'overpaid'      => $surplus,
            'refund_status' => 'CHO_HOAN_TIEN',
        ];
    }

    // Khớp đủ 100% (thanh toán 1 lần hoặc chuyển bù đủ)
    $conn->prepare("UPDATE orders SET paid_amount = ?, overpaid_amount = 0, payment_status = 'Đã thanh toán' WHERE order_id = ?")
         ->execute([$newPaid, $orderId]);
    $note = ($prevPaid > 0)
        ? "Khách đã chuyển bù đủ 100% đơn #{$code} (lũy kế " . formatVND($newPaid) . " / " . formatVND($expected) . ") — Tự động xác nhận Đã thanh toán."
        : "Khớp chính xác mã đơn #{$code} và số tiền " . formatVND($expected) . ".";

    return [
        'match_status'  => 'KHOP_THANH_TOAN',
        'note'          => $note,
        'order_updated' => true,
        'paid_amount'   => $newPaid,
        'remaining'     => 0.0,
        'overpaid'      => 0.0,
        'refund_status' => $order['refund_status'] ?? 'NONE',
    ];
}

/**
 * Đối soát 1 giao dịch chuyển khoản vào tài khoản (Lũy đẳng theo UNIQUE gateway_tx_id — BR-07).
 * Quy trình 3 bước trong PDO Transaction:
 *   1) Kiểm tra trùng mã giao dịch ngân hàng (chống Webhook gửi lặp).
 *   2) Dùng Regex bóc mã DBTxxxxxx và khóa dòng đơn hàng FOR UPDATE để cộng dồn Thiếu/Đủ/Thừa.
 *   3) Ghi nhật ký bất biến vào sổ cái payment_transactions và COMMIT.
 */
function reconcileIncomingTransfer(PDO $conn, array $tx): array
{
    $gatewayTxId = trim((string)($tx['gateway_tx_id'] ?? ''));
    $gatewayName = strtoupper(trim((string)($tx['gateway_name'] ?? 'SELF_HOSTED')));
    $amount      = (float)($tx['transfer_amount'] ?? 0);
    $content     = trim((string)($tx['transfer_content'] ?? ''));
    $bankAccount = trim((string)($tx['bank_account'] ?? PAYMENT_ACCOUNT_NO));
    $txTime      = trim((string)($tx['transfer_time'] ?? date('Y-m-d H:i:s')));
    $rawPayload  = isset($tx['raw_payload']) ? (string)$tx['raw_payload'] : json_encode($tx, JSON_UNESCAPED_UNICODE);

    if ($gatewayTxId === '' || $amount <= 0) {
        return ['ok' => false, 'code' => 400, 'message' => 'Thiếu mã giao dịch ngân hàng (gateway_tx_id) hoặc số tiền không hợp lệ.'];
    }

    $ts            = strtotime($txTime);
    $formattedTime = $ts ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');

    $conn->beginTransaction();
    try {
        // Bước 1: Kiểm tra tính lũy đẳng (idempotency) — mỗi gateway_tx_id chỉ đối soát đúng 1 lần
        $dupStmt = $conn->prepare("SELECT tx_id, order_id, extracted_order_code FROM payment_transactions WHERE gateway_tx_id = ? LIMIT 1");
        $dupStmt->execute([$gatewayTxId]);
        if ($existing = $dupStmt->fetch()) {
            $conn->rollBack();
            return [
                'ok'           => true,
                'duplicate'    => true,
                'tx_id'        => (int)$existing['tx_id'],
                'order_code'   => $existing['extracted_order_code'],
                'match_status' => 'TRUNG_GIAO_DICH',
                'message'      => "Giao dịch {$gatewayTxId} đã được ghi nhận trước đó (bỏ qua xử lý trùng).",
            ];
        }

        // Bước 2: Bóc tách mã đơn DBT + 6 chữ số bằng Regex
        $extractedCode = null;
        if (preg_match('/\b(DBT\d{6})\b/i', $content, $m)) {
            $extractedCode = strtoupper($m[1]);
        }

        $orderId      = null;
        $matchStatus  = 'KHONG_KHOP_MA';
        $note         = 'Không tìm thấy mã đơn hàng hợp lệ (DBTxxxxxx) trong nội dung chuyển khoản.';
        $orderUpdated = false;
        $paidAmount   = 0.0;
        $remaining    = 0.0;
        $overpaid     = 0.0;
        $refundStatus = 'NONE';

        if ($extractedCode !== null) {
            $ordStmt = $conn->prepare("
                SELECT order_id, order_code, final_amount, paid_amount, overpaid_amount, refund_status, payment_status, prev_payment_status
                FROM orders
                WHERE order_code = ?
                FOR UPDATE
            ");
            $ordStmt->execute([$extractedCode]);
            $order = $ordStmt->fetch();

            if (!$order) {
                $matchStatus = 'KHONG_KHOP_MA';
                $note        = "Mã {$extractedCode} trong nội dung chuyển khoản không tồn tại trong bảng orders.";
            } else {
                $orderId      = (int)$order['order_id'];
                $applied      = applyPaymentAmountToLockedOrder($conn, $order, $amount);
                $matchStatus  = $applied['match_status'];
                $note         = $applied['note'];
                $orderUpdated = $applied['order_updated'];
                $paidAmount   = $applied['paid_amount'];
                $remaining    = $applied['remaining'];
                $overpaid     = $applied['overpaid'];
                $refundStatus = $applied['refund_status'];
            }
        }

        // Bước 3: Ghi sổ cái dòng tiền vào payment_transactions
        $ins = $conn->prepare("
            INSERT INTO payment_transactions
                (gateway_tx_id, gateway_name, order_id, extracted_order_code, transfer_amount, transfer_content, bank_account, transfer_time, match_status, note, raw_payload)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $gatewayTxId, $gatewayName, $orderId, $extractedCode, $amount,
            $content, $bankAccount, $formattedTime, $matchStatus, $note, $rawPayload,
        ]);
        $txId = (int)$conn->lastInsertId();

        $conn->commit();
        return [
            'ok'               => true,
            'duplicate'        => false,
            'tx_id'            => $txId,
            'order_id'         => $orderId,
            'order_code'       => $extractedCode,
            'order_updated'    => $orderUpdated,
            'match_status'     => $matchStatus,
            'paid_amount'      => $paidAmount,
            'remaining_amount' => $remaining,
            'overpaid_amount'  => $overpaid,
            'refund_status'    => $refundStatus,
            'message'          => $note,
        ];
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        return ['ok' => false, 'code' => 500, 'message' => 'Lỗi đối soát giao dịch: ' . $e->getMessage()];
    }
}
