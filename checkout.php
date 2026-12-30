<?php
// =============================================================================
// File: checkout.php
// Vai trò: Xác nhận giao hàng, Đặt hàng nguyên tử ACID & Thanh toán QR / COD.
// Luồng 6 bước khi bấm "Xác nhận đặt hàng":
//   1) Tiền kiểm tra CSRF, SĐT regex, phương thức & có món đang tích chọn.
//   2) Sắp xếp tăng dần book_id bằng ksort() để chống Deadlock (BR-04).
//   3) Mở Transaction + khóa dòng SELECT ... FOR UPDATE chống bán vượt tồn kho (NFR-01).
//   4) Chốt giá máy chủ (BR-01) & kiểm tra lại voucher bằng evaluatePromotion() (BR-02, BR-03).
//   5) Sinh mã đơn DBTxxxxxx (BR-05), lưu orders/order_items, trừ stock & COMMIT.
//   6) Chỉ xóa các món đã đặt khỏi giỏ hàng (giữ lại món chưa chọn).
// Ánh xạ báo cáo: FR-05, FR-06, BR-01..BR-05, NFR-01, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

refreshCartItemsFromDb($conn);
$selectedItems = getSelectedCartItems();

if (empty($selectedItems) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: cart.php?err=no_selection");
    exit;
}

$orderSuccess = false;
$orderData    = null;
$errorMsg     = '';
$user         = currentUser();

