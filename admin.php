<?php
// File: admin.php — Trung tâm quản trị Nhà Sách DUBATU (Đơn hàng + Hoàn tồn kho BR-06, CRUD Sách, CRUD Voucher, Thành viên)
require_once __DIR__ . '/config/db.php';

if (!isAdmin()) {
    header("Location: login.php");
    exit;
}

$activeTab = $_GET['tab'] ?? 'orders';
if (!in_array($activeTab, ['orders', 'reconcile', 'books', 'promos', 'users'], true)) {
    $activeTab = 'orders';
}

$msg = '';
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $err = "Phiên làm việc đã hết hạn. Vui lòng tải lại trang.";
    } else {
        $formType = $_POST['form_type'] ?? '';

        try {
            // 1. CẬP NHẬT TRẠNG THÁI ĐƠN HÀNG (CÓ HOÀN TỒN KHO KHI HỦY THEO BR-06)
            if ($formType === 'update_order') {
                $activeTab = 'orders';
                $oid       = intval($_POST['order_id'] ?? 0);
                $newStatus = trim($_POST['payment_status'] ?? '');
                $allowed   = ['Chờ quét VietQR', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao', 'Hoàn tất', 'Đã hủy'];

                if (!in_array($newStatus, $allowed, true)) {
                    throw new Exception("Trạng thái đơn hàng không hợp lệ.");
                }

                $conn->beginTransaction();
                $lockOrd = $conn->prepare("SELECT order_id, order_code, payment_status FROM orders WHERE order_id = ? FOR UPDATE");
                $lockOrd->execute([$oid]);
                $ord = $lockOrd->fetch();

                if (!$ord) {
                    throw new Exception("Không tìm thấy đơn hàng.");
                }
                $oldStatus = $ord['payment_status'];

                if ($oldStatus === $newStatus) {
                    $conn->rollBack();
                    $msg = "Đơn #{$ord['order_code']} đã ở trạng thái '{$newStatus}'.";
                } elseif (in_array($oldStatus, ['Đã hủy', 'Hoàn tất'], true)) {
                    throw new Exception("Đơn #{$ord['order_code']} đã ở trạng thái kết thúc ('{$oldStatus}'), không thể thay đổi ngược lại.");
                } else {
                    $conn->prepare("UPDATE orders SET payment_status = ? WHERE order_id = ?")->execute([$newStatus, $oid]);
                    if ($newStatus === 'Đã hủy') {
                        restoreOrderStock($conn, $oid);
                    }
                    $conn->commit();
                    $msg = "Đã cập nhật đơn #{$ord['order_code']} sang '{$newStatus}'" . ($newStatus === 'Đã hủy' ? " và tự động hoàn lại tồn kho." : ".");
                }
            }

            // 2. THÊM SÁCH MỚI
            elseif ($formType === 'add_book') {
                $activeTab = 'books';
                $price = max(0, floatval($_POST['price'] ?? 0));
                $discountPrice = max(0, floatval($_POST['discount_price'] ?? 0));
                if ($discountPrice > $price && $price > 0) {
                    throw new Exception("Giá bán không được lớn hơn giá bìa.");
                }
                $stmt = $conn->prepare("
                    INSERT INTO books (category_id, isbn, title, author, publisher, publish_year, price, discount_price, stock, image_url, description, cover_type, page_count)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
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
                    max(1, intval($_POST['page_count'] ?: 300))
                ]);
                $msg = "Đã thêm sản phẩm \"" . trim($_POST['title']) . "\" vào kho sách.";
            }

            // 3. CẬP NHẬT SÁCH
            elseif ($formType === 'edit_book') {
                $activeTab = 'books';
                $bookId = intval($_POST['book_id'] ?? 0);
                $price = max(0, floatval($_POST['price'] ?? 0));
                $discountPrice = max(0, floatval($_POST['discount_price'] ?? 0));
                if ($discountPrice > $price && $price > 0) {
                    throw new Exception("Giá bán không được lớn hơn giá bìa.");
                }
                $stmt = $conn->prepare("
                    UPDATE books
                    SET category_id = ?, isbn = ?, title = ?, author = ?, publisher = ?, publish_year = ?,
                        price = ?, discount_price = ?, stock = ?, image_url = ?, description = ?, cover_type = ?, page_count = ?
                    WHERE book_id = ?
                ");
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
                    $bookId
                ]);
                $msg = "Đã cập nhật thông tin sản phẩm #{$bookId}.";
            }

            // 4. XÓA SÁCH (KIỂM TRA RÀNG BUỘC ĐƠN HÀNG)
            elseif ($formType === 'delete_book') {
                $activeTab = 'books';
                $bookId = intval($_POST['book_id'] ?? 0);
                $refStmt = $conn->prepare("SELECT COUNT(*) FROM order_items WHERE book_id = ?");
                $refStmt->execute([$bookId]);
                if ((int)$refStmt->fetchColumn() > 0) {
                    throw new Exception("Không thể xóa sản phẩm #{$bookId} vì đã phát sinh lịch sử đơn hàng. Bạn có thể chỉnh tồn kho về 0 để ngừng bán.");
                }
                $conn->prepare("DELETE FROM user_cart WHERE book_id = ?")->execute([$bookId]);
                $conn->prepare("DELETE FROM books WHERE book_id = ?")->execute([$bookId]);
                $msg = "Đã xóa sản phẩm #{$bookId} khỏi danh mục.";
            }

            // 5. TẠO MÃ GIẢM GIÁ MỚI
            elseif ($formType === 'add_promo') {
                $activeTab = 'promos';
                $code = strtoupper(trim($_POST['promo_code'] ?? ''));
                if ($code === '') {
                    throw new Exception("Mã khuyến mãi không được để trống.");
                }
                $dup = $conn->prepare("SELECT 1 FROM promotions WHERE promo_code = ? LIMIT 1");
                $dup->execute([$code]);
                if ($dup->fetch()) {
                    throw new Exception("Mã giảm giá '{$code}' đã tồn tại.");
                }
                $stmt = $conn->prepare("
                    INSERT INTO promotions (promo_code, title, description, discount_percent, max_discount, min_order_value, end_date, is_active, first_order_only)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?)
                ");
                $stmt->execute([
                    $code,
                    trim($_POST['title']),
                    trim($_POST['description']),
                    max(1, min(100, intval($_POST['discount_percent']))),
                    max(0, floatval($_POST['max_discount'])),
                    max(0, floatval($_POST['min_order_value'])),
                    $_POST['end_date'],
                    isset($_POST['first_order_only']) ? 1 : 0
                ]);
                $msg = "Đã tạo mã giảm giá {$code} thành công.";
            }

            // 6. BẬT / TẮT MÃ GIẢM GIÁ
            elseif ($formType === 'toggle_promo') {
                $activeTab = 'promos';
                $pid = intval($_POST['promo_id'] ?? 0);
                $conn->prepare("UPDATE promotions SET is_active = IF(is_active = 1, 0, 1) WHERE promo_id = ?")->execute([$pid]);
                $msg = "Đã đổi trạng thái hoạt động của mã giảm giá #{$pid}.";
            }

            // 7. XÓA MÃ GIẢM GIÁ
            elseif ($formType === 'delete_promo') {
                $activeTab = 'promos';
                $pid = intval($_POST['promo_id'] ?? 0);
                $conn->prepare("DELETE FROM promotions WHERE promo_id = ?")->execute([$pid]);
                $msg = "Đã xóa mã giảm giá #{$pid}.";
            }

            // 8. KIỂM THỬ / NHẬN GIAO DỊCH ĐỐI SOÁT DÒNG TIỀN (ADMIN)
            elseif ($formType === 'simulate_webhook') {
                $activeTab = 'reconcile';
                $txCode    = trim($_POST['gateway_tx_id'] ?? '') ?: ('MB' . date('YmdHis') . random_int(100, 999));
                $txAmount  = (float)($_POST['transfer_amount'] ?? 0);
                $txContent = trim($_POST['transfer_content'] ?? '');
                $res = reconcileIncomingTransfer($conn, [
                    'gateway_tx_id'    => $txCode,
                    'gateway_name'     => 'SEPAY_TEST',
                    'transfer_amount'  => $txAmount,
                    'transfer_content' => $txContent,
                    'bank_account'     => VIETQR_ACCOUNT_NO,
                    'transfer_time'    => date('Y-m-d H:i:s'),
                ]);
                if (empty($res['ok'])) {
                    throw new Exception($res['message'] ?? 'Không thể xử lý giao dịch đối soát.');
                }
                $msg = "[{$res['match_status']}] {$res['message']} (Mã GD: {$txCode})";
            }

            // 9. ĐỐI SOÁT THỦ CÔNG GIAO DỊCH BẤT THƯỜNG (GÁN MÃ ĐƠN / XÁC NHẬN THANH TOÁN)
            elseif ($formType === 'manual_reconcile_tx') {
                $activeTab = 'reconcile';
                $txId      = intval($_POST['tx_id'] ?? 0);
                $targetCode = strtoupper(trim($_POST['target_order_code'] ?? ''));

                $conn->beginTransaction();
                $txStmt = $conn->prepare("SELECT * FROM payment_transactions WHERE tx_id = ? FOR UPDATE");
                $txStmt->execute([$txId]);
                $txRow = $txStmt->fetch();
                if (!$txRow) {
                    throw new Exception("Không tìm thấy giao dịch #{$txId}.");
                }
                $ordStmt = $conn->prepare("SELECT order_id, order_code, payment_status FROM orders WHERE order_code = ? FOR UPDATE");
                $ordStmt->execute([$targetCode]);
                $ordRow = $ordStmt->fetch();
                if (!$ordRow) {
                    throw new Exception("Không tìm thấy mã đơn hàng {$targetCode}.");
                }
                if ($ordRow['payment_status'] === 'Chờ quét VietQR') {
                    $conn->prepare("UPDATE orders SET payment_status = 'Đã thanh toán' WHERE order_id = ?")->execute([$ordRow['order_id']]);
                }
                $conn->prepare("UPDATE payment_transactions SET order_id = ?, extracted_order_code = ?, match_status = 'KHOP_THANH_TOAN', note = CONCAT(note, ' | Admin đã đối soát khớp đơn #', ?) WHERE tx_id = ?")
                     ->execute([$ordRow['order_id'], $ordRow['order_code'], $ordRow['order_code'], $txId]);
                $conn->commit();
                $msg = "Đã đối soát thủ công giao dịch #{$txId} khớp vào đơn #{$ordRow['order_code']}.";
            }

        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $err = $e->getMessage();
        }
    }
}

