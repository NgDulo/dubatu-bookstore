<?php
// =============================================================================
// File: admin/actions.php
// Vai trò: Bộ điều phối các thao tác POST trong Cổng quản trị.
//          Gồm 14 thao tác quản trị (4 nhóm: Đơn hàng, Kho sách, Khuyến mãi, Đối soát & Hoàn tiền).
// Ánh xạ báo cáo: FR-09 (Quản trị đơn/sách/voucher), FR-10 (Đối soát & Hoàn tiền),
//                 BR-06 (Hoàn tồn kho & khóa trạng thái chốt), BR-07 (Lũy đẳng).
// =============================================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return;
}

if (!verifyCsrfToken()) {
    $err = 'Phiên làm việc đã hết hạn. Vui lòng tải lại trang.';
    return;
}

$formType = $_POST['form_type'] ?? '';

// -----------------------------------------------------------------------------
// BỘ ĐIỀU PHỐI CHÍNH (đọc nhanh toàn bộ 14 hành động theo 4 nhóm nghiệp vụ)
// -----------------------------------------------------------------------------
try {
    switch ($formType) {
        // Nhóm 1: Quản lý Đơn hàng & Duyệt hủy bán tự động
        case 'update_order':
            $activeTab = 'orders';
            $msg = adminUpdateOrderStatus($conn, $_POST);
            break;
        case 'approve_cancel':
            $activeTab = 'orders';
            $msg = adminApproveCancelOrder($conn, $_POST);
            break;
        case 'reject_cancel':
            $activeTab = 'orders';
            $msg = adminRejectCancelOrder($conn, $_POST);
            break;

        // Nhóm 2: Quản lý Kho sách
        case 'add_book':
            $activeTab = 'books';
            $msg = adminSaveBook($conn, $_POST, false);
            break;
        case 'edit_book':
            $activeTab = 'books';
            $msg = adminSaveBook($conn, $_POST, true);
            break;
        case 'delete_book':
            $activeTab = 'books';
            $msg = adminDeleteBook($conn, $_POST);
            break;

        // Nhóm 3: Quản lý Mã giảm giá
        case 'add_promo':
            $activeTab = 'promos';
            $msg = adminAddPromo($conn, $_POST);
            break;
        case 'toggle_promo':
            $activeTab = 'promos';
            $msg = adminTogglePromo($conn, $_POST);
            break;
        case 'delete_promo':
            $activeTab = 'promos';
            $msg = adminDeletePromo($conn, $_POST);
            break;

        // Nhóm 4: Đối soát dòng tiền & Hoàn tiền thừa
        case 'simulate_webhook':
            $activeTab = 'reconcile';
            $msg = adminSimulateWebhook($conn, $_POST);
            break;
        case 'import_statement':
            $activeTab = 'reconcile';
            $msg = adminImportStatement($conn, $_POST);
            break;
        case 'pull_bank_sync':
            $activeTab = 'reconcile';
            $msg = adminPullBankSync($conn);
            break;
        case 'manual_reconcile_tx':
            $activeTab = 'reconcile';
            $msg = adminManualReconcileTx($conn, $_POST);
            break;
        case 'confirm_refund':
            $activeTab = 'reconcile';
            $msg = adminConfirmRefund($conn, $_POST);
            break;
    }
} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $err = $e->getMessage();
}

// =============================================================================
// CÁC HÀM DÙNG CHUNG & XỬ LÝ THEO NHÓM NGHIỆP VỤ
// =============================================================================

/**
 * Khóa dòng 1 đơn hàng bằng SELECT ... FOR UPDATE (phải gọi trong Transaction đang mở).
 */
