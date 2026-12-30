<?php
// =============================================================================
// File: admin/actions.php
// Vai trò: Xử lý toàn bộ các thao tác POST trong Cổng quản trị (12 nhánh hành động).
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

try {
    // -------------------------------------------------------------------------
    // 1. CẬP NHẬT TRẠNG THÁI ĐƠN HÀNG (HOÀN KHO BR-06 + GHI NHẬN HOÀN TIỀN NẾU ĐÃ TT 1 PHẦN)
    // -------------------------------------------------------------------------
    if ($formType === 'update_order') {
        $activeTab = 'orders';
        $oid       = intval($_POST['order_id'] ?? 0);
        $newStatus = trim($_POST['payment_status'] ?? '');
        $allowed   = ['Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu', 'Đã thanh toán', 'Thanh toán COD', 'Chờ xác nhận hủy', 'Đang giao', 'Hoàn tất', 'Đã hủy'];

        if (!in_array($newStatus, $allowed, true)) {
            throw new Exception('Trạng thái đơn hàng không hợp lệ.');
        }

        $conn->beginTransaction();
        $lockOrd = $conn->prepare('SELECT order_id, order_code, final_amount, paid_amount, payment_method, payment_status, prev_payment_status FROM orders WHERE order_id = ? FOR UPDATE');
        $lockOrd->execute([$oid]);
        $ord = $lockOrd->fetch();

        if (!$ord) {
            throw new Exception('Không tìm thấy đơn hàng.');
        }
        $oldStatus = $ord['payment_status'];

        if ($oldStatus === $newStatus) {
            $conn->rollBack();
            $msg = "Đơn #{$ord['order_code']} đã ở trạng thái '{$newStatus}'.";
        } elseif (in_array($oldStatus, ['Đã hủy', 'Hoàn tất'], true)) {
            // Khóa trạng thái kết thúc (BR-06): tránh hoàn tồn kho lặp 2 lần
            throw new Exception("Đơn #{$ord['order_code']} đã ở trạng thái kết thúc ('{$oldStatus}'), không thể thay đổi ngược lại.");
        } else {
            if ($newStatus === 'Đã hủy') {
                $cancelRes  = cancelLockedOrder($conn, $ord);
                $refundAmt  = $cancelRes['refund_amount'];
                $conn->commit();
                $msg = "Đã cập nhật đơn #{$ord['order_code']} sang 'Đã hủy' và tự động hoàn lại tồn kho"
                    . ($refundAmt > 0 ? ' (ghi nhận chờ hoàn ' . formatVND($refundAmt) . ' khách đã chuyển).' : '.');
            } elseif ($newStatus === 'Chờ xác nhận hủy') {
                $conn->prepare("UPDATE orders SET prev_payment_status = ?, payment_status = 'Chờ xác nhận hủy', cancel_requested_at = NOW() WHERE order_id = ?")
                     ->execute([$oldStatus, $oid]);
                $conn->commit();
                $msg = "Đã chuyển đơn #{$ord['order_code']} sang 'Chờ xác nhận hủy'.";
            } else {
                if ($oldStatus === 'Chờ xác nhận hủy') {
                    $conn->prepare('UPDATE orders SET payment_status = ?, prev_payment_status = NULL, cancel_requested_at = NULL WHERE order_id = ?')
                         ->execute([$newStatus, $oid]);
                } else {
                    $conn->prepare('UPDATE orders SET payment_status = ? WHERE order_id = ?')->execute([$newStatus, $oid]);
                }
                $conn->commit();
                $msg = "Đã cập nhật đơn #{$ord['order_code']} sang '{$newStatus}'.";
            }
        }
    }

    // -------------------------------------------------------------------------
    // 1b. DUYỆT YÊU CẦU HỦY ĐƠN TỪ KHÁCH HÀNG (HOÀN KHO + ĐƯA VÀO HOÀN TIỀN NẾU ĐÃ TRẢ)
    // -------------------------------------------------------------------------
    elseif ($formType === 'approve_cancel') {
        $activeTab = 'orders';
        $oid       = intval($_POST['order_id'] ?? 0);

        $conn->beginTransaction();
        $lockOrd = $conn->prepare('SELECT order_id, order_code, final_amount, paid_amount, payment_method, payment_status, prev_payment_status FROM orders WHERE order_id = ? FOR UPDATE');
        $lockOrd->execute([$oid]);
        $ord = $lockOrd->fetch();

        if (!$ord) {
            throw new Exception('Không tìm thấy đơn hàng.');
        }
        if ($ord['payment_status'] !== 'Chờ xác nhận hủy') {
            throw new Exception("Đơn #{$ord['order_code']} không ở trạng thái 'Chờ xác nhận hủy'.");
        }

        $cancelRes = cancelLockedOrder($conn, $ord);
        $refundAmt = $cancelRes['refund_amount'];
        $conn->commit();
        $msg = "Đã duyệt hủy đơn #{$ord['order_code']} và hoàn lại tồn kho"
            . ($refundAmt > 0 ? ' (đã chuyển ' . formatVND($refundAmt) . ' vào danh sách Chờ hoàn tiền ở tab Đối soát & Hoàn tiền).' : '.');
    }

    // -------------------------------------------------------------------------
    // 1c. TỪ CHỐI YÊU CẦU HỦY ĐƠN & KHÔI PHỤC TRẠNG THÁI TRƯỚC ĐÓ
    // -------------------------------------------------------------------------
    elseif ($formType === 'reject_cancel') {
        $activeTab = 'orders';
        $oid       = intval($_POST['order_id'] ?? 0);

        $conn->beginTransaction();
        $lockOrd = $conn->prepare('SELECT order_id, order_code, final_amount, paid_amount, payment_method, payment_status, prev_payment_status FROM orders WHERE order_id = ? FOR UPDATE');
        $lockOrd->execute([$oid]);
        $ord = $lockOrd->fetch();

        if (!$ord) {
            throw new Exception('Không tìm thấy đơn hàng.');
        }
        if ($ord['payment_status'] !== 'Chờ xác nhận hủy') {
            throw new Exception("Đơn #{$ord['order_code']} không ở trạng thái 'Chờ xác nhận hủy'.");
        }

        $restoreStatus = resolveOrderStatusBeforeCancel($ord);
        $conn->prepare("UPDATE orders SET payment_status = ?, prev_payment_status = NULL, cancel_reason = '', cancel_requested_at = NULL WHERE order_id = ?")
             ->execute([$restoreStatus, $oid]);
        $conn->commit();
        $msg = "Đã từ chối yêu cầu hủy đơn #{$ord['order_code']} và khôi phục về trạng thái '{$restoreStatus}'.";
    }

    // -------------------------------------------------------------------------
    // 2. THÊM SÁCH MỚI
    // -------------------------------------------------------------------------
    elseif ($formType === 'add_book') {
        $activeTab     = 'books';
        $price         = max(0, floatval($_POST['price'] ?? 0));
        $discountPrice = max(0, floatval($_POST['discount_price'] ?? 0));
        if ($discountPrice > $price && $price > 0) {
            throw new Exception('Giá bán không được lớn hơn giá bìa.');
        }
        $stmt = $conn->prepare('
            INSERT INTO books (category_id, isbn, title, author, publisher, publish_year, price, discount_price, stock, image_url, description, cover_type, page_count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            intval($_POST['category_id']),
            trim($_POST['isbn']),
            trim($_POST['title']),
            trim($_POST['author']),
            trim($_POST['publisher']),
            max(1900, intval($_POST['publish_year'] ?: date('Y'))),
            $price,
            $discountPrice,
            max(0, intval($_POST['stock'])),
            trim($_POST['image_url']) ?: 'https://images.unsplash.com/photo-1544947950-fa07a98d237f?auto=format&fit=crop&w=600&q=80',
            trim($_POST['description']),
            trim($_POST['cover_type'] ?: 'Bìa Mềm'),
            max(1, intval($_POST['page_count'] ?: 300)),
        ]);
        $msg = 'Đã thêm sản phẩm "' . trim($_POST['title']) . '" vào kho sách.';
    }

    // -------------------------------------------------------------------------
    // 3. CẬP NHẬT THÔNG TIN SÁCH
    // -------------------------------------------------------------------------
    elseif ($formType === 'edit_book') {
        $activeTab     = 'books';
        $bookId        = intval($_POST['book_id'] ?? 0);
        $price         = max(0, floatval($_POST['price'] ?? 0));
        $discountPrice = max(0, floatval($_POST['discount_price'] ?? 0));
        if ($discountPrice > $price && $price > 0) {
            throw new Exception('Giá bán không được lớn hơn giá bìa.');
        }
        $stmt = $conn->prepare('
            UPDATE books
            SET category_id = ?, isbn = ?, title = ?, author = ?, publisher = ?, publish_year = ?,
                price = ?, discount_price = ?, stock = ?, image_url = ?, description = ?, cover_type = ?, page_count = ?
            WHERE book_id = ?
        ');
        $stmt->execute([
            intval($_POST['category_id']),
            trim($_POST['isbn']),
            trim($_POST['title']),
            trim($_POST['author']),
            trim($_POST['publisher']),
            max(1900, intval($_POST['publish_year'] ?: date('Y'))),
            $price,
            $discountPrice,
            max(0, intval($_POST['stock'])),
            trim($_POST['image_url']) ?: 'https://images.unsplash.com/photo-1544947950-fa07a98d237f?auto=format&fit=crop&w=600&q=80',
            trim($_POST['description']),
            trim($_POST['cover_type'] ?: 'Bìa Mềm'),
            max(1, intval($_POST['page_count'] ?: 300)),
            $bookId,
        ]);
        $msg = "Đã cập nhật thông tin sản phẩm #{$bookId}.";
    }

    // -------------------------------------------------------------------------
    // 4. XÓA SÁCH (CHẶN XÓA NẾU ĐÃ PHÁT SINH ĐƠN HÀNG)
    // -------------------------------------------------------------------------
    elseif ($formType === 'delete_book') {
        $activeTab = 'books';
        $bookId    = intval($_POST['book_id'] ?? 0);
        $refStmt   = $conn->prepare('SELECT COUNT(*) FROM order_items WHERE book_id = ?');
        $refStmt->execute([$bookId]);
        if ((int)$refStmt->fetchColumn() > 0) {
            throw new Exception("Không thể xóa sản phẩm #{$bookId} vì đã phát sinh lịch sử đơn hàng. Bạn có thể chỉnh tồn kho về 0 để ngừng bán.");
        }
        $conn->prepare('DELETE FROM user_cart WHERE book_id = ?')->execute([$bookId]);
        $conn->prepare('DELETE FROM books WHERE book_id = ?')->execute([$bookId]);
        $msg = "Đã xóa sản phẩm #{$bookId} khỏi danh mục.";
    }

    // -------------------------------------------------------------------------
    // 5. TẠO MÃ GIẢM GIÁ MỚI (BR-02, BR-03)
    // -------------------------------------------------------------------------
    elseif ($formType === 'add_promo') {
        $activeTab = 'promos';
        $code      = strtoupper(trim($_POST['promo_code'] ?? ''));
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
            trim($_POST['title']),
            trim($_POST['description']),
            max(1, min(100, intval($_POST['discount_percent']))),
            max(0, floatval($_POST['max_discount'])),
            max(0, floatval($_POST['min_order_value'])),
            $_POST['end_date'],
            isset($_POST['first_order_only']) ? 1 : 0,
        ]);
        $msg = "Đã tạo mã giảm giá {$code} thành công.";
    }

    // -------------------------------------------------------------------------
    // 6. BẬT / TẮT MÃ GIẢM GIÁ
    // -------------------------------------------------------------------------
    elseif ($formType === 'toggle_promo') {
        $activeTab = 'promos';
        $pid       = intval($_POST['promo_id'] ?? 0);
        $conn->prepare('UPDATE promotions SET is_active = IF(is_active = 1, 0, 1) WHERE promo_id = ?')->execute([$pid]);
        $msg = "Đã đổi trạng thái hoạt động của mã giảm giá #{$pid}.";
    }

    // -------------------------------------------------------------------------
    // 7. XÓA MÃ GIẢM GIÁ
    // -------------------------------------------------------------------------
    elseif ($formType === 'delete_promo') {
        $activeTab = 'promos';
        $pid       = intval($_POST['promo_id'] ?? 0);
        $conn->prepare('DELETE FROM promotions WHERE promo_id = ?')->execute([$pid]);
        $msg = "Đã xóa mã giảm giá #{$pid}.";
    }

    // -------------------------------------------------------------------------
    // 8. KIỂM THỬ / MÔ PHỎNG ĐỐI SOÁT DÒNG TIỀN (ĐỦ / THIẾU / BÙ / THỪA)
    // -------------------------------------------------------------------------
    elseif ($formType === 'simulate_webhook') {
        $activeTab = 'reconcile';
        $txCode    = trim($_POST['gateway_tx_id'] ?? '') ?: ('TX' . date('YmdHis') . random_int(100, 999));
        $txAmount  = (float)($_POST['transfer_amount'] ?? 0);
        $txContent = trim($_POST['transfer_content'] ?? '');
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
        $msg = "[{$res['match_status']}] {$res['message']} (Mã GD: {$txCode})";
    }

    // -------------------------------------------------------------------------
    // 9. NHẬP & ĐỐI SOÁT HÀNG LOẠT SAO KÊ CSV/JSON HOẶC TIN NHẮN BIẾN ĐỘNG
    // -------------------------------------------------------------------------
    elseif ($formType === 'import_statement') {
        $activeTab = 'reconcile';
        $rawText   = trim($_POST['statement_text'] ?? '');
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
        $msg = "Đã đối soát tự động {$summary['total']} giao dịch: Khớp đủ ({$summary['matched']}), Chuyển thiếu ({$summary['partial']}), Chuyển thừa ({$summary['overpaid']}), Sai mã ({$summary['unmatched']}), Trùng ({$summary['duplicate']}).";
    }

    // -------------------------------------------------------------------------
    // 10. KÍCH HOẠT ĐỒNG BỘ PULL SYNC TỪ BANK OPEN API CHÍNH CHỦ
    // -------------------------------------------------------------------------
    elseif ($formType === 'pull_bank_sync') {
        $activeTab = 'reconcile';
        $syncRes   = BankSync::pullFromBankApi($conn, BANK_SYNC_API_URL, BANK_SYNC_API_TOKEN);
        if (empty($syncRes['ok'])) {
            throw new Exception($syncRes['message'] ?? 'Không thể đồng bộ từ Bank Open API.');
        }
        $msg = "Pull Sync Bank API thành công ({$syncRes['total']} GD): Khớp đủ ({$syncRes['matched']}), Thiếu ({$syncRes['partial']}), Thừa ({$syncRes['overpaid']}), Trùng ({$syncRes['duplicate']}).";
    }

    // -------------------------------------------------------------------------
    // 11. ĐỐI SOÁT THỦ CÔNG GIAO DỊCH SAI MÃ (DÙNG CHUNG HÀM CỘNG DỒN)
    // -------------------------------------------------------------------------
    elseif ($formType === 'manual_reconcile_tx') {
        $activeTab  = 'reconcile';
        $txId       = intval($_POST['tx_id'] ?? 0);
        $targetCode = strtoupper(trim($_POST['target_order_code'] ?? ''));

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
        $ordStmt = $conn->prepare('SELECT order_id, order_code, final_amount, paid_amount, overpaid_amount, refund_status, payment_status, prev_payment_status FROM orders WHERE order_code = ? FOR UPDATE');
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
        $msg = "[{$applied['match_status']}] {$newNote}";
    }

    // -------------------------------------------------------------------------
    // 12. XÁC NHẬN ĐÃ HOÀN TIỀN THỪA / TIỀN ĐƠN HỦY CHO KHÁCH HÀNG
    // -------------------------------------------------------------------------
    elseif ($formType === 'confirm_refund') {
        $activeTab  = 'reconcile';
        $oid        = intval($_POST['order_id'] ?? 0);
        $refundNote = trim($_POST['refund_note'] ?? '');
        if ($refundNote === '') {
            $refundNote = 'Đã hoàn trả qua ngân hàng lúc ' . date('d/m/Y H:i');
        }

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
        $msg = 'Đã xác nhận hoàn trả ' . formatVND($oRow['overpaid_amount']) . " cho đơn #{$oRow['order_code']} ({$refundNote}).";
    }
} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $err = $e->getMessage();
}
