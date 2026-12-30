<?php
// =============================================================================
// File: orders.php
// Vai trò: Tra cứu & lịch sử đơn hàng của KHÁCH HÀNG (xem chi tiết sách,
//          mở lại mã QR chuyển khoản, tự hủy đơn chờ thanh toán hoàn tồn kho).
// Ánh xạ báo cáo: FR-07, BR-06 (hoàn kho + ghi nhận hoàn tiền), NFR-04 (riêng tư).
// =============================================================================
require_once __DIR__ . '/config/db.php';

$user        = currentUser();
$searchCode  = strtoupper(trim($_GET['order_code'] ?? ($_POST['lookup_code'] ?? '')));
$searchPhone = trim($_GET['phone'] ?? ($_POST['lookup_phone'] ?? ''));
$flashMsg    = '';
$flashErr    = '';

// Xử lý hủy đơn bán tự động:
// - Chuyển khoản QR chưa trả đồng nào (paid_amount <= 0) => hủy ngay & hoàn tồn kho (cancel_order)
// - COD hoặc đã chuyển khoản (paid_amount > 0 / 'Đã thanh toán') => chuyển sang 'Chờ xác nhận hủy' để Admin duyệt (request_cancel)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['cancel_order', 'request_cancel'], true)) {
    if (!verifyCsrfToken()) {
        $flashErr = "Phiên làm việc đã hết hạn. Vui lòng thử lại.";
    } else {
        $cancelOrderId = intval($_POST['order_id'] ?? 0);
        try {
            $conn->beginTransaction();
            $stmt = $conn->prepare("SELECT * FROM orders WHERE order_id = ? FOR UPDATE");
            $stmt->execute([$cancelOrderId]);
            $ord = $stmt->fetch();

            if (!$ord) {
                throw new Exception("Không tìm thấy đơn hàng yêu cầu.");
            }

            // Kiểm tra quyền sở hữu đơn hàng (NFR-04: chỉ chủ đơn mới được hủy)
            $isOwner = isAdmin();
            if (!$isOwner && $user) {
                if ((int)$ord['user_id'] === (int)$user['user_id'] || (!empty($user['phone']) && $ord['customer_phone'] === $user['phone'])) {
                    $isOwner = true;
                }
            }
            if (!$isOwner && $searchCode !== '' && $searchPhone !== '') {
                if (strtoupper($ord['order_code']) === $searchCode && $ord['customer_phone'] === $searchPhone) {
                    $isOwner = true;
                }
            }
            if (!$isOwner) {
                throw new Exception("Bạn không có quyền thao tác trên đơn hàng này.");
            }

            if (canAutoCancelOrder($ord)) {
                cancelLockedOrder($conn, $ord);
                $conn->commit();
                $flashMsg = "Đã hủy đơn hàng #{$ord['order_code']} (chưa ghi nhận chuyển khoản) và hoàn lại tồn kho.";
            } elseif (canRequestCancelOrder($ord)) {
                $reason = mb_substr(trim($_POST['cancel_reason'] ?? ''), 0, 250, 'UTF-8');
                $conn->prepare("
                    UPDATE orders
                    SET prev_payment_status = ?,
                        payment_status = 'Chờ xác nhận hủy',
                        cancel_reason = ?,
                        cancel_requested_at = NOW()
                    WHERE order_id = ?
                ")->execute([$ord['payment_status'], $reason, $cancelOrderId]);
                $conn->commit();

                $hasPaid = ((float)($ord['paid_amount'] ?? 0) > 0 || $ord['payment_status'] === 'Đã thanh toán');
                $flashMsg = "Đã gửi yêu cầu hủy đơn #{$ord['order_code']}. Đơn đã chuyển sang trạng thái 'Chờ xác nhận hủy' để Quản trị viên kiểm tra."
                    . ($hasPaid ? " Sau khi duyệt hủy, khoản tiền bạn đã chuyển sẽ được đưa vào danh sách chờ hoàn lại." : "");
            } elseif ($ord['payment_status'] === 'Chờ xác nhận hủy') {
                throw new Exception("Đơn hàng #{$ord['order_code']} đã gửi yêu cầu hủy và đang chờ Quản trị viên xác nhận.");
            } else {
                throw new Exception("Không thể hủy đơn hàng #{$ord['order_code']} khi đang ở trạng thái '{$ord['payment_status']}'.");
            }
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $flashErr = $e->getMessage();
        }
    }
}