// KPI tổng quan
$totalBooks      = (int)$conn->query("SELECT COUNT(*) FROM books")->fetchColumn();
$lowStockBooks   = (int)$conn->query("SELECT COUNT(*) FROM books WHERE stock <= 10")->fetchColumn();
$totalOrders     = (int)$conn->query("SELECT COUNT(*) FROM orders")->fetchColumn();
$pendingQrCount  = (int)$conn->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'Chờ quét VietQR'")->fetchColumn();
$totalUsers      = (int)$conn->query("SELECT COUNT(*) FROM users")->fetchColumn();
$revenue         = (float)$conn->query("SELECT COALESCE(SUM(final_amount), 0) FROM orders WHERE payment_status IN ('Đã thanh toán', 'Hoàn tất')")->fetchColumn();
$totalCashIn     = (float)$conn->query("SELECT COALESCE(SUM(transfer_amount), 0) FROM payment_transactions")->fetchColumn();
$totalTxCount    = (int)$conn->query("SELECT COUNT(*) FROM payment_transactions")->fetchColumn();
$matchedTxCount  = (int)$conn->query("SELECT COUNT(*) FROM payment_transactions WHERE match_status IN ('KHOP_THANH_TOAN', 'DU_TIEN')")->fetchColumn();
$anomalyTxCount  = (int)$conn->query("SELECT COUNT(*) FROM payment_transactions WHERE match_status IN ('THIEU_TIEN', 'KHONG_KHOP_MA')")->fetchColumn();

