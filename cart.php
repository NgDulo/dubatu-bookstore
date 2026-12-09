<?php
// File: cart.php — Giỏ hàng chọn lọc (tích chọn sản phẩm, kiểm tra tồn kho, áp dụng mã giảm giá)
require_once __DIR__ . '/config/db.php';

// Luôn đồng bộ giá và tồn kho mới nhất từ CSDL
refreshCartItemsFromDb($conn);

// 1. Đồng bộ trạng thái tích chọn qua AJAX
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'sync_selection') {
    header("Content-Type: application/json; charset=UTF-8");
    if (!verifyCsrfToken()) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'CSRF invalid']);
        exit;
    }
    $selectedIds = json_decode($_POST['selected_ids'] ?? '[]', true);
    if (!is_array($selectedIds)) $selectedIds = [];
    $selectedMap = array_flip(array_map('intval', $selectedIds));

    foreach ($_SESSION['cart'] as $id => $item) {
        $canSelect = ((int)($item['stock'] ?? 0) > 0);
        $_SESSION['cart'][$id]['selected'] = ($canSelect && isset($selectedMap[(int)$id]));
    }
    syncCartToDb($conn);
    echo json_encode(['status' => 'ok']);
    exit;
}

// 2. Xử lý các form POST (cập nhật số lượng, xóa chọn lọc, tiến hành thanh toán)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        header("Location: cart.php?err=csrf");
        exit;
    }

    $formAction = $_POST['form_action'] ?? '';

    if ($formAction === 'delete_selected') {
        foreach ($_SESSION['cart'] as $id => $item) {
            if (!empty($item['selected'])) {
                unset($_SESSION['cart'][$id]);
            }
        }
        syncCartToDb($conn);
        header("Location: cart.php");
        exit;
    }

    if ($formAction === 'proceed_checkout') {
        $selectedIds = array_map('intval', $_POST['selected_ids'] ?? []);
        $selectedMap = array_flip($selectedIds);

        foreach ($_SESSION['cart'] as $id => $item) {
            $canSelect = ((int)($item['stock'] ?? 0) > 0);
            $_SESSION['cart'][$id]['selected'] = ($canSelect && isset($selectedMap[(int)$id]));
        }
        syncCartToDb($conn);

        if (empty(getSelectedCartItems())) {
            header("Location: cart.php?err=no_selection");
            exit;
        }
        header("Location: checkout.php");
        exit;
    }

    if ($formAction === 'item_action') {
        $act = $_POST['item_act'] ?? '';
        $id  = intval($_POST['item_id'] ?? 0);
        $warn = '';

        if (isset($_SESSION['cart'][$id])) {
            if ($act === 'inc') {
                $stmt = $conn->prepare("SELECT stock FROM books WHERE book_id = ?");
                $stmt->execute([$id]);
                $dbStock = (int)$stmt->fetchColumn();
                $_SESSION['cart'][$id]['stock'] = $dbStock;
                if ($dbStock <= 0) {
                    $_SESSION['cart'][$id]['selected'] = false;
                    $warn = 'out_of_stock';
                } elseif ($_SESSION['cart'][$id]['qty'] < $dbStock) {
                    $_SESSION['cart'][$id]['qty']++;
                    $_SESSION['cart'][$id]['selected'] = true;
                } else {
                    $warn = 'stock_limit';
                }
            } elseif ($act === 'dec') {
                $_SESSION['cart'][$id]['qty']--;
                if ($_SESSION['cart'][$id]['qty'] <= 0) {
                    unset($_SESSION['cart'][$id]);
                }
            } elseif ($act === 'remove') {
                unset($_SESSION['cart'][$id]);
            }
            syncCartToDb($conn);
        }
        header("Location: cart.php" . ($warn ? "?warn={$warn}" : ""));
        exit;
    }
}

// 3. Bỏ mã giảm giá nếu khách bấm Gỡ mã
if (isset($_GET['clear_voucher'])) {
    unset($_SESSION['applied_voucher']);
    header("Location: cart.php");
    exit;
}

// 4. Tính tạm tính CHỈ cho các sản phẩm đang được tích chọn
$subTotal      = 0;
$selectedCount = 0;
$selectedQty   = 0;
$totalCartRows = count($_SESSION['cart']);
$selectableRows = 0;