$orders = [];
$didLookup = ($searchCode !== '' || $searchPhone !== '');
if ($searchCode !== '' && $searchPhone !== '') {
    // Khách vãng lai bắt buộc khớp đủ cả Mã đơn lẫn SĐT (NFR-04)
    $stmt = $conn->prepare("SELECT * FROM orders WHERE order_code = ? AND customer_phone = ? ORDER BY created_at DESC");
    $stmt->execute([$searchCode, $searchPhone]);
    $orders = $stmt->fetchAll();
} elseif (!$didLookup && $user && !isAdmin()) {
    // Thành viên xem toàn bộ lịch sử đơn theo user_id hoặc số điện thoại cá nhân
    if (!empty($user['phone'])) {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE user_id = ? OR customer_phone = ? ORDER BY created_at DESC");
        $stmt->execute([$user['user_id'], $user['phone']]);
    } else {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->execute([$user['user_id']]);
    }
    $orders = $stmt->fetchAll();
}

// Nạp chi tiết danh sách sách trong từng đơn bằng 1 câu WHERE IN (tránh N+1 query)
$orderItemsMap = fetchOrderItemsMap($conn, $orders);

$pageTitle = 'Tra cứu & Lịch sử đơn hàng';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-6xl mx-auto px-4 py-8 space-y-6 w-full">

    <div class="flex flex-wrap items-end justify-between gap-4 pb-4 border-b border-sand">
        <div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">Tra cứu &amp; Lịch sử đơn hàng</h1>
            <p class="text-xs sm:text-sm text-stone-500 mt-1">
                Kiểm tra trạng thái giao hàng, xem lại chi tiết sách đã mua hoặc mở lại mã QR chuyển khoản để thanh toán.
            </p>
        </div>
    </div>

    <!-- Form tra cứu bảo mật cho khách vãng lai (bắt buộc đúng cặp Mã đơn + SĐT theo NFR-04) -->
    <form method="GET" class="bg-white border border-sand rounded-2xl p-5 shadow-xs space-y-3">
        <div class="text-xs font-semibold text-ink flex items-center gap-2">
            <i class="fa-solid fa-magnifying-glass text-forest"></i>
            <span>Tra cứu đơn hàng nhanh bằng Mã đơn &amp; Số điện thoại</span>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-12 gap-3 text-xs">
            <input type="text" name="order_code" value="<?= htmlspecialchars($searchCode) ?>"
                   placeholder="Mã đơn hàng (VD: DBT482915)"
                   class="sm:col-span-5 bg-paper border border-[#D4CBB9] focus:border-forest rounded-lg px-3.5 py-2.5 text-ink uppercase font-mono-code focus:outline-none">
            <input type="text" name="phone" value="<?= htmlspecialchars($searchPhone) ?>"
                   placeholder="Số điện thoại đặt hàng"
                   class="sm:col-span-5 bg-paper border border-[#D4CBB9] focus:border-forest rounded-lg px-3.5 py-2.5 text-ink focus:outline-none">
            <button type="submit"
                    class="sm:col-span-2 bg-forest hover:bg-forest-hover text-white font-semibold rounded-lg py-2.5 px-4 transition">
                Tra cứu
            </button>
        </div>
        <?php if ($didLookup && ($searchCode === '' || $searchPhone === '')): ?>
            <p class="text-xs text-amber-700">Để bảo mật thông tin khách hàng, vui lòng nhập đồng thời cả Mã đơn và Số điện thoại.</p>
        <?php elseif ($didLookup): ?>
            <div class="text-xs text-stone-500">
                Đang lọc theo mã <strong class="font-mono-code text-ink"><?= htmlspecialchars($searchCode) ?></strong> ·
                <a href="orders.php" class="text-forest hover:underline font-medium">Xem lại toàn bộ đơn của tôi</a>
            </div>
        <?php endif; ?>
    </form>

    <?php if ($flashMsg): ?>
        <div class="bg-forest-soft border border-[#C6DDD0] text-forest px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i><span><?= htmlspecialchars($flashMsg) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($flashErr): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($flashErr) ?></span>
        </div>
    <?php endif; ?>

    <!-- Danh sách đơn hàng -->
    <?php if (empty($orders)): ?>
        <div class="bg-white border border-sand rounded-2xl p-12 text-center space-y-3">
            <div class="w-14 h-14 mx-auto rounded-full bg-linen text-stone-400 flex items-center justify-center text-xl">
                <i class="fa-regular fa-rectangle-list"></i>
            </div>
            <h2 class="font-serif-editorial text-lg font-bold text-ink">
                <?= $didLookup ? 'Không tìm thấy đơn hàng khớp thông tin' : ($user ? 'Bạn chưa có đơn hàng nào' : 'Nhập mã đơn & số điện thoại để tra cứu') ?>
            </h2>
            <p class="text-xs text-stone-500 max-w-md mx-auto">
                <?= $user
                    ? 'Hãy chọn những đầu sách yêu thích và đặt đơn đầu tiên với mã WELCOME20 giảm 20%.'
                    : 'Hoặc đăng nhập vào tài khoản thành viên để xem toàn bộ lịch sử mua sách của bạn.' ?>
            </p>
            <div class="pt-2">
                <?php if ($user): ?>
                    <a href="category.php" class="inline-block bg-forest hover:bg-forest-hover text-white font-semibold px-5 py-2.5 rounded-lg text-xs transition">
                        Khám phá tủ sách
                    </a>
                <?php else: ?>
                    <a href="login.php" class="inline-block bg-forest hover:bg-forest-hover text-white font-semibold px-5 py-2.5 rounded-lg text-xs transition">
                        Đăng nhập ngay
                    </a>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="space-y-4">
            <?php foreach ($orders as $o):
                $oid   = (int)$o['order_id'];
                $items = $orderItemsMap[$oid] ?? [];
                $meta  = getOrderStatusMeta($o['payment_status']);
                $paidAmt      = (float)($o['paid_amount'] ?? 0);
                $finalAmt     = (float)$o['final_amount'];
                $overpaidAmt  = (float)($o['overpaid_amount'] ?? 0);
                $remainingAmt = max(0.0, $finalAmt - $paidAmt);
                $isPartial       = ($o['payment_status'] === 'Thanh toán thiếu');
                $isQrMethod      = in_array($o['payment_method'], ['BANK_QR', 'VIETQR'], true);
                $canPayQr        = ($isQrMethod && in_array($o['payment_status'], ['Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu'], true));
                $canAutoCancel   = canAutoCancelOrder($o);
                $canReqCancel    = canRequestCancelOrder($o);
                $isCancelPending = ($o['payment_status'] === 'Chờ xác nhận hủy');
                $localQrUrl      = buildVietQrUrl($isPartial ? $remainingAmt : $finalAmt, $o['order_code']) . '&v=' . (int)round($paidAmt);
                $refMeta         = getRefundStatusMeta($o['refund_status'] ?? 'NONE');
            ?>
                <article class="bg-white border border-sand rounded-2xl overflow-hidden shadow-xs">
                    <!-- Phần đầu đơn hàng -->
                    <div class="bg-linen/60 px-5 py-3.5 border-b border-sand flex flex-wrap items-center justify-between gap-3 text-xs">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                            <span class="font-mono-code font-bold text-sm text-ink">#<?= htmlspecialchars($o['order_code']) ?></span>
                            <span class="text-stone-500">
                                <i class="fa-regular fa-clock mr-1"></i><?= htmlspecialchars(date('d/m/Y H:i', strtotime($o['created_at']))) ?>
                            </span>
                            <span class="text-stone-500">
                                Phương thức: <strong class="text-ink"><?= $isQrMethod ? 'Chuyển khoản QR' : 'COD' ?></strong>
                            </span>
                        </div>
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $meta['bg'] ?>">
                            <span class="w-1.5 h-1.5 rounded-full <?= $meta['dot'] ?>"></span>
                            <?= htmlspecialchars($o['payment_status']) ?>
                        </span>
                    </div>

                    <!-- Chi tiết sản phẩm trong đơn -->
                    <div class="p-5 space-y-4">
                        <?php if (!empty($items)): ?>
                            <div class="divide-y divide-sand/70">
                                <?php foreach ($items as $it): ?>
                                    <div class="py-2.5 first:pt-0 last:pb-0 flex items-center justify-between gap-3 text-xs">
                                        <div class="flex items-center gap-3 min-w-0">
                                            <div class="w-10 shrink-0 book-cover-frame bg-stone-200">
                                                <img src="<?= htmlspecialchars($it['image_url'] ?: '') ?>" alt="" class="w-full h-full object-cover">
                                            </div>
                                            <div class="min-w-0">
                                                <a href="book-detail.php?id=<?= (int)$it['book_id'] ?>" class="font-semibold text-ink hover:text-forest line-clamp-1">
                                                    <?= htmlspecialchars($it['title'] ?: ('Sản phẩm #' . $it['book_id'])) ?>
                                                </a>
                                                <div class="text-[11px] text-stone-500">
                                                    <?= formatVND($it['unit_price']) ?> × <?= (int)$it['quantity'] ?>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="font-semibold text-ink shrink-0">
                                            <?= formatVND($it['unit_price'] * $it['quantity']) ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Thông tin nhận hàng + Tổng tiền + Nút hành động -->
                        <div class="pt-4 border-t border-sand flex flex-col md:flex-row md:items-end justify-between gap-4 text-xs">
                            <div class="space-y-1 text-stone-600">
                                <div>
                                    <strong class="text-ink"><?= htmlspecialchars($o['customer_name']) ?></strong>
                                    · <?= htmlspecialchars($o['customer_phone']) ?>
                                </div>
                                <div>
                                    <i class="fa-solid fa-location-dot text-stone-400 mr-1"></i>
                                    <?= htmlspecialchars($o['customer_address']) ?>
                                </div>
                                <?php if (!empty($o['promo_code'])): ?>
                                    <div class="text-forest">
                                        Mã ưu đãi: <span class="font-mono-code font-semibold"><?= htmlspecialchars($o['promo_code']) ?></span>
                                        (-<?= formatVND($o['discount_amount']) ?>)
                                    </div>
                                <?php endif; ?>
                                <?php if ($isPartial): ?>
                                    <div class="inline-flex items-center gap-1.5 mt-1 px-2.5 py-1 rounded-lg bg-orange-50 border border-orange-200 text-orange-900 font-medium">
                                        <i class="fa-solid fa-triangle-exclamation text-orange-600"></i>
                                        <span>Đã nhận <strong><?= formatVND($paidAmt) ?></strong> · Còn thiếu <strong class="text-terracotta"><?= formatVND($remainingAmt) ?></strong></span>
                                    </div>
                                <?php endif; ?>
                                <?php if ($isCancelPending): ?>
                                    <div class="inline-flex flex-col gap-0.5 mt-1 px-2.5 py-1.5 rounded-lg bg-purple-50 border border-purple-200 text-purple-900 font-medium">
                                        <span class="inline-flex items-center gap-1.5">
                                            <i class="fa-solid fa-hourglass-half text-purple-600"></i>
                                            <span>Đang chờ Quản trị viên xác nhận hủy đơn<?= !empty($o['cancel_requested_at']) ? ' (gửi lúc ' . htmlspecialchars(date('d/m/Y H:i', strtotime($o['cancel_requested_at']))) . ')' : '' ?>.</span>
                                        </span>
                                        <?php if (!empty($o['cancel_reason'])): ?>
                                            <span class="text-[11px] opacity-90">Lý do: <?= htmlspecialchars($o['cancel_reason']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($paidAmt > 0 || ($o['prev_payment_status'] ?? '') === 'Đã thanh toán'): ?>
                                            <span class="text-[11px] text-purple-700">Nếu đã chuyển khoản, tiền sẽ được hoàn lại sau khi Admin duyệt hủy.</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($overpaidAmt > 0): ?>
                                    <div class="inline-flex flex-wrap items-center gap-1.5 mt-1 px-2.5 py-1 rounded-lg border <?= $refMeta['bg'] ?> font-medium">
                                        <i class="fa-solid fa-rotate-left"></i>
                                        <span>Tiền thừa / hoàn lại: <strong><?= formatVND($overpaidAmt) ?></strong> (<?= htmlspecialchars($refMeta['label']) ?>)</span>
                                        <?php if (!empty($o['refund_note'])): ?>
                                            <span class="text-[11px] opacity-85">· <?= htmlspecialchars($o['refund_note']) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 md:justify-end">
                                <div class="text-right mr-2">
                                    <div class="text-[11px] text-stone-500"><?= $isPartial ? 'Còn thiếu cần bù' : 'Tổng thanh toán' ?></div>
                                    <div class="text-lg font-bold text-terracotta"><?= formatVND($isPartial ? $remainingAmt : $finalAmt) ?></div>
                                    <?php if ($isPartial): ?>
                                        <div class="text-[10px] text-stone-400">Tổng đơn: <?= formatVND($finalAmt) ?></div>
                                    <?php endif; ?>
                                </div>

                                <?php if ($canPayQr): ?>
                                    <button type="button"
                                            onclick='openPaymentQrModal(<?= json_encode([
                                                "code"      => $o["order_code"],
                                                "phone"     => $o["customer_phone"],
                                                "url"       => $localQrUrl,
                                                "amount"    => $isPartial ? $remainingAmt : $finalAmt,
                                                "paid"      => $paidAmt,
                                                "final"     => $finalAmt,
                                                "isPartial" => $isPartial,
                                                "memo"      => "THANH TOAN " . $o["order_code"],
                                            ]) ?>)'
                                            class="<?= $isPartial ? 'bg-orange-600 hover:bg-orange-700' : 'bg-forest hover:bg-forest-hover' ?> text-white px-3.5 py-2 rounded-lg font-semibold inline-flex items-center gap-1.5 transition">
                                        <i class="fa-solid fa-qrcode"></i> <?= $isPartial ? 'Quét QR bù thiếu' : 'Quét mã QR' ?>
                                    </button>
                                <?php endif; ?>

                                <?php if ($canAutoCancel): ?>
                                    <form method="POST" onsubmit="return confirm('Đơn #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?> chưa ghi nhận chuyển khoản. Bạn chắc chắn muốn hủy đơn ngay?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="cancel_order">
                                        <input type="hidden" name="order_id" value="<?= $oid ?>">
                                        <input type="hidden" name="lookup_code" value="<?= htmlspecialchars($searchCode) ?>">
                                        <input type="hidden" name="lookup_phone" value="<?= htmlspecialchars($searchPhone) ?>">
                                        <button type="submit"
                                                class="border border-rose-200 text-rose-700 hover:bg-rose-50 px-3.5 py-2 rounded-lg font-semibold transition">
                                            Hủy đơn ngay
                                        </button>
                                    </form>
                                <?php elseif ($canReqCancel): ?>
                                    <button type="button"
                                            onclick='openCancelRequestModal(<?= json_encode([
                                                "order_id"       => $oid,
                                                "order_code"     => $o["order_code"],
                                                "is_cod"         => !$isQrMethod,
                                                "paid_amount"    => $paidAmt,
                                                "payment_status" => $o["payment_status"],
                                            ], JSON_UNESCAPED_UNICODE) ?>)'
                                            class="border border-purple-300 text-purple-800 bg-purple-50 hover:bg-purple-100 px-3.5 py-2 rounded-lg font-semibold inline-flex items-center gap-1.5 transition">
                                        <i class="fa-solid fa-paper-plane text-[11px]"></i> Yêu cầu hủy đơn
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>