$formName    = $user['full_name'] ?? '';
$formPhone   = $user['phone'] ?? '';
$formAddress = $user['address'] ?? '';
$formMethod  = 'BANK_QR';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formName      = trim($_POST['customer_name'] ?? '');
    $formPhone     = trim($_POST['customer_phone'] ?? '');
    $formAddress   = trim($_POST['customer_address'] ?? '');
    $formMethod    = strtoupper(trim($_POST['payment_method'] ?? 'BANK_QR'));
    $selectedItems = getSelectedCartItems();

    if (!verifyCsrfToken()) {
        $errorMsg = "Phiên làm việc đã hết hạn. Vui lòng tải lại trang và đặt hàng lại.";
    } elseif ($formName === '' || $formPhone === '' || $formAddress === '' || empty($selectedItems)) {
        $errorMsg = "Vui lòng điền đầy đủ họ tên, số điện thoại, địa chỉ nhận hàng và chọn ít nhất 1 sản phẩm.";
    } elseif (!preg_match('/^[0-9+\-\s]{8,15}$/', $formPhone)) {
        $errorMsg = "Số điện thoại chưa hợp lệ (cần từ 8–15 chữ số).";
    } elseif (!in_array($formMethod, ['BANK_QR', 'VIETQR', 'COD'], true)) {
        $errorMsg = "Phương thức thanh toán không hợp lệ.";
    } else {
        // Sắp xếp tăng dần theo book_id trước khi khóa dòng SELECT ... FOR UPDATE nhằm tránh Deadlock (BR-04)
        $orderedItems = [];
        foreach ($selectedItems as $item) {
            $orderedItems[(int)$item['book_id']] = $item;
        }
        ksort($orderedItems);

        $conn->beginTransaction();
        try {
            // 1. Đọc lại giá và khóa tồn kho từ CSDL (BR-01, BR-04, NFR-01)
            $subTotal = 0;
            $verifiedItems = [];
            $lockStmt = $conn->prepare("SELECT book_id, title, discount_price, stock, image_url FROM books WHERE book_id = ? FOR UPDATE");

            foreach ($orderedItems as $bid => $item) {
                $qty = max(1, (int)$item['qty']);
                $lockStmt->execute([$bid]);
                $dbBook = $lockStmt->fetch();
                if (!$dbBook || (int)$dbBook['stock'] < $qty) {
                    $avail = $dbBook ? (int)$dbBook['stock'] : 0;
                    throw new Exception("Sản phẩm '" . ($dbBook['title'] ?? 'đã chọn') . "' chỉ còn {$avail} cuốn trong kho, không đủ số lượng {$qty}.");
                }
                $unitPrice = (float)$dbBook['discount_price'];
                $subTotal += $unitPrice * $qty;
                $verifiedItems[] = [
                    'book_id' => (int)$dbBook['book_id'],
                    'title'   => $dbBook['title'],
                    'image'   => $dbBook['image_url'],
                    'qty'     => $qty,
                    'price'   => $unitPrice
                ];
            }

            // 2. Xác thực và tính lại mã giảm giá hoàn toàn phía máy chủ (BR-02, BR-03)
            $promoCode      = $_SESSION['applied_voucher']['code'] ?? null;
            $discountAmount = 0;
            if ($promoCode) {
                $promoCheck = evaluatePromotion($conn, $promoCode, (float)$subTotal, $formPhone, $user ? (int)$user['user_id'] : null);
                if ($promoCheck['ok']) {
                    $discountAmount = $promoCheck['discount'];
                    $promoCode      = $promoCheck['promo']['promo_code'];
                } elseif (($promoCheck['reason'] ?? '') === 'first_order_used') {
                    unset($_SESSION['applied_voucher']);
                    throw new Exception($promoCheck['message'] . ' Hệ thống đã gỡ mã, vui lòng kiểm tra lại tổng tiền và xác nhận đặt hàng.');
                } else {
                    $promoCode = null;
                }
            }

            $finalAmount = max(0, $subTotal - $discountAmount);
            $orderCode   = generateUniqueOrderCode($conn);
            $isQrMethod  = in_array($formMethod, ['BANK_QR', 'VIETQR'], true);
            $vietqrUrl   = $isQrMethod ? buildVietQrUrl($finalAmount, $orderCode) : null;
            $status      = $isQrMethod ? 'Chờ thanh toán QR' : 'Thanh toán COD';

            // 3. Lưu orders, order_items và trừ tồn kho / cộng lượt bán
            $stmt = $conn->prepare("
                INSERT INTO orders (order_code, user_id, customer_name, customer_phone, customer_address, promo_code, total_amount, discount_amount, final_amount, payment_method, payment_status, vietqr_url)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $orderCode, $user['user_id'] ?? null, $formName, $formPhone, $formAddress,
                $promoCode, $subTotal, $discountAmount, $finalAmount, $formMethod, $status, $vietqrUrl
            ]);
            $orderId = (int)$conn->lastInsertId();

            $itemStmt = $conn->prepare("INSERT INTO order_items (order_id, book_id, quantity, unit_price) VALUES (?, ?, ?, ?)");
            $bookStmt = $conn->prepare("UPDATE books SET stock = stock - ?, sold_count = sold_count + ? WHERE book_id = ?");
            foreach ($verifiedItems as $vi) {
                $itemStmt->execute([$orderId, $vi['book_id'], $vi['qty'], $vi['price']]);
                $bookStmt->execute([$vi['qty'], $vi['qty'], $vi['book_id']]);
            }

            $conn->commit();
            $orderSuccess = true;
            $orderData = [
                'order_code'      => $orderCode,
                'customer_name'   => $formName,
                'customer_phone'  => $formPhone,
                'customer_address'=> $formAddress,
                'promo_code'      => $promoCode,
                'sub_total'       => $subTotal,
                'discount_amount' => $discountAmount,
                'final_amount'    => $finalAmount,
                'vietqr_url'      => $vietqrUrl,
                'bank_name'       => VIETQR_BANK_NAME,
                'acc_no'          => VIETQR_ACCOUNT_NO,
                'acc_name'        => VIETQR_ACCOUNT_NAME,
                'memo'            => "THANH TOAN " . $orderCode,
                'method'          => $formMethod,
                'items'           => $verifiedItems
            ];

            // 4. Chỉ xóa các sản phẩm đã đặt mua; giữ nguyên các sản phẩm chưa chọn trong giỏ
            foreach ($selectedItems as $boughtId => $v) {
                unset($_SESSION['cart'][$boughtId]);
            }
            unset($_SESSION['applied_voucher']);
            syncCartToDb($conn);

        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $errorMsg = $e->getMessage();
        }
    }
}

$subTotal = 0;
if (!$orderSuccess) {
    foreach ($selectedItems as $item) {
        $subTotal += $item['price'] * $item['qty'];
    }
}
$discountAmount   = 0;
$appliedCodeLabel = '';
if (!$orderSuccess && !empty($_SESSION['applied_voucher']['code'])) {
    $previewCheck = evaluatePromotion($conn, $_SESSION['applied_voucher']['code'], (float)$subTotal, $formPhone, $user ? (int)$user['user_id'] : null);
    if ($previewCheck['ok']) {
        $discountAmount   = $previewCheck['discount'];
        $appliedCodeLabel = $previewCheck['promo']['promo_code'];
    }
}
$finalAmount = max(0, $subTotal - $discountAmount);