// Dữ liệu Tab Đối soát dòng tiền
$txFilterStatus = $_GET['tx_status'] ?? '';
$paymentTxs     = [];
$pendingQrOrders = [];
if ($activeTab === 'reconcile') {
    $tWhere = " WHERE 1=1";
    $tParams = [];
    if ($txFilterStatus !== '') {
        $tWhere .= " AND pt.match_status = ?";
        $tParams[] = $txFilterStatus;
    }
    $txStmt = $conn->prepare("
        SELECT pt.*, o.order_code AS linked_order_code, o.final_amount AS order_final_amount, o.payment_status AS order_status
        FROM payment_transactions pt
        LEFT JOIN orders o ON o.order_id = pt.order_id
        {$tWhere}
        ORDER BY pt.tx_id DESC
        LIMIT 60
    ");
    $txStmt->execute($tParams);
    $paymentTxs = $txStmt->fetchAll();

    $pendingQrOrders = $conn->query("
        SELECT order_id, order_code, customer_name, final_amount, created_at
        FROM orders
        WHERE payment_status = 'Chờ quét VietQR'
        ORDER BY created_at DESC
        LIMIT 20
    ")->fetchAll();
}

// Cây danh mục dùng cho dropdown thêm/sửa sách (không còn hardcode category_id >= 4)
$catTree = getCategoriesWithCounts($conn)['tree'];

// Dữ liệu Tab Đơn hàng
$orderFilterStatus = $_GET['status'] ?? '';
$orderSearch       = trim($_GET['oq'] ?? '');
$orders            = [];
$orderItemsMap     = [];
if ($activeTab === 'orders') {
    $oWhere = " WHERE 1=1";
    $oParams = [];
    if ($orderFilterStatus !== '') {
        $oWhere .= " AND payment_status = ?";
        $oParams[] = $orderFilterStatus;
    }
    if ($orderSearch !== '') {
        $oWhere .= " AND (order_code LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)";
        $lk = "%{$orderSearch}%";
        $oParams[] = $lk;
        $oParams[] = $lk;
        $oParams[] = $lk;
    }
    $oStmt = $conn->prepare("SELECT * FROM orders" . $oWhere . " ORDER BY created_at DESC LIMIT 50");
    $oStmt->execute($oParams);
    $orders = $oStmt->fetchAll();

    if (!empty($orders)) {
        $ids = array_map(fn($o) => (int)$o['order_id'], $orders);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $itStmt = $conn->prepare("
            SELECT oi.*, b.title
            FROM order_items oi
            LEFT JOIN books b ON oi.book_id = b.book_id
            WHERE oi.order_id IN ({$ph})
        ");
        $itStmt->execute($ids);
        foreach ($itStmt->fetchAll() as $it) {
            $orderItemsMap[(int)$it['order_id']][] = $it;
        }
    }
}

// Dữ liệu Tab Sách
$bookSearch  = trim($_GET['bq'] ?? '');
$bookCatId   = intval($_GET['bcat'] ?? 0);
$bookPage    = max(1, intval($_GET['bpage'] ?? 1));
$bookPerPage = 15;
$adminBooks  = [];
$bookTotalPages = 1;
$bookTotalRows  = 0;

if ($activeTab === 'books') {
    $bWhere = " WHERE 1=1";
    $bParams = [];
    if ($bookSearch !== '') {
        $bWhere .= " AND (b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ?)";
        $lk = "%{$bookSearch}%";
        $bParams[] = $lk;
        $bParams[] = $lk;
        $bParams[] = $lk;
    }
    if ($bookCatId > 0) {
        $bWhere .= " AND (b.category_id = ? OR c.parent_id = ?)";
        $bParams[] = $bookCatId;
        $bParams[] = $bookCatId;
    }
    $bcStmt = $conn->prepare("SELECT COUNT(*) FROM books b JOIN categories c ON b.category_id = c.category_id" . $bWhere);
    $bcStmt->execute($bParams);
    $bookTotalRows  = (int)$bcStmt->fetchColumn();
    $bookTotalPages = max(1, (int)ceil($bookTotalRows / $bookPerPage));
    if ($bookPage > $bookTotalPages) $bookPage = $bookTotalPages;
    $bOffset = ($bookPage - 1) * $bookPerPage;

    $bStmt = $conn->prepare("
        SELECT b.*, c.name AS category_name
        FROM books b
        JOIN categories c ON b.category_id = c.category_id
        {$bWhere}
        ORDER BY b.book_id DESC
        LIMIT {$bookPerPage} OFFSET {$bOffset}
    ");
    $bStmt->execute($bParams);
    $adminBooks = $bStmt->fetchAll();
}

// Dữ liệu Tab Voucher
$promos = ($activeTab === 'promos')
    ? $conn->query("SELECT * FROM promotions ORDER BY promo_id DESC")->fetchAll()
    : [];

// Dữ liệu Tab Thành viên
$usersList = ($activeTab === 'users')
    ? $conn->query("
        SELECT u.user_id, u.username, u.full_name, u.email, u.phone, u.address, u.role, u.created_at,
               COUNT(o.order_id) AS order_count
        FROM users u
        LEFT JOIN orders o ON o.user_id = u.user_id
        GROUP BY u.user_id
        ORDER BY u.user_id DESC
    ")->fetchAll()
    : [];

$pageTitle = 'Quản trị hệ thống';
require_once __DIR__ . '/header.php';
?>

<main class="max-w-7xl mx-auto px-4 py-8 space-y-6 w-full">

    <!-- Header quản trị -->
    <div class="flex flex-wrap items-end justify-between gap-4 pb-4 border-b border-sand">
        <div>
            <div class="text-[11px] font-semibold uppercase tracking-[0.14em] text-forest">Khu vực quản trị</div>
            <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink mt-0.5">Trung tâm quản lý DUBATU</h1>
            <p class="text-xs text-stone-500 mt-1">Đối soát đơn hàng VietQR, cập nhật kho sách, quản lý khuyến mãi và thành viên.</p>
        </div>
        <a href="index.php" class="text-xs border border-sand bg-white hover:border-forest px-4 py-2 rounded-lg text-stone-700 hover:text-forest font-medium transition">
            <i class="fa-solid fa-arrow-left text-[10px] mr-1"></i> Về trang cửa hàng
        </a>
    </div>

    <?php if ($msg): ?>
        <div class="bg-forest-soft border border-[#C6DDD0] text-forest px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-check"></i><span><?= htmlspecialchars($msg) ?></span>
        </div>
    <?php endif; ?>
    <?php if ($err): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation"></i><span><?= htmlspecialchars($err) ?></span>
        </div>
    <?php endif; ?>

    <!-- Thẻ KPI tổng quan -->
    <section class="grid grid-cols-2 lg:grid-cols-5 gap-3.5">
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500 font-medium">Tổng đầu sách</div>
            <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalBooks) ?></div>
            <?php if ($lowStockBooks > 0): ?>
                <div class="text-[11px] text-amber-700 mt-1"><?= $lowStockBooks ?> cuốn sắp hết kho</div>
            <?php endif; ?>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500 font-medium">Tổng đơn hàng</div>
            <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalOrders) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500 font-medium">Chờ quét VietQR</div>
            <div class="font-serif-editorial text-2xl font-bold text-amber-700 mt-1"><?= number_format($pendingQrCount) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500 font-medium">Thành viên</div>
            <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalUsers) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4 col-span-2 lg:col-span-1">
            <div class="text-[11px] text-stone-500 font-medium">Doanh thu xác nhận</div>
            <div class="font-serif-editorial text-xl font-bold text-terracotta mt-1"><?= formatVND($revenue) ?></div>
        </div>
    </section>

    <!-- Thanh chuyển Tab quản trị -->
    <nav class="flex items-center gap-2 border-b border-sand overflow-x-auto no-scrollbar">
        <?php
        $tabs = [
            'orders'    => ['label' => 'Đơn hàng', 'icon' => 'fa-box-open', 'count' => $totalOrders],
            'reconcile' => ['label' => 'Đối soát dòng tiền', 'icon' => 'fa-money-bill-transfer', 'count' => $totalTxCount],
            'books'     => ['label' => 'Kho sách', 'icon' => 'fa-book', 'count' => $totalBooks],
            'promos'    => ['label' => 'Mã giảm giá', 'icon' => 'fa-ticket', 'count' => null],
            'users'     => ['label' => 'Thành viên', 'icon' => 'fa-users', 'count' => $totalUsers],
        ];
        foreach ($tabs as $tk => $tv):
            $isActive = ($activeTab === $tk);
        ?>
            <a href="admin.php?tab=<?= $tk ?>"
               class="shrink-0 inline-flex items-center gap-2 px-4 py-3 text-xs font-semibold border-b-2 transition <?= $isActive ? 'border-forest text-forest' : 'border-transparent text-stone-500 hover:text-ink' ?>">
                <i class="fa-solid <?= $tv['icon'] ?>"></i>
                <span><?= $tv['label'] ?></span>
                <?php if ($tv['count'] !== null): ?>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] <?= $isActive ? 'bg-forest-soft text-forest' : 'bg-linen text-stone-500' ?>">
                        <?= $tv['count'] ?>
                    </span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <!-- ============================================================ -->
    <!-- TAB 1: QUẢN LÝ ĐƠN HÀNG & XÁC NHẬN THANH TOÁN -->
    <!-- ============================================================ -->
    <?php if ($activeTab === 'orders'): ?>
    <section class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-5 shadow-xs">
        <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
            <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách đơn hàng &amp; đối soát VietQR</h2>
            <form method="GET" class="flex flex-wrap items-center gap-2 text-xs">
                <input type="hidden" name="tab" value="orders">
                <input type="text" name="oq" value="<?= htmlspecialchars($orderSearch) ?>" placeholder="Mã đơn, tên, SĐT..."
                       class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-forest w-44">
                <select name="status" class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none">
                    <option value="">Tất cả trạng thái</option>
                    <?php foreach (['Chờ quét VietQR', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao', 'Hoàn tất', 'Đã hủy'] as $st): ?>
                        <option value="<?= $st ?>" <?= $orderFilterStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="bg-forest hover:bg-forest-hover text-white font-semibold px-3.5 py-1.5 rounded-lg transition">Lọc</button>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                    <tr>
                        <th class="py-3 px-3 font-semibold">Mã đơn / Thời gian</th>
                        <th class="py-3 px-3 font-semibold">Khách hàng &amp; Chi tiết sách</th>
                        <th class="py-3 px-3 font-semibold">Thanh toán</th>
                        <th class="py-3 px-3 font-semibold">Trạng thái</th>
                        <th class="py-3 px-3 font-semibold">Cập nhật</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sand/80">
                    <?php if (empty($orders)): ?>
                        <tr><td colspan="5" class="py-10 text-center text-stone-500">Chưa có đơn hàng nào phù hợp.</td></tr>
                    <?php else: foreach ($orders as $o):
                        $oid   = (int)$o['order_id'];
                        $items = $orderItemsMap[$oid] ?? [];
                        $meta  = getOrderStatusMeta($o['payment_status']);
                        $isTerminal = in_array($o['payment_status'], ['Đã hủy', 'Hoàn tất'], true);
                    ?>
                        <tr class="hover:bg-paper/70 align-top">
                            <td class="py-3.5 px-3 whitespace-nowrap">
                                <div class="font-mono-code font-bold text-ink">#<?= htmlspecialchars($o['order_code']) ?></div>
                                <div class="text-[11px] text-stone-400 mt-0.5"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($o['created_at']))) ?></div>
                            </td>
                            <td class="py-3.5 px-3 space-y-1.5 min-w-[240px]">
                                <div>
                                    <strong class="text-ink"><?= htmlspecialchars($o['customer_name']) ?></strong>
                                    <span class="text-stone-500">· <?= htmlspecialchars($o['customer_phone']) ?></span>
                                </div>
                                <div class="text-[11px] text-stone-500"><?= htmlspecialchars($o['customer_address']) ?></div>
                                <?php if (!empty($items)): ?>
                                    <ul class="pt-1 space-y-0.5 text-[11px] text-stone-600 border-t border-sand/60">
                                        <?php foreach ($items as $it): ?>
                                            <li>• <?= htmlspecialchars($it['title'] ?: ('#' . $it['book_id'])) ?> <strong class="text-ink">×<?= (int)$it['quantity'] ?></strong></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                            <td class="py-3.5 px-3 whitespace-nowrap space-y-1">
                                <div class="font-bold text-terracotta text-sm"><?= formatVND($o['final_amount']) ?></div>
                                <div class="text-[11px] text-stone-500"><?= htmlspecialchars($o['payment_method']) ?></div>
                                <?php if (!empty($o['promo_code'])): ?>
                                    <div class="text-[10px] text-forest font-mono-code">Mã: <?= htmlspecialchars($o['promo_code']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($o['vietqr_url']) && $o['payment_method'] === 'VIETQR'): ?>
                                    <a href="<?= htmlspecialchars($o['vietqr_url']) ?>" target="_blank" rel="noopener" class="inline-block text-[11px] text-forest hover:underline font-medium">
                                        <i class="fa-solid fa-qrcode mr-0.5"></i> Xem QR
                                    </a>
                                <?php endif; ?>
                            </td>
                            <td class="py-3.5 px-3 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $meta['bg'] ?>">
                                    <span class="w-1.5 h-1.5 rounded-full <?= $meta['dot'] ?>"></span>
                                    <?= htmlspecialchars($o['payment_status']) ?>
                                </span>
                            </td>
                            <td class="py-3.5 px-3 whitespace-nowrap">
                                <?php if ($isTerminal): ?>
                                    <span class="text-[11px] text-stone-400 italic">Đã chốt trạng thái</span>
                                <?php else: ?>
                                    <form method="POST" class="flex items-center gap-1.5"
                                          onsubmit="if(this.payment_status.value==='Đã hủy') return confirm('Hủy đơn #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?> sẽ tự động hoàn lại tồn kho. Xác nhận?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="update_order">
                                        <input type="hidden" name="order_id" value="<?= $oid ?>">
                                        <select name="payment_status" class="bg-paper border border-[#D4CBB9] rounded-lg px-2 py-1.5 text-xs text-ink">
                                            <?php foreach (['Chờ quét VietQR', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao', 'Hoàn tất', 'Đã hủy'] as $st): ?>
                                                <option value="<?= $st ?>" <?= $o['payment_status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="bg-forest hover:bg-forest-hover text-white font-semibold px-3 py-1.5 rounded-lg transition">Lưu</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- TAB 1B: ĐỐI SOÁT DÒNG TIỀN & WEBHOOK NGÂN HÀNG (SEPAY / CASSO) -->
    <!-- ============================================================ -->
    <?php if ($activeTab === 'reconcile'):
        $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
        $hostHdr = $_SERVER['HTTP_HOST'] ?? 'dubatu-bookstore.onrender.com';
        $baseDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
        $webhookEndpoint = $scheme . '://' . $hostHdr . ($baseDir ? $baseDir : '') . '/webhook_payment.php';
    ?>
    <section class="space-y-5">
        <!-- 4 chỉ số kiểm soát dòng tiền -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3.5">
            <div class="bg-white border border-sand rounded-xl p-4">
                <div class="text-[11px] text-stone-500">Tổng dòng tiền vào (Webhook)</div>
                <div class="font-serif-editorial text-xl font-bold text-forest mt-1"><?= formatVND($totalCashIn) ?></div>
            </div>
            <div class="bg-white border border-sand rounded-xl p-4">
                <div class="text-[11px] text-stone-500">Giao dịch khớp tự động</div>
                <div class="font-serif-editorial text-xl font-bold text-emerald-700 mt-1"><?= number_format($matchedTxCount) ?></div>
            </div>
            <div class="bg-white border border-sand rounded-xl p-4">
                <div class="text-[11px] text-stone-500">Bất thường (Thiếu tiền / Sai mã)</div>
                <div class="font-serif-editorial text-xl font-bold <?= $anomalyTxCount > 0 ? 'text-rose-700' : 'text-ink' ?> mt-1"><?= number_format($anomalyTxCount) ?></div>
            </div>
            <div class="bg-white border border-sand rounded-xl p-4">
                <div class="text-[11px] text-stone-500">Đơn đang chờ tiền về</div>
                <div class="font-serif-editorial text-xl font-bold text-amber-700 mt-1"><?= number_format($pendingQrCount) ?></div>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
            <!-- Cấu hình kết nối SePay / Casso -->
            <div class="lg:col-span-6 bg-white border border-sand rounded-2xl p-5 space-y-3 text-xs shadow-xs">
                <h2 class="font-serif-editorial text-base font-bold text-ink flex items-center gap-2">
                    <i class="fa-solid fa-plug text-forest"></i>
                    <span>Kết nối Webhook tự động (SePay / Casso)</span>
                </h2>
                <p class="text-stone-600 leading-relaxed">
                    Gắn Endpoint bên dưới vào bảng điều khiển <strong>SePay.vn</strong> hoặc <strong>Casso.vn</strong> liên kết tài khoản MB Bank <strong class="font-mono-code"><?= VIETQR_ACCOUNT_NO ?></strong>. Khi có biến động số dư, hệ thống tự bóc mã <code class="font-mono-code bg-linen px-1.5 py-0.5 rounded">DBTxxxxxx</code>, kiểm tra số tiền và tự đổi trạng thái đơn sang <strong>Đã thanh toán</strong>.
                </p>
                <div class="space-y-2 bg-paper border border-sand rounded-xl p-3.5">
                    <div>
                        <span class="text-stone-500 block mb-1">Webhook URL (POST JSON):</span>
                        <div class="flex items-center gap-2">
                            <code class="font-mono-code text-[11px] text-forest break-all flex-1"><?= htmlspecialchars($webhookEndpoint) ?></code>
                            <button type="button" onclick="copyTextValue('<?= htmlspecialchars($webhookEndpoint, ENT_QUOTES) ?>', 'Webhook URL')" class="text-stone-500 hover:text-forest shrink-0"><i class="fa-regular fa-copy"></i></button>
                        </div>
                    </div>
                    <div class="pt-2 border-t border-sand/80">
                        <span class="text-stone-500 block mb-1">Header xác thực (SePay / Casso / Postman):</span>
                        <code class="font-mono-code text-[11px] text-ink">Authorization: Apikey <?= htmlspecialchars(WEBHOOK_SECRET) ?></code>
                    </div>
                </div>
            </div>

            <!-- Kiểm thử nhận biến động chuyển khoản -->
            <div class="lg:col-span-6 bg-white border border-sand rounded-2xl p-5 space-y-3 text-xs shadow-xs">
                <h2 class="font-serif-editorial text-base font-bold text-ink flex items-center gap-2">
                    <i class="fa-solid fa-flask text-terracotta"></i>
                    <span>Kiểm thử đối soát dòng tiền (Mô phỏng Webhook)</span>
                </h2>
                <form method="POST" class="space-y-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="form_type" value="simulate_webhook">
                    <?php if (!empty($pendingQrOrders)): ?>
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1">Chọn nhanh đơn đang chờ VietQR:</label>
                            <select onchange="fillSimOrder(this)" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                                <option value="">-- Chọn đơn để tự điền số tiền &amp; nội dung --</option>
                                <?php foreach ($pendingQrOrders as $po): ?>
                                    <option value="<?= htmlspecialchars($po['order_code']) ?>" data-amount="<?= (int)round($po['final_amount']) ?>">
                                        #<?= htmlspecialchars($po['order_code']) ?> — <?= htmlspecialchars($po['customer_name']) ?> (<?= formatVND($po['final_amount']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1">Mã GD ngân hàng (duy nhất)</label>
                            <input type="text" name="gateway_tx_id" id="simTxId" placeholder="Để trống tự sinh mã MB..." class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                        </div>
                        <div>
                            <label class="block text-stone-700 font-semibold mb-1">Số tiền chuyển vào (VNĐ) *</label>
                            <input type="number" name="transfer_amount" id="simAmount" required min="1000" placeholder="VD: 150000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                        </div>
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Nội dung chuyển khoản *</label>
                        <input type="text" name="transfer_content" id="simContent" required placeholder="VD: THANH TOAN DBT482915" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                    </div>
                    <button type="submit" class="w-full bg-forest hover:bg-forest-hover text-white font-semibold py-2.5 rounded-lg transition">
                        Gửi giao dịch vào bộ đối soát tự động
                    </button>
                </form>
            </div>
        </div>

        <!-- Sổ cái giao dịch dòng tiền (payment_transactions) -->
        <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="font-serif-editorial text-lg font-bold text-ink">Nhật ký biến động tài khoản &amp; kết quả đối soát</h2>
                <form method="GET" class="flex items-center gap-2 text-xs">
                    <input type="hidden" name="tab" value="reconcile">
                    <select name="tx_status" class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink">
                        <option value="">Tất cả kết quả</option>
                        <option value="KHOP_THANH_TOAN" <?= $txFilterStatus === 'KHOP_THANH_TOAN' ? 'selected' : '' ?>>Khớp tự động</option>
                        <option value="DU_TIEN" <?= $txFilterStatus === 'DU_TIEN' ? 'selected' : '' ?>>Chuyển dư tiền</option>
                        <option value="THIEU_TIEN" <?= $txFilterStatus === 'THIEU_TIEN' ? 'selected' : '' ?>>Chuyển thiếu tiền</option>
                        <option value="KHONG_KHOP_MA" <?= $txFilterStatus === 'KHONG_KHOP_MA' ? 'selected' : '' ?>>Không khớp mã đơn</option>
                    </select>
                    <button type="submit" class="bg-forest text-white font-semibold px-3.5 py-1.5 rounded-lg">Lọc</button>
                </form>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left border-collapse">
                    <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                        <tr>
                            <th class="py-3 px-3 font-semibold">Mã GD / Nguồn</th>
                            <th class="py-3 px-3 font-semibold">Số tiền vào</th>
                            <th class="py-3 px-3 font-semibold">Nội dung CK &amp; Ghi chú đối soát</th>
                            <th class="py-3 px-3 font-semibold">Mã đơn</th>
                            <th class="py-3 px-3 font-semibold">Trạng thái</th>
                            <th class="py-3 px-3 font-semibold">Xử lý</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sand/80">
                        <?php if (empty($paymentTxs)): ?>
                            <tr><td colspan="6" class="py-10 text-center text-stone-500">Chưa có giao dịch chuyển khoản nào được ghi nhận qua Webhook.</td></tr>
                        <?php else: foreach ($paymentTxs as $pt):
                            $rm = getReconcileStatusMeta($pt['match_status']);
                            $needsManual = in_array($pt['match_status'], ['THIEU_TIEN', 'KHONG_KHOP_MA'], true);
                        ?>
                            <tr class="hover:bg-paper/70 align-top">
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <div class="font-mono-code font-semibold text-ink"><?= htmlspecialchars($pt['gateway_tx_id']) ?></div>
                                    <div class="text-[11px] text-stone-400"><?= htmlspecialchars($pt['gateway_name']) ?> · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($pt['transfer_time']))) ?></div>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap font-bold text-forest text-sm">
                                    +<?= formatVND($pt['transfer_amount']) ?>
                                </td>
                                <td class="py-3 px-3 min-w-[240px] space-y-1">
                                    <div class="font-mono-code text-ink"><?= htmlspecialchars($pt['transfer_content']) ?></div>
                                    <div class="text-[11px] text-stone-500"><?= htmlspecialchars($pt['note']) ?></div>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap font-mono-code font-semibold text-ink">
                                    <?= $pt['extracted_order_code'] ? ('#' . htmlspecialchars($pt['extracted_order_code'])) : '—' ?>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <span class="px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $rm['bg'] ?>">
                                        <?= htmlspecialchars($rm['label']) ?>
                                    </span>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <?php if ($needsManual): ?>
                                        <form method="POST" class="flex items-center gap-1.5">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="form_type" value="manual_reconcile_tx">
                                            <input type="hidden" name="tx_id" value="<?= (int)$pt['tx_id'] ?>">
                                            <input type="text" name="target_order_code" value="<?= htmlspecialchars($pt['extracted_order_code'] ?? '') ?>" placeholder="DBTxxxxxx" required class="w-24 bg-paper border border-[#D4CBB9] rounded px-2 py-1 font-mono-code text-[11px] uppercase">
                                            <button type="submit" class="bg-forest text-white px-2.5 py-1 rounded font-semibold text-[11px]">Khớp đơn</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-[11px] text-stone-400">Đã xử lý</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <script>
        function fillSimOrder(sel) {
            const opt = sel.options[sel.selectedIndex];
            if (!opt || !opt.value) return;
            document.getElementById('simAmount').value = opt.dataset.amount || '';
            document.getElementById('simContent').value = 'THANH TOAN ' + opt.value;
        }
    </script>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- TAB 2: QUẢN LÝ KHO SÁCH (THÊM / SỬA / XÓA) -->
    <!-- ============================================================ -->
    <?php if ($activeTab === 'books'): ?>
    <section class="space-y-5">
        <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div>
                    <h2 class="font-serif-editorial text-lg font-bold text-ink">Kho sách &amp; sản phẩm (<?= number_format($bookTotalRows) ?>)</h2>
                    <p class="text-xs text-stone-500">Thêm sách mới, cập nhật giá bán, tồn kho hoặc chỉnh sửa thông tin ấn bản.</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <form method="GET" class="flex flex-wrap items-center gap-2">
                        <input type="hidden" name="tab" value="books">
                        <input type="text" name="bq" value="<?= htmlspecialchars($bookSearch) ?>" placeholder="Tìm tên, tác giả, ISBN..."
                               class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-forest w-48">
                        <select name="bcat" class="bg-paper border border-[#D4CBB9] rounded-lg px-2.5 py-1.5 text-ink">
                            <option value="0">Tất cả danh mục</option>
                            <?php foreach ($catTree as $p): ?>
                                <option value="<?= (int)$p['category_id'] ?>" <?= $bookCatId === (int)$p['category_id'] ? 'selected' : '' ?>><?= htmlspecialchars($p['name']) ?></option>
                                <?php foreach ($p['children'] as $ch): ?>
                                    <option value="<?= (int)$ch['category_id'] ?>" <?= $bookCatId === (int)$ch['category_id'] ? 'selected' : '' ?>>— <?= htmlspecialchars($ch['name']) ?></option>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="bg-paper border border-[#D4CBB9] hover:border-forest px-3 py-1.5 rounded-lg font-semibold text-ink">Lọc</button>
                    </form>
                    <button type="button" onclick="openBookModal(null)"
                            class="bg-forest hover:bg-forest-hover text-white font-semibold px-4 py-1.5 rounded-lg inline-flex items-center gap-1.5 transition">
                        <i class="fa-solid fa-plus"></i> Thêm sách mới
                    </button>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs text-left border-collapse">
                    <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                        <tr>
                            <th class="py-3 px-3 font-semibold">Sản phẩm</th>
                            <th class="py-3 px-3 font-semibold">Danh mục / ISBN</th>
                            <th class="py-3 px-3 font-semibold text-right">Giá bìa / Giá bán</th>
                            <th class="py-3 px-3 font-semibold text-center">Tồn / Đã bán</th>
                            <th class="py-3 px-3 font-semibold text-right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-sand/80">
                        <?php if (empty($adminBooks)): ?>
                            <tr><td colspan="5" class="py-10 text-center text-stone-500">Không tìm thấy sản phẩm nào.</td></tr>
                        <?php else: foreach ($adminBooks as $ab): ?>
                            <tr class="hover:bg-paper/70">
                                <td class="py-3 px-3">
                                    <div class="flex items-center gap-3 min-w-[240px]">
                                        <div class="w-9 shrink-0 book-cover-frame bg-stone-200">
                                            <img src="<?= htmlspecialchars($ab['image_url']) ?>" alt="" class="w-full h-full object-cover">
                                        </div>
                                        <div class="min-w-0">
                                            <a href="book-detail.php?id=<?= (int)$ab['book_id'] ?>" target="_blank" class="font-semibold text-ink hover:text-forest line-clamp-1">
                                                <?= htmlspecialchars($ab['title']) ?>
                                            </a>
                                            <div class="text-[11px] text-stone-500 truncate"><?= htmlspecialchars($ab['author']) ?> · <?= htmlspecialchars($ab['publisher']) ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td class="py-3 px-3 whitespace-nowrap">
                                    <div class="text-ink font-medium"><?= htmlspecialchars($ab['category_name']) ?></div>
                                    <div class="font-mono-code text-[11px] text-stone-500"><?= htmlspecialchars($ab['isbn']) ?></div>
                                </td>
                                <td class="py-3 px-3 text-right whitespace-nowrap">
                                    <div class="font-bold text-terracotta"><?= formatVND($ab['discount_price']) ?></div>
                                    <div class="text-[11px] text-stone-400 line-through"><?= formatVND($ab['price']) ?></div>
                                </td>
                                <td class="py-3 px-3 text-center whitespace-nowrap">
                                    <span class="px-2 py-0.5 rounded font-semibold <?= (int)$ab['stock'] <= 10 ? 'bg-amber-50 text-amber-800 border border-amber-200' : 'bg-forest-soft text-forest' ?>">
                                        <?= (int)$ab['stock'] ?>
                                    </span>
                                    <span class="text-stone-400 mx-1">/</span>
                                    <span class="text-stone-600"><?= number_format((int)$ab['sold_count']) ?></span>
                                </td>
                                <td class="py-3 px-3 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        <button type="button"
                                                onclick='openBookModal(<?= json_encode($ab, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'
                                                class="px-2.5 py-1 rounded border border-sand hover:border-forest text-stone-700 hover:text-forest font-medium transition">
                                            Sửa
                                        </button>
                                        <form method="POST" class="inline" onsubmit="return confirm('Xác nhận xóa sách #<?= (int)$ab['book_id'] ?>?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="form_type" value="delete_book">
                                            <input type="hidden" name="book_id" value="<?= (int)$ab['book_id'] ?>">
                                            <button type="submit" class="px-2.5 py-1 rounded border border-rose-200 text-rose-700 hover:bg-rose-50 font-medium transition">
                                                Xóa
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($bookTotalPages > 1): ?>
                <div class="flex items-center justify-center gap-1.5 pt-2 flex-wrap text-xs">
                    <?php for ($i = 1; $i <= $bookTotalPages; $i++): ?>
                        <a href="admin.php?tab=books&bq=<?= urlencode($bookSearch) ?>&bcat=<?= $bookCatId ?>&bpage=<?= $i ?>"
                           class="min-w-[32px] text-center px-2.5 py-1.5 rounded-lg border font-semibold <?= $i === $bookPage ? 'bg-forest text-white border-forest' : 'bg-white text-stone-700 border-sand hover:border-forest' ?>">
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Modal Thêm / Sửa sách -->
    <div id="bookFormModal" onclick="if(event.target===this) closeBookModal()"
         class="hidden fixed inset-0 z-50 bg-ink/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
        <div class="bg-white border border-sand rounded-2xl max-w-2xl w-full p-6 space-y-4 shadow-2xl my-auto">
            <div class="flex items-center justify-between pb-3 border-b border-sand">
                <h3 id="bookModalTitle" class="font-serif-editorial text-lg font-bold text-ink">Thêm sản phẩm mới</h3>
                <button type="button" onclick="closeBookModal()" class="w-8 h-8 rounded-lg hover:bg-linen text-stone-500 flex items-center justify-center">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
            <form method="POST" id="bookCrudForm" class="space-y-3 text-xs">
                <?= csrfField() ?>
                <input type="hidden" name="form_type" id="bfFormType" value="add_book">
                <input type="hidden" name="book_id" id="bfBookId" value="0">

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Danh mục *</label>
                        <select name="category_id" id="bfCategoryId" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                            <?php foreach ($catTree as $p): ?>
                                <?php if (!empty($p['children'])): ?>
                                    <optgroup label="<?= htmlspecialchars($p['name']) ?>">
                                        <?php foreach ($p['children'] as $ch): ?>
                                            <option value="<?= (int)$ch['category_id'] ?>"><?= htmlspecialchars($ch['name']) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                <?php else: ?>
                                    <option value="<?= (int)$p['category_id'] ?>"><?= htmlspecialchars($p['name']) ?></option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Mã ISBN / SKU *</label>
                        <input type="text" name="isbn" id="bfIsbn" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                    </div>
                </div>

                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Tên sách / sản phẩm *</label>
                    <input type="text" name="title" id="bfTitle" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Tác giả / Thương hiệu *</label>
                        <input type="text" name="author" id="bfAuthor" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Nhà xuất bản *</label>
                        <input type="text" name="publisher" id="bfPublisher" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Năm xuất bản</label>
                        <input type="number" name="publish_year" id="bfYear" value="2026" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-5 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Giá bìa *</label>
                        <input type="number" name="price" id="bfPrice" required min="0" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Giá bán *</label>
                        <input type="number" name="discount_price" id="bfDiscountPrice" required min="0" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Tồn kho *</label>
                        <input type="number" name="stock" id="bfStock" required min="0" value="50" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Hình thức</label>
                        <input type="text" name="cover_type" id="bfCoverType" value="Bìa Mềm" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Số trang</label>
                        <input type="number" name="page_count" id="bfPageCount" value="300" min="1" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                </div>

                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Đường dẫn ảnh bìa</label>
                    <input type="text" name="image_url" id="bfImageUrl" placeholder="https://... (bỏ trống sẽ dùng ảnh mặc định)" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>

                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Mô tả / Tóm tắt nội dung *</label>
                    <textarea name="description" id="bfDescription" rows="4" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink"></textarea>
                </div>

                <div class="pt-2 flex justify-end gap-2">
                    <button type="button" onclick="closeBookModal()" class="px-4 py-2 rounded-lg border border-sand text-stone-600 font-semibold">Hủy</button>
                    <button type="submit" id="bfSubmitBtn" class="px-5 py-2 rounded-lg bg-forest hover:bg-forest-hover text-white font-semibold">Lưu sản phẩm</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openBookModal(book) {
            const modal = document.getElementById('bookFormModal');
            if (book) {
                document.getElementById('bookModalTitle').textContent = 'Chỉnh sửa sách #' + book.book_id;
                document.getElementById('bfFormType').value = 'edit_book';
                document.getElementById('bfBookId').value = book.book_id;
                document.getElementById('bfCategoryId').value = book.category_id;
                document.getElementById('bfIsbn').value = book.isbn || '';
                document.getElementById('bfTitle').value = book.title || '';
                document.getElementById('bfAuthor').value = book.author || '';
                document.getElementById('bfPublisher').value = book.publisher || '';
                document.getElementById('bfYear').value = book.publish_year || 2026;
                document.getElementById('bfPrice').value = book.price || 0;
                document.getElementById('bfDiscountPrice').value = book.discount_price || 0;
                document.getElementById('bfStock').value = book.stock || 0;
                document.getElementById('bfCoverType').value = book.cover_type || 'Bìa Mềm';
                document.getElementById('bfPageCount').value = book.page_count || 300;
                document.getElementById('bfImageUrl').value = book.image_url || '';
                document.getElementById('bfDescription').value = book.description || '';
                document.getElementById('bfSubmitBtn').textContent = 'Cập nhật thay đổi';
            } else {
                document.getElementById('bookModalTitle').textContent = 'Thêm sản phẩm mới';
                document.getElementById('bookCrudForm').reset();
                document.getElementById('bfFormType').value = 'add_book';
                document.getElementById('bfBookId').value = '0';
                document.getElementById('bfSubmitBtn').textContent = 'Thêm vào kho sách';
            }
            modal.classList.remove('hidden');
        }
        function closeBookModal() {
            document.getElementById('bookFormModal').classList.add('hidden');
        }
    </script>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- TAB 3: QUẢN LÝ MÃ GIẢM GIÁ (DANH SÁCH + BẬT/TẮT + THÊM/XÓA) -->
    <!-- ============================================================ -->
    <?php if ($activeTab === 'promos'): ?>
    <section class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Danh sách voucher hiện có -->
        <div class="lg:col-span-7 bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
            <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách mã giảm giá (<?= count($promos) ?>)</h2>
            <div class="space-y-3">
                <?php if (empty($promos)): ?>
                    <p class="text-xs text-stone-500 py-6 text-center">Chưa có mã khuyến mãi nào.</p>
                <?php else: foreach ($promos as $p):
                    $isActive = !empty($p['is_active']);
                ?>
                    <div class="border border-sand rounded-xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs <?= $isActive ? 'bg-paper' : 'bg-stone-50 opacity-70' ?>">
                        <div class="space-y-1">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="font-mono-code font-bold px-2.5 py-0.5 rounded <?= $isActive ? 'bg-forest text-white' : 'bg-stone-300 text-stone-700' ?>">
                                    <?= htmlspecialchars($p['promo_code']) ?>
                                </span>
                                <span class="font-bold text-terracotta">-<?= (int)$p['discount_percent'] ?>% (tối đa <?= formatVND($p['max_discount']) ?>)</span>
                                <?php if (!empty($p['first_order_only'])): ?>
                                    <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 text-[10px] font-semibold">Đơn đầu tiên</span>
                                <?php endif; ?>
                            </div>
                            <div class="font-semibold text-ink"><?= htmlspecialchars($p['title']) ?></div>
                            <div class="text-[11px] text-stone-500">
                                Đơn tối thiểu: <strong><?= formatVND($p['min_order_value']) ?></strong> · HSD: <strong><?= htmlspecialchars($p['end_date']) ?></strong>
                            </div>
                        </div>

                        <div class="flex items-center gap-2 shrink-0">
                            <form method="POST">
                                <?= csrfField() ?>
                                <input type="hidden" name="form_type" value="toggle_promo">
                                <input type="hidden" name="promo_id" value="<?= (int)$p['promo_id'] ?>">
                                <button type="submit"
                                        class="px-3 py-1.5 rounded-lg border font-semibold transition <?= $isActive ? 'border-amber-300 text-amber-800 hover:bg-amber-50' : 'border-forest text-forest hover:bg-forest-soft' ?>">
                                    <?= $isActive ? 'Tạm tắt' : 'Bật lại' ?>
                                </button>
                            </form>
                            <form method="POST" onsubmit="return confirm('Xóa mã giảm giá <?= htmlspecialchars($p['promo_code'], ENT_QUOTES) ?>?');">
                                <?= csrfField() ?>
                                <input type="hidden" name="form_type" value="delete_promo">
                                <input type="hidden" name="promo_id" value="<?= (int)$p['promo_id'] ?>">
                                <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-rose-200 text-rose-700 hover:bg-rose-50 font-semibold">
                                    Xóa
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; endif; ?>
            </div>
        </div>

        <!-- Form tạo mã mới -->
        <div class="lg:col-span-5 bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
            <h2 class="font-serif-editorial text-lg font-bold text-ink">Tạo mã giảm giá mới</h2>
            <form method="POST" class="space-y-3 text-xs">
                <?= csrfField() ?>
                <input type="hidden" name="form_type" value="add_promo">
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Mã giảm giá *</label>
                        <input type="text" name="promo_code" required placeholder="VD: DOCSACH25" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink uppercase font-mono-code">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Hạn sử dụng *</label>
                        <input type="date" name="end_date" value="2026-12-31" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Tiêu đề chương trình *</label>
                    <input type="text" name="title" required placeholder="VD: Ưu đãi Hội Sách Mùa Thu" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div class="grid grid-cols-3 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">% giảm *</label>
                        <input type="number" name="discount_percent" required min="1" max="100" placeholder="15" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Giảm tối đa *</label>
                        <input type="number" name="max_discount" required min="0" placeholder="50000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Đơn tối thiểu *</label>
                        <input type="number" name="min_order_value" required min="0" placeholder="150000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Điều kiện áp dụng *</label>
                    <textarea name="description" rows="2" required placeholder="Mô tả điều kiện sử dụng voucher..." class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink"></textarea>
                </div>
                <label class="flex items-center gap-2 text-stone-700 font-medium cursor-pointer">
                    <input type="checkbox" name="first_order_only" value="1" class="accent-[#1B4332]">
                    <span>Chỉ áp dụng cho đơn hàng đầu tiên (BR-08)</span>
                </label>
                <button type="submit" class="w-full bg-terracotta hover:bg-terracotta-hover text-white font-semibold py-2.5 rounded-lg transition">
                    Tạo mã giảm giá
                </button>
            </form>
        </div>
    </section>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- TAB 4: THÀNH VIÊN -->
    <!-- ============================================================ -->
    <?php if ($activeTab === 'users'): ?>
    <section class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
        <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách thành viên (<?= count($usersList) ?>)</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                    <tr>
                        <th class="py-3 px-3 font-semibold">Tài khoản</th>
                        <th class="py-3 px-3 font-semibold">Liên hệ</th>
                        <th class="py-3 px-3 font-semibold">Địa chỉ</th>
                        <th class="py-3 px-3 font-semibold text-center">Vai trò</th>
                        <th class="py-3 px-3 font-semibold text-center">Đơn hàng</th>
                        <th class="py-3 px-3 font-semibold">Ngày tạo</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sand/80">
                    <?php foreach ($usersList as $ul): ?>
                        <tr class="hover:bg-paper/70">
                            <td class="py-3 px-3">
                                <div class="font-semibold text-ink"><?= htmlspecialchars($ul['full_name']) ?></div>
                                <div class="font-mono-code text-[11px] text-stone-500">@<?= htmlspecialchars($ul['username']) ?></div>
                            </td>
                            <td class="py-3 px-3">
                                <div><?= htmlspecialchars($ul['email']) ?></div>
                                <div class="text-[11px] text-stone-500"><?= htmlspecialchars($ul['phone'] ?: '—') ?></div>
                            </td>
                            <td class="py-3 px-3 text-stone-600 max-w-xs truncate"><?= htmlspecialchars($ul['address'] ?: '—') ?></td>
                            <td class="py-3 px-3 text-center">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold <?= $ul['role'] === 'admin' ? 'bg-amber-100 text-amber-900' : 'bg-forest-soft text-forest' ?>">
                                    <?= $ul['role'] === 'admin' ? 'Admin' : 'Khách hàng' ?>
                                </span>
                            </td>
                            <td class="py-3 px-3 text-center font-semibold text-ink"><?= (int)$ul['order_count'] ?></td>
                            <td class="py-3 px-3 text-stone-500 whitespace-nowrap"><?= htmlspecialchars(date('d/m/Y', strtotime($ul['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

</main>

<?php require_once __DIR__ . '/footer.php'; ?>