<!-- Modal hiển thị mã QR tự sinh nội bộ & tự động kiểm tra trạng thái -->
<div id="paymentQrModal" onclick="if(event.target===this) closePaymentQrModal()"
     class="hidden fixed inset-0 z-50 bg-ink/60 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white border border-sand rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl">
        <div class="flex items-center justify-between">
            <h3 class="font-serif-editorial font-bold text-base text-ink">
                Thanh toán QR · <span id="qrModalOrderCode" class="font-mono-code text-terracotta"></span>
            </h3>
            <button type="button" onclick="closePaymentQrModal()" class="w-8 h-8 rounded-lg hover:bg-linen text-stone-500 flex items-center justify-center">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div id="qrModalStatusBanner" class="text-xs px-3 py-2 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-center font-medium">
            Đang chờ tự động đối soát tiền vào...
        </div>

        <div class="text-center p-3 bg-paper border border-sand rounded-xl">
            <img id="qrModalImg" src="" alt="Mã QR" class="w-56 h-56 mx-auto rounded-lg">
        </div>

        <div class="bg-paper border border-sand rounded-xl p-4 space-y-2 text-xs">
            <div class="flex justify-between"><span class="text-stone-500">Ngân hàng:</span><strong class="text-ink"><?= htmlspecialchars(VIETQR_BANK_NAME) ?></strong></div>
            <div class="flex justify-between"><span class="text-stone-500">Chủ TK:</span><strong class="text-ink"><?= htmlspecialchars(VIETQR_ACCOUNT_NAME) ?></strong></div>
            <div class="flex justify-between items-center">
                <span class="text-stone-500">Số TK:</span>
                <span class="inline-flex items-center gap-1.5">
                    <strong class="font-mono-code text-forest"><?= htmlspecialchars(VIETQR_ACCOUNT_NO) ?></strong>
                    <button type="button" onclick="copyTextValue('<?= htmlspecialchars(VIETQR_ACCOUNT_NO, ENT_QUOTES) ?>', 'số tài khoản')" class="text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                </span>
            </div>
            <div class="flex justify-between"><span id="qrModalAmountLabel" class="text-stone-500">Số tiền cần chuyển:</span><strong id="qrModalAmount" class="text-terracotta text-sm"></strong></div>
            <div class="flex justify-between items-center pt-1.5 border-t border-sand">
                <span class="text-stone-500">Nội dung CK:</span>
                <span class="inline-flex items-center gap-1.5">
                    <strong id="qrModalMemo" class="font-mono-code text-amber-800"></strong>
                    <button type="button" onclick="copyTextValue(document.getElementById('qrModalMemo').textContent, 'nội dung chuyển khoản')" class="text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                </span>
            </div>
        </div>

        <button type="button" onclick="closePaymentQrModal()"
                class="w-full py-2.5 rounded-lg bg-forest hover:bg-forest-hover text-white text-xs font-semibold transition">
            Đóng lại
        </button>
    </div>