foreach ($_SESSION['cart'] as $item) {
    $inStock = ((int)($item['stock'] ?? 0) > 0);
    if ($inStock) $selectableRows++;
    if (!empty($item['selected']) && $inStock) {
        $subTotal += $item['price'] * $item['qty'];
        $selectedCount++;
        $selectedQty += (int)$item['qty'];
    }
}

// 5. Lấy danh sách mã khuyến mãi đang hoạt động từ CSDL
$activePromos = $conn->query("
    SELECT * FROM promotions
    WHERE is_active = 1 AND end_date >= CURDATE()
    ORDER BY first_order_only DESC, min_order_value ASC
")->fetchAll();

// 6. Kiểm tra và tính mã giảm giá
$voucherCode    = strtoupper(trim($_GET['apply'] ?? ($_SESSION['applied_voucher']['code'] ?? '')));
$discountAmount = 0;
$voucherMsg     = '';
$voucherOk      = false;
$promoData      = null;

if ($voucherCode !== '') {
    $stmt = $conn->prepare("SELECT * FROM promotions WHERE promo_code = ? AND is_active = 1 AND end_date >= CURDATE()");
    $stmt->execute([$voucherCode]);
    $promo = $stmt->fetch();

    if (!$promo) {
        unset($_SESSION['applied_voucher']);
        $voucherMsg = "Mã giảm giá \"{$voucherCode}\" không tồn tại hoặc đã hết hạn.";
    } else {
        $alreadyOrdered = false;
        if (!empty($promo['first_order_only']) && isLoggedIn()) {
            $u = currentUser();
            $chk = $conn->prepare("SELECT COUNT(*) FROM orders WHERE (user_id = ?" . (!empty($u['phone']) ? " OR customer_phone = ?" : "") . ") AND payment_status != 'Đã hủy'");
            $chk->execute(!empty($u['phone']) ? [$u['user_id'], $u['phone']] : [$u['user_id']]);
            $alreadyOrdered = ((int)$chk->fetchColumn() > 0);
        }

        if ($alreadyOrdered) {
            unset($_SESSION['applied_voucher']);
            $voucherMsg = "Mã {$voucherCode} chỉ áp dụng cho đơn hàng đầu tiên của bạn.";
        } elseif ($subTotal <= 0) {
            unset($_SESSION['applied_voucher']);
            $voucherMsg = "Hãy tích chọn sản phẩm muốn mua để áp dụng mã {$voucherCode}.";
        } elseif ($subTotal < floatval($promo['min_order_value'])) {
            unset($_SESSION['applied_voucher']);
            $voucherMsg = "Tổng tiền các sản phẩm đã chọn cần tối thiểu " . formatVND($promo['min_order_value']) . " để dùng mã {$voucherCode}.";
        } else {
            $discountAmount = round($subTotal * ($promo['discount_percent'] / 100));
            if ($discountAmount > floatval($promo['max_discount'])) {
                $discountAmount = floatval($promo['max_discount']);
            }
            $_SESSION['applied_voucher'] = ['code' => $voucherCode, 'discount' => $discountAmount];
            $voucherOk = true;
            $voucherMsg = "Đã áp dụng mã {$voucherCode}: giảm " . formatVND($discountAmount);
            $promoData = [
                'percent' => (int)$promo['discount_percent'],
                'max'     => (float)$promo['max_discount'],
                'min'     => (float)$promo['min_order_value'],
                'code'    => $promo['promo_code']
            ];
        }
    }
}

$finalTotal = max(0, $subTotal - $discountAmount);
$allChecked = ($selectableRows > 0 && $selectedCount === $selectableRows);

$pageTitle = 'Giỏ hàng';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-7xl mx-auto px-4 py-8 space-y-6 w-full">

    <!-- Tiêu đề + tiến trình đặt hàng -->
    <div class="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-4 border-b border-sand">
        <div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">Giỏ hàng của bạn</h1>
            <p class="text-xs sm:text-sm text-stone-500 mt-1">
                Tích chọn những đầu sách muốn đặt mua, áp dụng mã ưu đãi rồi nhấn <strong>Mua hàng</strong>.
            </p>
        </div>

        <div class="flex items-center gap-2 text-xs">
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-forest text-white font-semibold">
                <span>1</span> Giỏ hàng
            </span>
            <i class="fa-solid fa-chevron-right text-[10px] text-stone-400"></i>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-linen text-stone-500 font-medium">
                <span>2</span> Giao hàng &amp; Thanh toán
            </span>
            <i class="fa-solid fa-chevron-right text-[10px] text-stone-400"></i>
            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-linen text-stone-500 font-medium">
                <span>3</span> Hoàn tất
            </span>
        </div>
    </div>

    <!-- Thông báo lỗi / cảnh báo tồn kho -->
    <?php if (($_GET['err'] ?? '') === 'no_selection'): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation text-rose-600"></i>
            <span>Bạn chưa tích chọn sản phẩm nào để đặt mua. Vui lòng chọn ít nhất 1 sản phẩm.</span>
        </div>
    <?php elseif (($_GET['warn'] ?? '') === 'stock_limit'): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-900 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-triangle-exclamation text-amber-600"></i>
            <span>Số lượng đã đạt tối đa tồn kho hiện có của sản phẩm này.</span>
        </div>
    <?php elseif (($_GET['warn'] ?? '') === 'out_of_stock'): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation text-rose-600"></i>
            <span>Sản phẩm vừa hết hàng trong kho nên không thể tăng thêm.</span>
        </div>
    <?php endif; ?>

    <?php if (empty($_SESSION['cart'])): ?>
        <div class="bg-white border border-sand rounded-2xl p-14 text-center space-y-4">
            <div class="w-16 h-16 mx-auto rounded-full bg-linen text-stone-400 flex items-center justify-center text-2xl">
                <i class="fa-solid fa-bag-shopping"></i>
            </div>
            <h2 class="font-serif-editorial text-xl font-bold text-ink">Giỏ hàng đang trống</h2>
            <p class="text-xs sm:text-sm text-stone-500 max-w-md mx-auto">
                Hãy dạo một vòng tủ sách DUBATU để chọn những cuốn sách ưng ý cho tủ sách của bạn.
            </p>
            <a href="category.php"
               class="inline-flex items-center gap-2 bg-forest hover:bg-forest-hover text-white px-6 py-2.5 rounded-lg font-semibold text-xs transition">
                <span>Khám phá tủ sách</span>
                <i class="fa-solid fa-arrow-right text-[11px]"></i>
            </a>
        </div>
    <?php else: ?>
        <!-- Form ẩn dùng cho tăng/giảm/xóa từng sản phẩm bằng POST + CSRF -->
        <form id="singleItemActionForm" method="POST" action="cart.php" class="hidden">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" value="item_action">
            <input type="hidden" name="item_act" id="singleItemAct" value="">
            <input type="hidden" name="item_id" id="singleItemId" value="">
        </form>

        <form id="cartMainForm" method="POST" action="cart.php" class="space-y-5">
            <?= csrfField() ?>
            <input type="hidden" name="form_action" id="formActionInput" value="proceed_checkout">

            <!-- Tiêu đề bảng -->
            <div class="bg-linen/80 border border-sand rounded-xl px-5 py-3 grid grid-cols-12 items-center text-xs font-semibold text-stone-600">
                <div class="col-span-6 sm:col-span-5 flex items-center gap-3">
                    <input type="checkbox" id="selectAllTop" <?= $allChecked ? 'checked' : '' ?>
                           onchange="toggleSelectAll(this.checked)"
                           class="w-4 h-4 accent-[#1B4332] rounded cursor-pointer">
                    <label for="selectAllTop" class="cursor-pointer text-ink">Sản phẩm (<?= $totalCartRows ?>)</label>
                </div>
                <div class="hidden sm:block sm:col-span-2 text-center">Đơn giá</div>
                <div class="col-span-3 sm:col-span-2 text-center">Số lượng</div>
                <div class="hidden sm:block sm:col-span-2 text-right">Thành tiền</div>
                <div class="col-span-3 sm:col-span-1 text-right">Thao tác</div>
            </div>

            <!-- Danh sách sản phẩm trong giỏ -->
            <div class="bg-white border border-sand rounded-2xl divide-y divide-sand/80 overflow-hidden shadow-xs">
                <?php foreach ($_SESSION['cart'] as $id => $item):
                    $stock     = (int)($item['stock'] ?? 0);
                    $inStock   = ($stock > 0);
                    $isChecked = ($inStock && !empty($item['selected']));
                    $rowTotal  = $item['price'] * $item['qty'];
                ?>
                    <div id="row-<?= (int)$id ?>"
                         class="px-5 py-4 grid grid-cols-12 items-center gap-3 transition <?= $isChecked ? 'bg-forest-soft/25' : ($inStock ? '' : 'bg-stone-50 opacity-70') ?>">

                        <!-- Checkbox + Bìa sách + Tên -->
                        <div class="col-span-6 sm:col-span-5 flex items-center gap-3.5 pr-2">
                            <input type="checkbox"
                                   name="selected_ids[]"
                                   value="<?= (int)$id ?>"
                                   data-id="<?= (int)$id ?>"
                                   data-price="<?= (float)$item['price'] ?>"
                                   data-qty="<?= (int)$item['qty'] ?>"
                                   <?= $isChecked ? 'checked' : '' ?>
                                   <?= !$inStock ? 'disabled' : '' ?>
                                   onchange="onItemCheckChange()"
                                   class="item-checkbox w-4 h-4 accent-[#1B4332] rounded cursor-pointer shrink-0 disabled:cursor-not-allowed">

                            <a href="book-detail.php?id=<?= (int)$id ?>" class="shrink-0 w-12 sm:w-14">
                                <div class="book-cover-frame w-full bg-stone-200">
                                    <img src="<?= htmlspecialchars($item['image']) ?>" alt="" class="w-full h-full object-cover">
                                </div>
                            </a>

                            <div class="min-w-0 space-y-0.5">
                                <a href="book-detail.php?id=<?= (int)$id ?>"
                                   class="font-semibold text-ink text-xs sm:text-sm line-clamp-2 hover:text-forest transition">
                                    <?= htmlspecialchars($item['title']) ?>
                                </a>
                                <?php if (!empty($item['author'])): ?>
                                    <div class="text-[11px] text-stone-500 truncate"><?= htmlspecialchars($item['author']) ?></div>
                                <?php endif; ?>
                                <div class="sm:hidden text-terracotta font-bold text-xs">
                                    <?= formatVND($item['price']) ?>
                                </div>
                                <?php if (!$inStock): ?>
                                    <span class="inline-block text-[10px] font-semibold text-rose-700 bg-rose-50 border border-rose-200 px-2 py-0.5 rounded">
                                        Tạm hết hàng
                                    </span>
                                <?php elseif ($stock <= 10): ?>
                                    <div class="text-[10px] text-amber-700">Chỉ còn <?= $stock ?> cuốn trong kho</div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Đơn giá -->
                        <div class="hidden sm:block sm:col-span-2 text-center text-xs">
                            <div class="font-semibold text-ink"><?= formatVND($item['price']) ?></div>
                            <?php if (!empty($item['list_price']) && (float)$item['list_price'] > (float)$item['price']): ?>
                                <div class="text-[11px] text-stone-400 line-through"><?= formatVND($item['list_price']) ?></div>
                            <?php endif; ?>
                        </div>

                        <!-- Tăng / Giảm số lượng -->
                        <div class="col-span-3 sm:col-span-2 flex justify-center">
                            <div class="inline-flex items-center border border-[#D4CBB9] rounded-lg overflow-hidden bg-white text-xs">
                                <button type="button" onclick="submitItemAction('dec', <?= (int)$id ?>)"
                                        class="w-7 h-7 hover:bg-linen text-stone-700 font-bold transition">−</button>
                                <span class="w-8 text-center font-semibold text-ink"><?= (int)$item['qty'] ?></span>
                                <button type="button" onclick="submitItemAction('inc', <?= (int)$id ?>)"
                                        <?= (!$inStock || (int)$item['qty'] >= $stock) ? 'disabled title="Đã đạt giới hạn tồn kho"' : '' ?>
                                        class="w-7 h-7 hover:bg-linen text-stone-700 font-bold transition disabled:opacity-35 disabled:cursor-not-allowed">+</button>
                            </div>
                        </div>

                        <!-- Thành tiền -->
                        <div id="row-total-<?= (int)$id ?>"
                             class="hidden sm:block sm:col-span-2 text-right font-bold text-sm <?= $isChecked ? 'text-terracotta' : 'text-stone-400' ?>">
                            <?= formatVND($rowTotal) ?>
                        </div>

                        <!-- Xóa -->
                        <div class="col-span-3 sm:col-span-1 text-right">
                            <button type="button" onclick="submitItemAction('remove', <?= (int)$id ?>)"
                                    class="text-xs text-stone-400 hover:text-terracotta font-medium transition" title="Xóa khỏi giỏ">
                                <i class="fa-regular fa-trash-can sm:mr-1"></i><span class="hidden sm:inline">Xóa</span>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Khu vực Voucher & Thanh tổng kết dính dưới đáy -->
            <div class="bg-white/95 backdrop-blur-md border border-[#D8CFC0] rounded-2xl p-5 shadow-[0_-4px_24px_-12px_rgba(31,29,26,0.14)] sticky bottom-3 z-30 space-y-4">

                <!-- Thanh áp dụng mã giảm giá -->
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pb-3.5 border-b border-sand text-xs">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="font-semibold text-ink inline-flex items-center gap-1.5">
                            <i class="fa-solid fa-ticket text-terracotta"></i> Mã ưu đãi:
                        </span>
                        <?php foreach ($activePromos as $ap):
                            $isApplied = ($voucherOk && $voucherCode === $ap['promo_code']);
                        ?>
                            <a href="cart.php?apply=<?= urlencode($ap['promo_code']) ?>"
                               class="px-2.5 py-1 rounded-md font-mono-code font-semibold border transition <?= $isApplied ? 'bg-forest text-white border-forest' : 'bg-paper text-stone-700 border-sand hover:border-forest hover:text-forest' ?>"
                               title="<?= htmlspecialchars($ap['title']) ?>">
                                <?= htmlspecialchars($ap['promo_code']) ?> (-<?= (int)$ap['discount_percent'] ?>%)
                            </a>
                        <?php endforeach; ?>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <input id="voucherInput" type="text" value="<?= htmlspecialchars($voucherCode) ?>"
                               placeholder="Nhập mã giảm giá..."
                               class="bg-paper border border-[#D4CBB9] focus:border-forest rounded-lg px-3 py-1.5 text-xs text-ink uppercase font-mono-code focus:outline-none w-44">
                        <button type="button" onclick="applyVoucherRedirect()"
                                class="bg-forest hover:bg-forest-hover text-white font-semibold px-3.5 py-1.5 rounded-lg text-xs transition">
                            Áp dụng
                        </button>
                        <?php if ($voucherCode !== ''): ?>
                            <a href="cart.php?clear_voucher=1" class="text-stone-400 hover:text-terracotta px-1.5 py-1 text-xs" title="Gỡ mã">
                                <i class="fa-solid fa-xmark"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if ($voucherMsg): ?>
                    <div id="voucherStatusText"
                         class="text-xs font-medium flex items-center gap-2 px-3 py-2 rounded-lg <?= $voucherOk ? 'bg-forest-soft text-forest' : 'bg-amber-50 text-amber-800' ?>">
                        <i class="fa-solid <?= $voucherOk ? 'fa-circle-check' : 'fa-circle-info' ?>"></i>
                        <span><?= htmlspecialchars($voucherMsg) ?></span>
                    </div>
                <?php endif; ?>

                <!-- Tổng kết & Nút mua hàng -->
                <div class="flex flex-wrap items-center justify-between gap-4 text-xs">
                    <div class="flex items-center gap-4">
                        <label class="inline-flex items-center gap-2 cursor-pointer font-semibold text-ink">
                            <input type="checkbox" id="selectAllBottom" <?= $allChecked ? 'checked' : '' ?>
                                   onchange="toggleSelectAll(this.checked)"
                                   class="w-4 h-4 accent-[#1B4332] rounded cursor-pointer">
                            <span>Chọn tất cả (<?= $totalCartRows ?>)</span>
                        </label>

                        <button type="button" onclick="submitBulkDelete()"
                                class="text-stone-500 hover:text-terracotta font-medium transition">
                            Xóa mục đã chọn
                        </button>

                        <a href="category.php" class="hidden sm:inline text-forest hover:underline font-medium">
                            + Tiếp tục chọn sách
                        </a>
                    </div>

                    <div class="flex flex-wrap items-center gap-5 ml-auto">
                        <div class="text-right space-y-0.5">
                            <div class="text-stone-600">
                                Tổng thanh toán (<span id="selectedCountText" class="font-bold text-ink"><?= $selectedCount ?></span> sản phẩm):
                                <span id="finalTotalText" class="text-xl sm:text-2xl font-bold text-terracotta ml-1"><?= formatVND($finalTotal) ?></span>
                            </div>
                            <div class="text-[11px] text-stone-500">
                                Tạm tính: <span id="subTotalText" class="text-ink font-medium"><?= formatVND($subTotal) ?></span>
                                · Giảm giá: <span id="discountText" class="text-forest font-semibold">-<?= formatVND($discountAmount) ?></span>
                            </div>
                        </div>

                        <button type="button" id="checkoutBtn" onclick="submitCheckout()"
                                class="bg-terracotta hover:bg-terracotta-hover text-white font-semibold px-7 py-3 rounded-xl text-xs sm:text-sm transition shadow-sm">
                            Mua hàng (<span id="btnCountText"><?= $selectedCount ?></span>)
                        </button>
                    </div>
                </div>
            </div>
        </form>
    <?php endif; ?>
</main>

<script>
    const activePromo = <?= json_encode($promoData) ?>;

    function formatVND(n) {
        return Math.round(n).toLocaleString('vi-VN') + 'đ';
    }

    function submitItemAction(act, id) {
        document.getElementById('singleItemAct').value = act;
        document.getElementById('singleItemId').value = id;
        document.getElementById('singleItemActionForm').submit();
    }

    function toggleSelectAll(checked) {
        document.querySelectorAll('.item-checkbox:not(:disabled)').forEach(cb => {
            cb.checked = checked;
        });
        const topCb = document.getElementById('selectAllTop');
        const botCb = document.getElementById('selectAllBottom');
        if (topCb) topCb.checked = checked;
        if (botCb) botCb.checked = checked;
        onItemCheckChange();
    }

    function onItemCheckChange() {
        const checkboxes = Array.from(document.querySelectorAll('.item-checkbox:not(:disabled)'));
        let subTotal = 0;
        let selectedCount = 0;
        const selectedIds = [];

        checkboxes.forEach(cb => {
            const id = cb.dataset.id;
            const row = document.getElementById('row-' + id);
            const rowTotalEl = document.getElementById('row-total-' + id);

            if (cb.checked) {
                selectedCount++;
                selectedIds.push(id);
                subTotal += parseFloat(cb.dataset.price) * parseInt(cb.dataset.qty, 10);
                if (row) row.classList.add('bg-forest-soft/25');
                if (rowTotalEl) {
                    rowTotalEl.classList.add('text-terracotta');
                    rowTotalEl.classList.remove('text-stone-400');
                }
            } else {
                if (row) row.classList.remove('bg-forest-soft/25');
                if (rowTotalEl) {
                    rowTotalEl.classList.remove('text-terracotta');
                    rowTotalEl.classList.add('text-stone-400');
                }
            }
        });

        const allChecked = checkboxes.length > 0 && selectedCount === checkboxes.length;
        const topCb = document.getElementById('selectAllTop');
        const botCb = document.getElementById('selectAllBottom');
        if (topCb) topCb.checked = allChecked;
        if (botCb) botCb.checked = allChecked;

        let discount = 0;
        if (activePromo && subTotal >= activePromo.min) {
            discount = Math.round(subTotal * (activePromo.percent / 100));
            if (discount > activePromo.max) discount = activePromo.max;
        }
        const finalTotal = Math.max(0, subTotal - discount);

        document.getElementById('selectedCountText').innerText = selectedCount;
        document.getElementById('btnCountText').innerText = selectedCount;
        document.getElementById('subTotalText').innerText = formatVND(subTotal);
        document.getElementById('discountText').innerText = '-' + formatVND(discount);
        document.getElementById('finalTotalText').innerText = formatVND(finalTotal);

        const fd = new FormData();
        fd.append('ajax_action', 'sync_selection');
        fd.append('selected_ids', JSON.stringify(selectedIds));
        fd.append('_csrf', window.DUBATU_CSRF);
        fetch('cart.php', { method: 'POST', body: fd });
    }

    function applyVoucherRedirect() {
        const code = document.getElementById('voucherInput').value.trim();
        if (!code) {
            window.location.href = 'cart.php?clear_voucher=1';
            return;
        }
        window.location.href = 'cart.php?apply=' + encodeURIComponent(code);
    }

    function submitBulkDelete() {
        const checked = document.querySelectorAll('.item-checkbox:checked').length;
        if (checked === 0) {
            showDubatuToast('Vui lòng tích chọn ít nhất 1 sản phẩm để xóa.', true);
            return;
        }
        if (confirm('Xóa ' + checked + ' sản phẩm đã chọn khỏi giỏ hàng?')) {
            document.getElementById('formActionInput').value = 'delete_selected';
            document.getElementById('cartMainForm').submit();
        }
    }

    function submitCheckout() {
        const checked = document.querySelectorAll('.item-checkbox:checked').length;
        if (checked === 0) {
            showDubatuToast('Vui lòng tích chọn ít nhất 1 sản phẩm để mua hàng.', true);
            return;
        }
        document.getElementById('formActionInput').value = 'proceed_checkout';
        document.getElementById('cartMainForm').submit();
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