$pageTitle = $orderSuccess ? ('Đặt hàng thành công #' . $orderData['order_code']) : 'Xác nhận đặt hàng';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-7xl mx-auto px-4 py-8 space-y-6 w-full">

    <!-- Thanh tiến trình -->
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-4 pb-4 border-b border-sand no-print">
        <div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">
                <?= $orderSuccess ? 'Đặt hàng thành công' : 'Xác nhận giao hàng &amp; thanh toán' ?>
            </h1>
            <?php if (!$orderSuccess): ?>
                <a href="cart.php" class="text-xs text-forest hover:underline inline-flex items-center gap-1 mt-1">
                    <i class="fa-solid fa-arrow-left text-[10px]"></i> Quay lại điều chỉnh giỏ hàng
                </a>
            <?php endif; ?>
        </div>

        <div class="flex items-center gap-2 text-xs">
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-forest-soft text-forest font-semibold">
                <i class="fa-solid fa-check text-[10px]"></i> Giỏ hàng
            </span>
            <i class="fa-solid fa-chevron-right text-[10px] text-stone-400"></i>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full <?= $orderSuccess ? 'bg-forest-soft text-forest font-semibold' : 'bg-forest text-white font-semibold' ?>">
                <?= $orderSuccess ? '<i class="fa-solid fa-check text-[10px]"></i>' : '<span>2</span>' ?> Thanh toán
            </span>
            <i class="fa-solid fa-chevron-right text-[10px] text-stone-400"></i>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full <?= $orderSuccess ? 'bg-forest text-white font-semibold' : 'bg-linen text-stone-500 font-medium' ?>">
                <span>3</span> Hoàn tất
            </span>
        </div>
    </div>

    <?php if ($orderSuccess): ?>
        <!-- HÓA ĐƠN XÁC NHẬN & MÃ VIETQR -->
        <div class="max-w-4xl mx-auto bg-white border border-sand rounded-2xl p-6 sm:p-8 shadow-sm space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-5 border-b border-sand">
                <div class="flex items-start gap-3.5">
                    <div class="w-11 h-11 rounded-full bg-forest-soft text-forest flex items-center justify-center text-lg shrink-0">
                        <i class="fa-solid fa-circle-check"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold uppercase tracking-wider text-forest">Đơn hàng đã được ghi nhận</div>
                        <h2 class="font-serif-editorial text-xl sm:text-2xl font-bold text-ink mt-0.5">
                            Mã đơn hàng: <span class="font-mono-code text-terracotta">#<?= htmlspecialchars($orderData['order_code']) ?></span>
                        </h2>
                        <p class="text-xs text-stone-500 mt-1">
                            Vui lòng lưu lại mã đơn và số điện thoại để tra cứu trạng thái giao hàng bất cứ lúc nào.
                        </p>
                    </div>
                </div>
                <button type="button" onclick="window.print()"
                        class="no-print inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-sand hover:border-forest text-xs font-semibold text-stone-700 hover:text-forest transition shrink-0">
                    <i class="fa-solid fa-print"></i> In biên nhận
                </button>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                <!-- Cột trái: Thông tin chuyển khoản VietQR hoặc COD -->
                <div class="lg:col-span-6 space-y-4">
                    <?php if (in_array($orderData['method'], ['BANK_QR', 'VIETQR'], true)): ?>
                        <div class="bg-paper border border-sand rounded-xl p-5 text-center space-y-4">
                            <div>
                                <h3 class="font-serif-editorial font-bold text-base text-ink">Quét mã QR chuyển khoản</h3>
                                <p class="text-xs text-stone-500 mt-0.5">Mở ứng dụng ngân hàng bất kỳ, quét mã để tự động điền đúng số tiền và nội dung.</p>
                            </div>

                            <!-- Trạng thái đối soát dòng tiền tự động (polling 5 giây/lần: Chờ / Chuyển thiếu + QR bù / Đủ / Chuyển thừa) -->
                            <div id="livePayStatusBanner"
                                 class="text-xs px-3.5 py-2.5 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 flex items-center justify-center gap-2 font-medium">
                                <span class="w-2 h-2 rounded-full bg-amber-500 animate-pulse shrink-0"></span>
                                <span>Đang chờ hệ thống tự động kiểm tra biến động số dư (tự làm mới mỗi 5 giây)...</span>
                            </div>

                            <!-- Khối tiến độ thanh toán lũy kế / lịch sử tiền vào (hiện tự động khi có giao dịch thiếu hoặc thừa) -->
                            <div id="livePayProgressBox" class="hidden text-xs text-left bg-white border border-sand rounded-xl p-3.5 space-y-2"></div>

                            <div class="p-3 bg-white border border-sand rounded-xl inline-block shadow-xs">
                                <img id="checkoutQrImg"
                                     src="<?= htmlspecialchars($orderData['vietqr_url']) ?>"
                                     alt="Mã QR thanh toán #<?= htmlspecialchars($orderData['order_code']) ?>"
                                     class="w-60 h-60 rounded-lg mx-auto">
                                <div id="qrModeCaption" class="text-[11px] text-stone-500 mt-2 font-medium">
                                    Số tiền trong mã QR: <strong id="qrCaptionAmount" class="text-terracotta"><?= formatVND($orderData['final_amount']) ?></strong>
                                </div>
                            </div>

                            <div class="text-xs text-left bg-white border border-sand rounded-xl p-4 space-y-2.5">
                                <div class="flex justify-between items-center gap-2">
                                    <span class="text-stone-500">Ngân hàng:</span>
                                    <strong class="text-ink text-right"><?= htmlspecialchars($orderData['bank_name']) ?></strong>
                                </div>
                                <div class="flex justify-between items-center gap-2">
                                    <span class="text-stone-500">Chủ tài khoản:</span>
                                    <strong class="text-ink"><?= htmlspecialchars($orderData['acc_name']) ?></strong>
                                </div>
                                <div class="flex justify-between items-center gap-2">
                                    <span class="text-stone-500">Số tài khoản:</span>
                                    <span class="inline-flex items-center gap-1.5">
                                        <strong class="font-mono-code text-forest"><?= htmlspecialchars($orderData['acc_no']) ?></strong>
                                        <button type="button" onclick="copyTextValue('<?= htmlspecialchars($orderData['acc_no'], ENT_QUOTES) ?>', 'số tài khoản')" class="no-print text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                                    </span>
                                </div>
                                <div class="flex justify-between items-center gap-2">
                                    <span id="qrAmountLabel" class="text-stone-500">Số tiền chính xác:</span>
                                    <span class="inline-flex items-center gap-1.5">
                                        <strong id="qrAmountValue" class="text-terracotta text-sm"><?= formatVND($orderData['final_amount']) ?></strong>
                                        <button id="qrAmountCopyBtn" type="button" data-copy-val="<?= (int)round($orderData['final_amount']) ?>" onclick="copyTextValue(this.dataset.copyVal, 'số tiền')" class="no-print text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                                    </span>
                                </div>
                                <div class="flex justify-between items-center gap-2 pt-2 border-t border-sand">
                                    <span class="text-stone-500">Nội dung CK:</span>
                                    <span class="inline-flex items-center gap-1.5">
                                        <strong class="font-mono-code text-amber-800 bg-amber-50 border border-amber-200 px-2 py-0.5 rounded"><?= htmlspecialchars($orderData['memo']) ?></strong>
                                        <button type="button" onclick="copyTextValue('<?= htmlspecialchars($orderData['memo'], ENT_QUOTES) ?>', 'nội dung chuyển khoản')" class="no-print text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                                    </span>
                                </div>
                            </div>

                            <div class="no-print flex items-center justify-between gap-2 text-[11px] text-stone-500 px-1">
                                <span><i class="fa-solid fa-lock text-forest mr-1"></i>Tự động đối soát biến động số dư</span>
                                <button type="button" id="manualCheckBtn" onclick="window.__dubatuCheckOrderNow && window.__dubatuCheckOrderNow()"
                                        class="text-forest hover:underline font-semibold shrink-0">
                                    <i class="fa-solid fa-rotate mr-1"></i>Kiểm tra ngay
                                </button>
                            </div>
                        </div>

                        <script>
                            (function pollPaymentStatus() {
                                const code  = <?= json_encode($orderData['order_code']) ?>;
                                const phone = <?= json_encode($orderData['customer_phone']) ?>;
                                const banner = document.getElementById('livePayStatusBanner');
                                const progressBox = document.getElementById('livePayProgressBox');
                                const qrImg = document.getElementById('checkoutQrImg');
                                const qrCaptionAmount = document.getElementById('qrCaptionAmount');
                                const qrAmountLabel = document.getElementById('qrAmountLabel');
                                const qrAmountValue = document.getElementById('qrAmountValue');
                                const qrAmountCopyBtn = document.getElementById('qrAmountCopyBtn');
                                let stopped = false;
                                let lastPaidSeen = -1;

                                function fmtVnd(n) {
                                    return Math.round(n).toLocaleString('vi-VN') + 'đ';
                                }

                                function renderTxBox(data) {
                                    if (!progressBox) return;
                                    const txs = data.transactions || [];
                                    if (!txs.length && data.reconcile_state === 'WAITING') {
                                        progressBox.classList.add('hidden');
                                        return;
                                    }
                                    progressBox.classList.remove('hidden');
                                    let html = '<div class="flex justify-between font-semibold text-ink"><span>Đã nhận lũy kế:</span><span class="text-forest">' + fmtVnd(data.paid_amount) + ' / ' + fmtVnd(data.final_amount) + '</span></div>';
                                    if (data.remaining_amount > 0) {
                                        html += '<div class="flex justify-between font-semibold text-orange-700"><span>Số tiền còn thiếu cần chuyển bù:</span><span>' + fmtVnd(data.remaining_amount) + '</span></div>';
                                    }
                                    if (data.overpaid_amount > 0) {
                                        const refLabel = data.refund_status === 'DA_HOAN_TIEN' ? 'Đã hoàn tiền' : 'Chờ CSKH hoàn lại';
                                        html += '<div class="flex justify-between font-semibold text-sky-700"><span>Số tiền chuyển thừa (' + refLabel + '):</span><span>' + fmtVnd(data.overpaid_amount) + '</span></div>';
                                    }
                                    if (txs.length) {
                                        html += '<div class="pt-2 border-t border-sand/80 space-y-1 text-[11px] text-stone-600">';
                                        txs.forEach((tx, idx) => {
                                            html += '<div class="flex justify-between"><span>Lần ' + (idx + 1) + ' (' + tx.gateway_tx_id + ')</span><strong class="text-forest">+' + fmtVnd(tx.transfer_amount) + '</strong></div>';
                                        });
                                        html += '</div>';
                                    }
                                    progressBox.innerHTML = html;
                                }

                                async function checkNow() {
                                    if (stopped) return;
                                    try {
                                        const res = await fetch('order_status.php?order_code=' + encodeURIComponent(code) + '&phone=' + encodeURIComponent(phone));
                                        if (!res.ok) return;
                                        const data = await res.json();
                                        if (!data.ok) return;

                                        renderTxBox(data);

                                        if (data.reconcile_state === 'PAID') {
                                            stopped = true;
                                            banner.className = 'text-xs px-3.5 py-2.5 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 flex items-center justify-center gap-2 font-semibold';
                                            banner.innerHTML = '<i class="fa-solid fa-circle-check text-emerald-600"></i><span>Thanh toán đã được đối soát &amp; xác nhận tự động (đủ 100%)!</span>';
                                        } else if (data.reconcile_state === 'OVERPAID') {
                                            stopped = true;
                                            banner.className = 'text-xs px-3.5 py-2.5 rounded-xl bg-sky-50 border border-sky-200 text-sky-900 flex items-center justify-center gap-2 font-semibold text-left';
                                            banner.innerHTML = '<i class="fa-solid fa-circle-info text-sky-600 shrink-0"></i><span>Đã xác nhận thanh toán! Bạn chuyển thừa ' + fmtVnd(data.overpaid_amount) + ' — DUBATU đã ghi nhận yêu cầu hoàn lại tiền thừa.</span>';
                                        } else if (data.reconcile_state === 'PARTIAL_PAID') {
                                            banner.className = 'text-xs px-3.5 py-2.5 rounded-xl bg-orange-50 border border-orange-300 text-orange-900 flex items-center justify-center gap-2 font-semibold text-left';
                                            banner.innerHTML = '<i class="fa-solid fa-triangle-exclamation text-orange-600 shrink-0"></i><span>Bạn đã chuyển thiếu ' + fmtVnd(data.remaining_amount) + '! Mã QR bên dưới đã tự cập nhật đúng phần còn thiếu để bạn quét bù.</span>';
                                            if (lastPaidSeen !== data.paid_amount) {
                                                lastPaidSeen = data.paid_amount;
                                                if (qrImg && data.qr_url) qrImg.src = data.qr_url;
                                                if (qrCaptionAmount) qrCaptionAmount.textContent = fmtVnd(data.remaining_amount) + ' (chuyển bù)';
                                                if (qrAmountLabel) qrAmountLabel.textContent = 'Số tiền còn thiếu cần bù:';
                                                if (qrAmountValue) qrAmountValue.textContent = fmtVnd(data.remaining_amount);
                                                if (qrAmountCopyBtn) qrAmountCopyBtn.dataset.copyVal = String(Math.round(data.remaining_amount));
                                            }
                                        } else if (data.reconcile_state === 'CANCELLED') {
                                            stopped = true;
                                            banner.className = 'text-xs px-3.5 py-2.5 rounded-xl bg-rose-50 border border-rose-200 text-rose-800 flex items-center justify-center gap-2 font-semibold';
                                            banner.innerHTML = '<i class="fa-solid fa-ban text-rose-600"></i><span>Đơn hàng đã bị hủy.</span>';
                                        } else if (data.reconcile_state === 'CANCEL_PENDING') {
                                            stopped = true;
                                            banner.className = 'text-xs px-3.5 py-2.5 rounded-xl bg-purple-50 border border-purple-200 text-purple-900 flex items-center justify-center gap-2 font-semibold';
                                            banner.innerHTML = '<i class="fa-solid fa-hourglass-half text-purple-600"></i><span>Đơn hàng đang ở trạng thái Chờ xác nhận hủy từ Quản trị viên.</span>';
                                        }
                                    } catch (e) {}
                                }
                                window.__dubatuCheckOrderNow = checkNow;
                                setInterval(checkNow, 5000);
                            })();
                        </script>
                    <?php else: ?>
                        <div class="bg-paper border border-sand rounded-xl p-6 space-y-3">
                            <div class="inline-flex items-center gap-2 text-forest font-semibold text-sm">
                                <i class="fa-solid fa-truck"></i>
                                <span>Thanh toán tiền mặt khi nhận hàng (COD)</span>
                            </div>
                            <p class="text-xs text-stone-600 leading-relaxed">
                                Nhân viên giao hàng sẽ liên hệ qua số điện thoại <strong class="text-ink"><?= htmlspecialchars($orderData['customer_phone']) ?></strong> trước khi giao sách.
                            </p>
                            <div class="pt-2 border-t border-sand flex items-baseline justify-between">
                                <span class="text-xs text-stone-500">Số tiền cần thanh toán khi nhận:</span>
                                <strong class="text-xl text-terracotta"><?= formatVND($orderData['final_amount']) ?></strong>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Cột phải: Chi tiết giao hàng & sản phẩm đã đặt -->
                <div class="lg:col-span-6 space-y-4 text-xs">
                    <div class="bg-paper border border-sand rounded-xl p-5 space-y-2">
                        <h3 class="font-serif-editorial font-bold text-sm text-ink pb-2 border-b border-sand">Thông tin người nhận</h3>
                        <div><span class="text-stone-500">Người nhận:</span> <strong class="text-ink"><?= htmlspecialchars($orderData['customer_name']) ?></strong></div>
                        <div><span class="text-stone-500">Điện thoại:</span> <strong class="text-ink"><?= htmlspecialchars($orderData['customer_phone']) ?></strong></div>
                        <div><span class="text-stone-500">Địa chỉ:</span> <strong class="text-ink"><?= htmlspecialchars($orderData['customer_address']) ?></strong></div>
                    </div>

                    <div class="bg-paper border border-sand rounded-xl p-5 space-y-3">
                        <h3 class="font-serif-editorial font-bold text-sm text-ink pb-2 border-b border-sand">
                            Sản phẩm trong đơn (<?= count($orderData['items']) ?>)
                        </h3>
                        <div class="space-y-2.5">
                            <?php foreach ($orderData['items'] as $oi): ?>
                                <div class="flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <div class="font-medium text-ink truncate"><?= htmlspecialchars($oi['title']) ?></div>
                                        <div class="text-[11px] text-stone-500"><?= formatVND($oi['price']) ?> × <?= (int)$oi['qty'] ?></div>
                                    </div>
                                    <strong class="text-ink shrink-0"><?= formatVND($oi['price'] * $oi['qty']) ?></strong>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="pt-3 border-t border-sand space-y-1.5">
                            <div class="flex justify-between text-stone-500">
                                <span>Tạm tính:</span><span><?= formatVND($orderData['sub_total']) ?></span>
                            </div>
                            <?php if ($orderData['discount_amount'] > 0): ?>
                                <div class="flex justify-between text-forest">
                                    <span>Giảm giá (<?= htmlspecialchars($orderData['promo_code']) ?>):</span>
                                    <span>-<?= formatVND($orderData['discount_amount']) ?></span>
                                </div>
                            <?php endif; ?>
                            <div class="flex justify-between text-sm font-bold text-ink pt-1.5 border-t border-sand">
                                <span>Tổng cộng:</span>
                                <span class="text-terracotta text-base"><?= formatVND($orderData['final_amount']) ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="pt-4 border-t border-sand flex flex-wrap gap-3 justify-center no-print">
                <a href="orders.php?order_code=<?= urlencode($orderData['order_code']) ?>&phone=<?= urlencode($orderData['customer_phone']) ?>"
                   class="bg-forest hover:bg-forest-hover text-white px-6 py-2.5 rounded-lg font-semibold text-xs transition">
                    Theo dõi đơn hàng này
                </a>
                <?php if (!empty($_SESSION['cart'])): ?>
                    <a href="cart.php"
                       class="border border-sand bg-paper hover:border-forest text-ink px-6 py-2.5 rounded-lg font-semibold text-xs transition">
                        Quay lại giỏ hàng (<?= count($_SESSION['cart']) ?> món còn lại)
                    </a>
                <?php else: ?>
                    <a href="index.php"
                       class="border border-sand bg-paper hover:border-forest text-ink px-6 py-2.5 rounded-lg font-semibold text-xs transition">
                        Về trang chủ
                    </a>
                <?php endif; ?>
            </div>
        </div>

    <?php else: ?>
        <?php if ($errorMsg): ?>
            <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-start gap-2">
                <i class="fa-solid fa-circle-exclamation text-rose-600 mt-0.5"></i>
                <span><?= htmlspecialchars($errorMsg) ?></span>
            </div>
        <?php endif; ?>

        <form method="POST" class="grid grid-cols-1 lg:grid-cols-12 gap-7 items-start">
            <?= csrfField() ?>

            <!-- Cột trái: Thông tin nhận hàng & phương thức thanh toán -->
            <div class="lg:col-span-7 space-y-5">
                <div class="bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
                    <h2 class="font-serif-editorial text-lg font-bold text-ink pb-2.5 border-b border-sand">
                        Thông tin giao hàng
                    </h2>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Họ và tên người nhận *</label>
                            <input type="text" name="customer_name" required value="<?= htmlspecialchars($formName) ?>"
                                   placeholder="Nguyễn Văn A"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1.5">Số điện thoại liên hệ *</label>
                            <input type="tel" name="customer_phone" required value="<?= htmlspecialchars($formPhone) ?>"
                                   placeholder="0912345678"
                                   class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                        </div>
                    </div>

                    <div class="text-xs">
                        <label class="block text-stone-700 font-semibold mb-1.5">Địa chỉ giao sách chi tiết *</label>
                        <input type="text" name="customer_address" required value="<?= htmlspecialchars($formAddress) ?>"
                               placeholder="Số nhà, tên đường, phường/xã, quận/huyện, tỉnh/thành phố..."
                               class="w-full bg-paper border border-[#D4CBB9] focus:border-forest focus:bg-white rounded-lg px-3.5 py-2.5 text-sm text-ink focus:outline-none">
                    </div>
                </div>

                <!-- Chọn phương thức thanh toán dạng thẻ chọn -->
                <div class="bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
                    <h2 class="font-serif-editorial text-lg font-bold text-ink pb-2.5 border-b border-sand">
                        Phương thức thanh toán
                    </h2>

                    <div class="space-y-3 text-xs">
                        <label class="flex items-start gap-3.5 p-4 rounded-xl border cursor-pointer transition hover:border-forest has-[:checked]:border-forest has-[:checked]:bg-forest-soft/40 border-sand">
                            <input type="radio" name="payment_method" value="BANK_QR" <?= in_array($formMethod, ['BANK_QR', 'VIETQR'], true) ? 'checked' : '' ?>
                                   class="mt-1 accent-[#1B4332]">
                            <div class="flex-1">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="font-semibold text-sm text-ink">Chuyển khoản nhanh bằng mã QR</span>
                                    <span class="px-2 py-0.5 rounded bg-forest-soft text-forest text-[10px] font-semibold">Khuyên dùng</span>
                                </div>
                                <p class="text-stone-500 mt-1 leading-relaxed">
                                    Hệ thống tạo mã QR điền sẵn số tiền và nội dung chuyển khoản, tự động đối soát khi tiền vào.
                                </p>
                            </div>
                        </label>

                        <label class="flex items-start gap-3.5 p-4 rounded-xl border cursor-pointer transition hover:border-forest has-[:checked]:border-forest has-[:checked]:bg-forest-soft/40 border-sand">
                            <input type="radio" name="payment_method" value="COD" <?= $formMethod === 'COD' ? 'checked' : '' ?>
                                   class="mt-1 accent-[#1B4332]">
                            <div class="flex-1">
                                <span class="font-semibold text-sm text-ink">Thanh toán tiền mặt khi nhận hàng (COD)</span>
                                <p class="text-stone-500 mt-1 leading-relaxed">
                                    Kiểm tra tình trạng sách và thanh toán trực tiếp cho nhân viên giao hàng.
                                </p>
                            </div>
                        </label>
                    </div>
                </div>
            </div>

            <!-- Cột phải: Tóm tắt đơn hàng -->
            <div class="lg:col-span-5 bg-white border border-sand rounded-2xl p-6 space-y-5 shadow-xs lg:sticky lg:top-28">
                <h2 class="font-serif-editorial text-lg font-bold text-ink pb-2.5 border-b border-sand">
                    Đơn hàng của bạn (<?= count($selectedItems) ?> sản phẩm)
                </h2>

                <div class="space-y-3 max-h-72 overflow-y-auto pr-1">
                    <?php foreach ($selectedItems as $item): ?>
                        <div class="flex items-center gap-3 text-xs">
                            <div class="w-11 shrink-0 book-cover-frame bg-stone-200">
                                <img src="<?= htmlspecialchars($item['image']) ?>" alt="" class="w-full h-full object-cover">
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="font-semibold text-ink line-clamp-1"><?= htmlspecialchars($item['title']) ?></div>
                                <div class="text-[11px] text-stone-500 mt-0.5"><?= formatVND($item['price']) ?> × <?= (int)$item['qty'] ?></div>
                            </div>
                            <div class="font-semibold text-ink shrink-0">
                                <?= formatVND($item['price'] * $item['qty']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="pt-4 border-t border-sand space-y-2 text-xs">
                    <div class="flex justify-between text-stone-600">
                        <span>Tạm tính:</span>
                        <span class="font-medium text-ink"><?= formatVND($subTotal) ?></span>
                    </div>
                    <div class="flex justify-between text-stone-600">
                        <span>Phí giao hàng:</span>
                        <span class="font-medium text-forest">Miễn phí</span>
                    </div>
                    <div class="flex justify-between text-forest">
                        <span>Giảm giá<?= $appliedCodeLabel ? ' (' . htmlspecialchars($appliedCodeLabel) . ')' : '' ?>:</span>
                        <span class="font-semibold">-<?= formatVND($discountAmount) ?></span>
                    </div>
                    <div class="flex justify-between items-baseline text-sm font-bold text-ink pt-3 border-t border-sand">
                        <span>Tổng thanh toán:</span>
                        <span class="text-2xl text-terracotta"><?= formatVND($finalAmount) ?></span>
                    </div>
                </div>

                <button type="submit"
                        class="w-full bg-terracotta hover:bg-terracotta-hover text-white font-semibold py-3.5 rounded-xl text-sm transition shadow-sm">
                    Xác nhận đặt hàng
                </button>

                <p class="text-[11px] text-stone-400 text-center leading-relaxed">
                    Giá bán và tồn kho sẽ được xác thực trực tiếp từ máy chủ tại thời điểm đặt hàng.
                </p>
            </div>
        </form>
    <?php endif; ?>
</main>

<?php require_once __DIR__ . '/footer.php'; ?>