</div>

<!-- Modal gửi yêu cầu hủy đơn chờ Admin xác nhận (bán tự động) -->
<div id="cancelRequestModal" onclick="if(event.target===this) closeCancelRequestModal()"
     class="hidden fixed inset-0 z-50 bg-ink/60 backdrop-blur-xs flex items-center justify-center p-4">
    <form method="POST" class="bg-white border border-sand rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="request_cancel">
        <input type="hidden" name="order_id" id="cancelModalOrderId" value="">
        <input type="hidden" name="lookup_code" value="<?= htmlspecialchars($searchCode) ?>">
        <input type="hidden" name="lookup_phone" value="<?= htmlspecialchars($searchPhone) ?>">

        <div class="flex items-center justify-between">
            <h3 class="font-serif-editorial font-bold text-base text-ink">
                Yêu cầu hủy đơn · <span id="cancelModalOrderCode" class="font-mono-code text-purple-700"></span>
            </h3>
            <button type="button" onclick="closeCancelRequestModal()" class="w-8 h-8 rounded-lg hover:bg-linen text-stone-500 flex items-center justify-center">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div id="cancelModalNotice" class="text-xs px-3.5 py-2.5 rounded-xl bg-purple-50 border border-purple-200 text-purple-900 leading-relaxed"></div>

        <div class="text-xs space-y-1.5">
            <label for="cancelModalReason" class="block font-semibold text-stone-700">Lý do hủy đơn (tùy chọn)</label>
            <textarea id="cancelModalReason" name="cancel_reason" rows="3" maxlength="250"
                      placeholder="VD: Đổi ý, đặt nhầm số lượng hoặc muốn thay đổi địa chỉ nhận hàng..."
                      class="w-full bg-paper border border-[#D4CBB9] focus:border-purple-500 rounded-lg px-3 py-2 text-ink focus:outline-none"></textarea>
        </div>

        <div class="flex items-center justify-end gap-2 pt-1 text-xs">
            <button type="button" onclick="closeCancelRequestModal()"
                    class="px-4 py-2 rounded-lg border border-sand text-stone-600 hover:bg-linen font-semibold transition">
                Đóng
            </button>
            <button type="submit"
                    class="px-4 py-2 rounded-lg bg-purple-700 hover:bg-purple-800 text-white font-semibold transition">
                Gửi yêu cầu hủy
            </button>
        </div>
    </form>