function adminLockOrderForUpdate(PDO $conn, int $oid): array
{
    $stmt = $conn->prepare('
        SELECT order_id, order_code, final_amount, paid_amount, payment_method, payment_status, prev_payment_status
        FROM orders
        WHERE order_id = ?
        FOR UPDATE
    ');
    $stmt->execute([$oid]);
    $ord = $stmt->fetch();
    if (!$ord) {
        throw new Exception('Không tìm thấy đơn hàng.');
    }
    return $ord;
}

/**
 * Kiểm tra giá bán hợp lệ và chuẩn hóa 13 trường dữ liệu sách dùng chung cho thêm/sửa.
 */
function adminParseBookFormData(array $post): array
{
    $price         = max(0, floatval($post['price'] ?? 0));
    $discountPrice = max(0, floatval($post['discount_price'] ?? 0));
    if ($discountPrice > $price && $price > 0) {
        throw new Exception('Giá bán không được lớn hơn giá bìa.');
    }
    return [
        intval($post['category_id']),
        trim($post['isbn']),
        trim($post['title']),
        trim($post['author']),
        trim($post['publisher']),
        max(1900, intval($post['publish_year'] ?: date('Y'))),
        $price,
        $discountPrice,
        max(0, intval($post['stock'])),
        trim($post['image_url']) ?: 'https://images.unsplash.com/photo-1544947950-fa07a98d237f?auto=format&fit=crop&w=600&q=80',
        trim($post['description']),
        trim($post['cover_type'] ?: 'Bìa Mềm'),
        max(1, intval($post['page_count'] ?: 300)),
    ];
}

// --- NHÓM 1: ĐƠN HÀNG ---

function adminUpdateOrderStatus(PDO $conn, array $post): string
{
    $oid       = intval($post['order_id'] ?? 0);
    $newStatus = trim($post['payment_status'] ?? '');
    $allowed   = ['Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu', 'Đã thanh toán', 'Thanh toán COD', 'Chờ xác nhận hủy', 'Đang giao', 'Hoàn tất', 'Đã hủy'];

    if (!in_array($newStatus, $allowed, true)) {
        throw new Exception('Trạng thái đơn hàng không hợp lệ.');
    }

    $conn->beginTransaction();
    $ord       = adminLockOrderForUpdate($conn, $oid);
    $oldStatus = $ord['payment_status'];

    if ($oldStatus === $newStatus) {
        $conn->rollBack();
        return "Đơn #{$ord['order_code']} đã ở trạng thái '{$newStatus}'.";
    }
    if (in_array($oldStatus, ['Đã hủy', 'Hoàn tất'], true)) {
        // Khóa trạng thái kết thúc (BR-06): tránh hoàn tồn kho lặp 2 lần
        throw new Exception("Đơn #{$ord['order_code']} đã ở trạng thái kết thúc ('{$oldStatus}'), không thể thay đổi ngược lại.");
    }

    if ($newStatus === 'Đã hủy') {
        $cancelRes = cancelLockedOrder($conn, $ord);
        $refundAmt = $cancelRes['refund_amount'];
        $conn->commit();
        return "Đã cập nhật đơn #{$ord['order_code']} sang 'Đã hủy' và tự động hoàn lại tồn kho"
            . ($refundAmt > 0 ? ' (ghi nhận chờ hoàn ' . formatVND($refundAmt) . ' khách đã chuyển).' : '.');
    }

    if ($newStatus === 'Chờ xác nhận hủy') {
        $conn->prepare("UPDATE orders SET prev_payment_status = ?, payment_status = 'Chờ xác nhận hủy', cancel_requested_at = NOW() WHERE order_id = ?")
             ->execute([$oldStatus, $oid]);
        $conn->commit();
        return "Đã chuyển đơn #{$ord['order_code']} sang 'Chờ xác nhận hủy'.";
    }

    if ($oldStatus === 'Chờ xác nhận hủy') {
        $conn->prepare('UPDATE orders SET payment_status = ?, prev_payment_status = NULL, cancel_requested_at = NULL WHERE order_id = ?')
             ->execute([$newStatus, $oid]);
    } else {
        $conn->prepare('UPDATE orders SET payment_status = ? WHERE order_id = ?')
             ->execute([$newStatus, $oid]);
    }
    $conn->commit();
    return "Đã cập nhật đơn #{$ord['order_code']} sang '{$newStatus}'.";
}

function adminApproveCancelOrder(PDO $conn, array $post): string
{
    $oid = intval($post['order_id'] ?? 0);
    $conn->beginTransaction();
    $ord = adminLockOrderForUpdate($conn, $oid);
    if ($ord['payment_status'] !== 'Chờ xác nhận hủy') {
        throw new Exception("Đơn #{$ord['order_code']} không ở trạng thái 'Chờ xác nhận hủy'.");
    }

    $cancelRes = cancelLockedOrder($conn, $ord);
    $refundAmt = $cancelRes['refund_amount'];
    $conn->commit();
    return "Đã duyệt hủy đơn #{$ord['order_code']} và hoàn lại tồn kho"
        . ($refundAmt > 0 ? ' (đã chuyển ' . formatVND($refundAmt) . ' vào danh sách Chờ hoàn tiền ở tab Đối soát & Hoàn tiền).' : '.');
}

function adminRejectCancelOrder(PDO $conn, array $post): string
{
    $oid = intval($post['order_id'] ?? 0);
    $conn->beginTransaction();
    $ord = adminLockOrderForUpdate($conn, $oid);
    if ($ord['payment_status'] !== 'Chờ xác nhận hủy') {
        throw new Exception("Đơn #{$ord['order_code']} không ở trạng thái 'Chờ xác nhận hủy'.");
    }

    $restoreStatus = resolveOrderStatusBeforeCancel($ord);
    $conn->prepare("UPDATE orders SET payment_status = ?, prev_payment_status = NULL, cancel_reason = '', cancel_requested_at = NULL WHERE order_id = ?")
         ->execute([$restoreStatus, $oid]);
    $conn->commit();
    return "Đã từ chối yêu cầu hủy đơn #{$ord['order_code']} và khôi phục về trạng thái '{$restoreStatus}'.";
}

// --- NHÓM 2: KHO SÁCH ---

function adminSaveBook(PDO $conn, array $post, bool $isEdit): string
{
    $params = adminParseBookFormData($post);
    if (!$isEdit) {
        $stmt = $conn->prepare('
            INSERT INTO books (category_id, isbn, title, author, publisher, publish_year, price, discount_price, stock, image_url, description, cover_type, page_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute($params);
        return 'Đã thêm sản phẩm "' . trim($post['title']) . '" vào kho sách.';
    }

    $bookId   = intval($post['book_id'] ?? 0);
    $params[] = $bookId;
    $stmt = $conn->prepare('
        UPDATE books
        SET category_id = ?, isbn = ?, title = ?, author = ?, publisher = ?, publish_year = ?,
            price = ?, discount_price = ?, stock = ?, image_url = ?, description = ?, cover_type = ?, page_count = ?
        WHERE book_id = ?
    ');
    $stmt->execute($params);
    return "Đã cập nhật thông tin sản phẩm #{$bookId}.";
}

function adminDeleteBook(PDO $conn, array $post): string
{
    $bookId  = intval($post['book_id'] ?? 0);
    $refStmt = $conn->prepare('SELECT COUNT(*) FROM order_items WHERE book_id = ?');
    $refStmt->execute([$bookId]);
    if ((int)$refStmt->fetchColumn() > 0) {
        throw new Exception("Không thể xóa sản phẩm #{$bookId} vì đã phát sinh lịch sử đơn hàng. Bạn có thể chỉnh tồn kho về 0 để ngừng bán.");
    }
    $conn->prepare('DELETE FROM user_cart WHERE book_id = ?')->execute([$bookId]);
    $conn->prepare('DELETE FROM books WHERE book_id = ?')->execute([$bookId]);
    return "Đã xóa sản phẩm #{$bookId} khỏi danh mục.";
}

// --- NHÓM 3: MÃ GIẢM GIÁ ---

function adminAddPromo(PDO $conn, array $post): string
{
    $code = strtoupper(trim($post['promo_code'] ?? ''));
    if ($code === '') {
        throw new Exception('Mã khuyến mãi không được để trống.');
    }
    $dup = $conn->prepare('SELECT 1 FROM promotions WHERE promo_code = ? LIMIT 1');
    $dup->execute([$code]);
    if ($dup->fetch()) {
        throw new Exception("Mã giảm giá '{$code}' đã tồn tại.");
    }
    $stmt = $conn->prepare('
        INSERT INTO promotions (promo_code, title, description, discount_percent, max_discount, min_order_value, end_date, is_active, first_order_only)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)
    ');
    $stmt->execute([
        $code,
        trim($post['title']),
        trim($post['description']),
        max(1, min(100, intval($post['discount_percent']))),
        max(0, floatval($post['max_discount'])),
        max(0, floatval($post['min_order_value'])),
        $post['end_date'],
        isset($post['first_order_only']) ? 1 : 0,
    ]);
    return "Đã tạo mã giảm giá {$code} thành công.";
}

function adminTogglePromo(PDO $conn, array $post): string
{
    $pid = intval($post['promo_id'] ?? 0);
    $conn->prepare('UPDATE promotions SET is_active = IF(is_active = 1, 0, 1) WHERE promo_id = ?')->execute([$pid]);
    return "Đã đổi trạng thái hoạt động của mã giảm giá #{$pid}.";
}

function adminDeletePromo(PDO $conn, array $post): string
{
    $pid = intval($post['promo_id'] ?? 0);
    $conn->prepare('DELETE FROM promotions WHERE promo_id = ?')->execute([$pid]);
    return "Đã xóa mã giảm giá #{$pid}.";
}

// --- NHÓM 4: ĐỐI SOÁT DÒNG TIỀN & HOÀN TIỀN ---

function adminSimulateWebhook(PDO $conn, array $post): string
{
    $txCode    = trim($post['gateway_tx_id'] ?? '') ?: ('TX' . date('YmdHis') . random_int(100, 999));
    $txAmount  = (float)($post['transfer_amount'] ?? 0);
    $txContent = trim($post['transfer_content'] ?? '');
    $res = reconcileIncomingTransfer($conn, [
        'gateway_tx_id'    => $txCode,
        'gateway_name'     => 'SELF_HOSTED_TEST',
        'transfer_amount'  => $txAmount,
        'transfer_content' => $txContent,
        'bank_account'     => PAYMENT_ACCOUNT_NO,
        'transfer_time'    => date('Y-m-d H:i:s'),
    ]);
    if (empty($res['ok'])) {
        throw new Exception($res['message'] ?? 'Không thể xử lý giao dịch đối soát.');
    }
    return "[{$res['match_status']}] {$res['message']} (Mã GD: {$txCode})";
}

function adminImportStatement(PDO $conn, array $post): string
{
    $rawText = trim($post['statement_text'] ?? '');
    if ($rawText === '') {
        throw new Exception('Vui lòng dán nội dung tin nhắn biến động ngân hàng hoặc dữ liệu sao kê CSV/JSON.');
    }
    $txs = BankSync::parseStatementData($rawText, 'BANK_STATEMENT');
    if (empty($txs)) {
        $parsedMsg = BankSync::parseRawBankNotification($rawText);
        if ($parsedMsg !== null) {
            $txs = [$parsedMsg];
        }
    }
    if (empty($txs)) {
        throw new Exception("Không nhận diện được giao dịch tiền vào hợp lệ (hỗ trợ CSV: ma_gd,thoi_gian,so_tien,noi_dung; JSON; hoặc tin nhắn ngân hàng có '+số_tiền VND').");
    }
    $summary = BankSync::reconcileBatch($conn, $txs);
    return "Đã đối soát tự động {$summary['total']} giao dịch: Khớp đủ ({$summary['matched']}), Chuyển thiếu ({$summary['partial']}), Chuyển thừa ({$summary['overpaid']}), Sai mã ({$summary['unmatched']}), Trùng ({$summary['duplicate']}).";
}

function adminPullBankSync(PDO $conn): string
{
    $syncRes = BankSync::pullFromBankApi($conn, BANK_SYNC_API_URL, BANK_SYNC_API_TOKEN);
    if (empty($syncRes['ok'])) {
        throw new Exception($syncRes['message'] ?? 'Không thể đồng bộ từ Bank Open API.');
    }
    return "Pull Sync Bank API thành công ({$syncRes['total']} GD): Khớp đủ ({$syncRes['matched']}), Thiếu ({$syncRes['partial']}), Thừa ({$syncRes['overpaid']}), Trùng ({$syncRes['duplicate']}).";
}

function adminManualReconcileTx(PDO $conn, array $post): string
{
    $txId       = intval($post['tx_id'] ?? 0);
    $targetCode = strtoupper(trim($post['target_order_code'] ?? ''));

    $conn->beginTransaction();
    $txStmt = $conn->prepare('SELECT * FROM payment_transactions WHERE tx_id = ? FOR UPDATE');
    $txStmt->execute([$txId]);
    $txRow = $txStmt->fetch();
    if (!$txRow) {
        throw new Exception("Không tìm thấy giao dịch #{$txId}.");
    }
    if ($txRow['match_status'] !== 'KHONG_KHOP_MA') {
        throw new Exception("Giao dịch #{$txId} đã được gán vào đơn hàng trước đó.");
    }

    $ordStmt = $conn->prepare('
        SELECT order_id, order_code, final_amount, paid_amount, overpaid_amount, refund_status, payment_status, prev_payment_status
        FROM orders
        WHERE order_code = ?
        FOR UPDATE
    ');
    $ordStmt->execute([$targetCode]);
    $ordRow = $ordStmt->fetch();
    if (!$ordRow) {
        throw new Exception("Không tìm thấy mã đơn hàng {$targetCode}.");
    }

    $applied = applyPaymentAmountToLockedOrder($conn, $ordRow, (float)$txRow['transfer_amount']);
    $newNote = "Admin khớp thủ công vào #{$ordRow['order_code']}: " . $applied['note'];
    $conn->prepare('UPDATE payment_transactions SET order_id = ?, extracted_order_code = ?, match_status = ?, note = ? WHERE tx_id = ?')
         ->execute([$ordRow['order_id'], $ordRow['order_code'], $applied['match_status'], $newNote, $txId]);
    $conn->commit();
    return "[{$applied['match_status']}] {$newNote}";
}

function adminConfirmRefund(PDO $conn, array $post): string
{
    $oid        = intval($post['order_id'] ?? 0);
    $refundNote = trim($post['refund_note'] ?? '') ?: ('Đã hoàn trả qua ngân hàng lúc ' . date('d/m/Y H:i'));

    $conn->beginTransaction();
    $oStmt = $conn->prepare('SELECT order_id, order_code, overpaid_amount, refund_status FROM orders WHERE order_id = ? FOR UPDATE');
    $oStmt->execute([$oid]);
    $oRow = $oStmt->fetch();
    if (!$oRow || (float)$oRow['overpaid_amount'] <= 0) {
        throw new Exception('Không tìm thấy khoản tiền thừa cần hoàn cho đơn này.');
    }
    if ($oRow['refund_status'] === 'DA_HOAN_TIEN') {
        throw new Exception("Đơn #{$oRow['order_code']} đã được xác nhận hoàn tiền trước đó.");
    }
    $conn->prepare("UPDATE orders SET refund_status = 'DA_HOAN_TIEN', refund_note = ? WHERE order_id = ?")
         ->execute([$refundNote, $oid]);
    $conn->commit();
    return 'Đã xác nhận hoàn trả ' . formatVND($oRow['overpaid_amount']) . " cho đơn #{$oRow['order_code']} ({$refundNote}).";
}
