<?php
// File: orders.php — Tra cứu & lịch sử đơn hàng (hiển thị chi tiết sách, modal VietQR & hủy đơn hoàn kho)
require_once __DIR__ . '/config/db.php';

$user        = currentUser();
$searchCode  = strtoupper(trim($_GET['order_code'] ?? ($_POST['lookup_code'] ?? '')));
$searchPhone = trim($_GET['phone'] ?? ($_POST['lookup_phone'] ?? ''));
$flashMsg    = '';
$flashErr    = '';

// Xử lý khách hàng tự hủy đơn khi đang ở trạng thái chờ thanh toán / COD (BR-06: hoàn tồn kho)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_order') {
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

            // Kiểm tra quyền sở hữu đơn hàng (NFR-06)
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

            if (!in_array($ord['payment_status'], ['Chờ quét VietQR', 'Thanh toán COD'], true)) {
                throw new Exception("Chỉ có thể hủy đơn khi đơn chưa được xác nhận thanh toán hoặc chưa bàn giao vận chuyển.");
            }

            $conn->prepare("UPDATE orders SET payment_status = 'Đã hủy' WHERE order_id = ?")->execute([$cancelOrderId]);
            restoreOrderStock($conn, $cancelOrderId);
            $conn->commit();
            $flashMsg = "Đã hủy đơn hàng #{$ord['order_code']} và hoàn lại tồn kho.";
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $flashErr = $e->getMessage();
        }
    }
}

$orders = [];
$didLookup = ($searchCode !== '' || $searchPhone !== '');
if ($searchCode !== '' && $searchPhone !== '') {
    $stmt = $conn->prepare("SELECT * FROM orders WHERE order_code = ? AND customer_phone = ? ORDER BY created_at DESC");
    $stmt->execute([$searchCode, $searchPhone]);
    $orders = $stmt->fetchAll();
} elseif (!$didLookup && isAdmin()) {
    $orders = $conn->query("SELECT * FROM orders ORDER BY created_at DESC LIMIT 20")->fetchAll();
} elseif (!$didLookup && $user) {
    if (!empty($user['phone'])) {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE user_id = ? OR customer_phone = ? ORDER BY created_at DESC");
        $stmt->execute([$user['user_id'], $user['phone']]);
    } else {
        $stmt = $conn->prepare("SELECT * FROM orders WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->execute([$user['user_id']]);
    }
    $orders = $stmt->fetchAll();
}

// Nạp chi tiết danh sách sách trong từng đơn hàng (order_items)
$orderItemsMap = [];
if (!empty($orders)) {
    $orderIds = array_map(fn($o) => (int)$o['order_id'], $orders);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itStmt = $conn->prepare("
        SELECT oi.*, b.title, b.image_url, b.author
        FROM order_items oi
        LEFT JOIN books b ON oi.book_id = b.book_id
        WHERE oi.order_id IN ({$placeholders})
        ORDER BY oi.item_id ASC
    ");
    $itStmt->execute($orderIds);
    foreach ($itStmt->fetchAll() as $row) {
        $orderItemsMap[(int)$row['order_id']][] = $row;
    }
}

$pageTitle = 'Tra cứu & Lịch sử đơn hàng';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-6xl mx-auto px-4 py-8 space-y-6 w-full">

    <div class="flex flex-wrap items-end justify-between gap-4 pb-4 border-b border-sand">
        <div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">Tra cứu &amp; Lịch sử đơn hàng</h1>
            <p class="text-xs sm:text-sm text-stone-500 mt-1">
                Kiểm tra trạng thái giao hàng, xem lại chi tiết sách đã mua hoặc mở lại mã VietQR để thanh toán.
            </p>
        </div>
        <?php if (isAdmin()): ?>
            <a href="admin.php" class="bg-forest hover:bg-forest-hover text-white px-4 py-2 rounded-lg text-xs font-semibold transition">
                Mở trang Quản trị <i class="fa-solid fa-arrow-right text-[10px] ml-1"></i>
            </a>
        <?php endif; ?>
    </div>

    <!-- Form tra cứu bảo mật cho khách vãng lai (Mã đơn + SĐT theo NFR-06) -->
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
                $canCancel = in_array($o['payment_status'], ['Chờ quét VietQR', 'Thanh toán COD'], true);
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
                                Phương thức: <strong class="text-ink"><?= $o['payment_method'] === 'VIETQR' ? 'VietQR NAPAS' : 'COD' ?></strong>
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
                            </div>

                            <div class="flex flex-wrap items-center gap-3 md:justify-end">
                                <div class="text-right mr-2">
                                    <div class="text-[11px] text-stone-500">Tổng thanh toán</div>
                                    <div class="text-lg font-bold text-terracotta"><?= formatVND($o['final_amount']) ?></div>
                                </div>

                                <?php if (!empty($o['vietqr_url']) && $o['payment_method'] === 'VIETQR' && $o['payment_status'] === 'Chờ quét VietQR'): ?>
                                    <button type="button"
                                            onclick='openVietQrModal(<?= json_encode([
                                                "code"   => $o["order_code"],
                                                "url"    => $o["vietqr_url"],
                                                "amount" => (float)$o["final_amount"],
                                                "memo"   => "THANH TOAN " . $o["order_code"],
                                            ]) ?>)'
                                            class="bg-forest hover:bg-forest-hover text-white px-3.5 py-2 rounded-lg font-semibold inline-flex items-center gap-1.5 transition">
                                        <i class="fa-solid fa-qrcode"></i> Quét VietQR
                                    </button>
                                <?php endif; ?>

                                <?php if ($canCancel): ?>
                                    <form method="POST" onsubmit="return confirm('Bạn chắc chắn muốn hủy đơn hàng #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?>?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="cancel_order">
                                        <input type="hidden" name="order_id" value="<?= $oid ?>">
                                        <input type="hidden" name="lookup_code" value="<?= htmlspecialchars($searchCode) ?>">
                                        <input type="hidden" name="lookup_phone" value="<?= htmlspecialchars($searchPhone) ?>">
                                        <button type="submit"
                                                class="border border-rose-200 text-rose-700 hover:bg-rose-50 px-3.5 py-2 rounded-lg font-semibold transition">
                                            Hủy đơn
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>