</div>

<script>
    let qrModalPollTimer = null;
    function openCancelRequestModal(info) {
        document.getElementById('cancelModalOrderId').value = info.order_id;
        document.getElementById('cancelModalOrderCode').textContent = '#' + info.order_code;
        document.getElementById('cancelModalReason').value = '';
        const notice = document.getElementById('cancelModalNotice');
        const paid = Number(info.paid_amount || 0);
        if (paid > 0 || info.payment_status === 'Đã thanh toán') {
            notice.textContent = 'Đơn hàng này đã ghi nhận chuyển khoản' + (paid > 0 ? ' (' + Math.round(paid).toLocaleString('vi-VN') + 'đ)' : '') + '. Để đảm bảo đối soát và hoàn tiền chính xác, yêu cầu hủy sẽ chuyển sang trạng thái Chờ xác nhận hủy để Quản trị viên kiểm tra và lập hoàn tiền.';
        } else if (info.is_cod) {
            notice.textContent = 'Với đơn hàng COD, yêu cầu hủy sẽ chuyển sang trạng thái Chờ xác nhận hủy để Quản trị viên kiểm tra (tránh trùng lặp khâu đóng gói/giao hàng).';
        } else {
            notice.textContent = 'Yêu cầu hủy sẽ được gửi đến Quản trị viên xác nhận trước khi hủy chính thức và hoàn lại tồn kho.';
        }
        document.getElementById('cancelRequestModal').classList.remove('hidden');
    }
    function closeCancelRequestModal() {
        document.getElementById('cancelRequestModal').classList.add('hidden');
    }
    function openPaymentQrModal(info) {
        if (qrModalPollTimer) { clearInterval(qrModalPollTimer); qrModalPollTimer = null; }
        document.getElementById('qrModalOrderCode').textContent = '#' + info.code;
        document.getElementById('qrModalImg').src = info.url;
        document.getElementById('qrModalAmountLabel').textContent = info.isPartial ? 'Số tiền còn thiếu cần bù:' : 'Số tiền cần chuyển:';
        document.getElementById('qrModalAmount').textContent = Math.round(info.amount).toLocaleString('vi-VN') + 'đ';
        document.getElementById('qrModalMemo').textContent = info.memo;
        const banner = document.getElementById('qrModalStatusBanner');
        if (info.isPartial) {
            banner.className = 'text-xs px-3 py-2 rounded-xl bg-orange-50 border border-orange-300 text-orange-900 text-center font-semibold';
            banner.textContent = 'Đã nhận ' + Math.round(info.paid).toLocaleString('vi-VN') + 'đ / ' + Math.round(info.final).toLocaleString('vi-VN') + 'đ — Quét mã QR bên dưới để bù phần thiếu!';
        } else {
            banner.className = 'text-xs px-3 py-2 rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-center font-medium';
            banner.textContent = 'Đang chờ tự động đối soát tiền vào (tự làm mới mỗi 5 giây)...';
        }
        document.getElementById('paymentQrModal').classList.remove('hidden');

        if (info.phone) {
            qrModalPollTimer = setInterval(async () => {
                try {
                    const res = await fetch('order_status.php?order_code=' + encodeURIComponent(info.code) + '&phone=' + encodeURIComponent(info.phone));
                    if (!res.ok) return;
                    const d = await res.json();
                    if (!d.ok) return;
                    if (d.reconcile_state === 'PAID' || d.reconcile_state === 'OVERPAID') {
                        clearInterval(qrModalPollTimer);
                        qrModalPollTimer = null;
                        banner.className = 'text-xs px-3 py-2 rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-center font-semibold';
                        banner.textContent = d.reconcile_state === 'OVERPAID'
                            ? 'Đã xác nhận thanh toán! Tiền thừa ' + Math.round(d.overpaid_amount).toLocaleString('vi-VN') + 'đ sẽ được hoàn lại.'
                            : 'Đã nhận đủ tiền và tự động xác nhận thanh toán! Tải lại trang để xem.';
                    } else if (d.reconcile_state === 'PARTIAL_PAID') {
                        banner.className = 'text-xs px-3 py-2 rounded-xl bg-orange-50 border border-orange-300 text-orange-900 text-center font-semibold';
                        banner.textContent = 'Đã nhận ' + Math.round(d.paid_amount).toLocaleString('vi-VN') + 'đ — Còn thiếu ' + Math.round(d.remaining_amount).toLocaleString('vi-VN') + 'đ (mã QR đã cập nhật)!';
                        document.getElementById('qrModalAmount').textContent = Math.round(d.remaining_amount).toLocaleString('vi-VN') + 'đ';
                        document.getElementById('qrModalImg').src = d.qr_url;
                    } else if (d.reconcile_state === 'CANCEL_PENDING') {
                        clearInterval(qrModalPollTimer);
                        qrModalPollTimer = null;
                        banner.className = 'text-xs px-3 py-2 rounded-xl bg-purple-50 border border-purple-300 text-purple-900 text-center font-semibold';
                        banner.textContent = 'Đơn hàng đang chờ Quản trị viên xác nhận hủy.';
                    }
                } catch (e) {}
            }, 5000);
        }
    }
    function closePaymentQrModal() {
        if (qrModalPollTimer) { clearInterval(qrModalPollTimer); qrModalPollTimer = null; }
        document.getElementById('paymentQrModal').classList.add('hidden');
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