<!-- Modal hiển thị mã VietQR trực tiếp -->
<div id="vietQrModal" onclick="if(event.target===this) closeVietQrModal()"
     class="hidden fixed inset-0 z-50 bg-ink/60 backdrop-blur-xs flex items-center justify-center p-4">
    <div class="bg-white border border-sand rounded-2xl max-w-md w-full p-6 space-y-4 shadow-2xl">
        <div class="flex items-center justify-between">
            <h3 class="font-serif-editorial font-bold text-base text-ink">
                Thanh toán VietQR · <span id="qrModalOrderCode" class="font-mono-code text-terracotta"></span>
            </h3>
            <button type="button" onclick="closeVietQrModal()" class="w-8 h-8 rounded-lg hover:bg-linen text-stone-500 flex items-center justify-center">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="text-center p-3 bg-paper border border-sand rounded-xl">
            <img id="qrModalImg" src="" alt="VietQR" class="w-60 h-auto mx-auto rounded-lg">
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
            <div class="flex justify-between"><span class="text-stone-500">Số tiền:</span><strong id="qrModalAmount" class="text-terracotta text-sm"></strong></div>
            <div class="flex justify-between items-center pt-1.5 border-t border-sand">
                <span class="text-stone-500">Nội dung CK:</span>
                <span class="inline-flex items-center gap-1.5">
                    <strong id="qrModalMemo" class="font-mono-code text-amber-800"></strong>
                    <button type="button" onclick="copyTextValue(document.getElementById('qrModalMemo').textContent, 'nội dung chuyển khoản')" class="text-stone-400 hover:text-forest"><i class="fa-regular fa-copy"></i></button>
                </span>
            </div>
        </div>

        <button type="button" onclick="closeVietQrModal()"
                class="w-full py-2.5 rounded-lg bg-forest hover:bg-forest-hover text-white text-xs font-semibold transition">
            Đóng lại
        </button>
    </div>
</div>

<script>
    function openVietQrModal(info) {
        document.getElementById('qrModalOrderCode').textContent = '#' + info.code;
        document.getElementById('qrModalImg').src = info.url;
        document.getElementById('qrModalAmount').textContent = Math.round(info.amount).toLocaleString('vi-VN') + 'đ';
        document.getElementById('qrModalMemo').textContent = info.memo;
        document.getElementById('vietQrModal').classList.remove('hidden');
    }
    function closeVietQrModal() {
        document.getElementById('vietQrModal').classList.add('hidden');
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
