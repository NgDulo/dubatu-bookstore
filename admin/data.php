<?php
// =============================================================================
// File: admin/data.php
// Vai trò: Nạp số liệu KPI tổng quan và truy vấn dữ liệu CHỈ CHO tab đang mở
//          (tối ưu số lượt truy vấn tới cơ sở dữ liệu Cloud).
// =============================================================================

// 1. Chỉ số KPI tổng quan (hiển thị trên Sidebar & Header của Admin Portal)
$totalBooks        = (int)$conn->query('SELECT COUNT(*) FROM books')->fetchColumn();
$lowStockBooks     = (int)$conn->query('SELECT COUNT(*) FROM books WHERE stock <= 10')->fetchColumn();
$totalOrders       = (int)$conn->query('SELECT COUNT(*) FROM orders')->fetchColumn();
$pendingQrCount     = (int)$conn->query("SELECT COUNT(*) FROM orders WHERE payment_status IN ('Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu')")->fetchColumn();
$pendingCancelCount = (int)$conn->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'Chờ xác nhận hủy'")->fetchColumn();
$partialOrderCount  = (int)$conn->query("SELECT COUNT(*) FROM orders WHERE payment_status = 'Thanh toán thiếu'")->fetchColumn();
$pendingRefundSum  = (float)$conn->query("SELECT COALESCE(SUM(overpaid_amount), 0) FROM orders WHERE refund_status = 'CHO_HOAN_TIEN'")->fetchColumn();
$pendingRefundCnt  = (int)$conn->query("SELECT COUNT(*) FROM orders WHERE refund_status = 'CHO_HOAN_TIEN'")->fetchColumn();
$totalUsers        = (int)$conn->query('SELECT COUNT(*) FROM users')->fetchColumn();
$revenue           = (float)$conn->query("SELECT COALESCE(SUM(final_amount), 0) FROM orders WHERE payment_status IN ('Đã thanh toán', 'Hoàn tất')")->fetchColumn();
$totalCashIn       = (float)$conn->query('SELECT COALESCE(SUM(transfer_amount), 0) FROM payment_transactions')->fetchColumn();
$totalTxCount      = (int)$conn->query('SELECT COUNT(*) FROM payment_transactions')->fetchColumn();
$matchedTxCount    = (int)$conn->query("SELECT COUNT(*) FROM payment_transactions WHERE match_status IN ('KHOP_THANH_TOAN', 'DU_TIEN')")->fetchColumn();
$anomalyTxCount    = (int)$conn->query("SELECT COUNT(*) FROM payment_transactions WHERE match_status IN ('THIEU_TIEN', 'KHONG_KHOP_MA', 'CHUYEN_SAU_HUY', 'CHUYEN_KHI_CHO_HUY')")->fetchColumn();

// Cây danh mục 2 cấp (dùng chung cho dropdown lọc & modal thêm/sửa sách)
$catTree = getCategoriesWithCounts($conn)['tree'];

// 2. Dữ liệu Tab 1: Đơn hàng
$orderFilterStatus = $_GET['status'] ?? '';
$orderSearch       = trim($_GET['oq'] ?? '');
$orders            = [];
$orderItemsMap     = [];
if ($activeTab === 'orders') {
    $oWhere  = ' WHERE 1=1';
    $oParams = [];
    if ($orderFilterStatus !== '') {
        if ($orderFilterStatus === 'Chờ thanh toán QR') {
            $oWhere .= " AND payment_status IN ('Chờ thanh toán QR', 'Chờ quét VietQR')";
        } else {
            $oWhere   .= ' AND payment_status = ?';
            $oParams[] = $orderFilterStatus;
        }
    }
    if ($orderSearch !== '') {
        $oWhere   .= ' AND (order_code LIKE ? OR customer_name LIKE ? OR customer_phone LIKE ?)';
        $lk        = "%{$orderSearch}%";
        $oParams[] = $lk;
        $oParams[] = $lk;
        $oParams[] = $lk;
    }
    $oStmt = $conn->prepare("SELECT * FROM orders{$oWhere} ORDER BY CASE WHEN payment_status = 'Chờ xác nhận hủy' THEN 0 ELSE 1 END, created_at DESC LIMIT 50");
    $oStmt->execute($oParams);
    $orders = $oStmt->fetchAll();

    // Tối ưu tránh N+1 query bằng hàm dùng chung fetchOrderItemsMap()
    $orderItemsMap = fetchOrderItemsMap($conn, $orders);
}

// 3. Dữ liệu Tab 2: Đối soát dòng tiền & Hoàn tiền thừa
$txFilterStatus  = $_GET['tx_status'] ?? '';
$paymentTxs      = [];
$pendingQrOrders = [];
$refundOrders    = [];
if ($activeTab === 'reconcile') {
    $tWhere  = ' WHERE 1=1';
    $tParams = [];
    if ($txFilterStatus !== '') {
        $tWhere   .= ' AND pt.match_status = ?';
        $tParams[] = $txFilterStatus;
    }
    $txStmt = $conn->prepare("
        SELECT pt.*, o.order_code AS linked_order_code, o.final_amount AS order_final_amount,
               o.paid_amount AS order_paid_amount, o.payment_status AS order_status
        FROM payment_transactions pt
        LEFT JOIN orders o ON o.order_id = pt.order_id
        {$tWhere}
        ORDER BY pt.tx_id DESC
        LIMIT 60
    ");
    $txStmt->execute($tParams);
    $paymentTxs = $txStmt->fetchAll();

    $pendingQrOrders = $conn->query("
        SELECT order_id, order_code, customer_name, final_amount, paid_amount, payment_status, created_at
        FROM orders
        WHERE payment_status IN ('Chờ thanh toán QR', 'Chờ quét VietQR', 'Thanh toán thiếu')
        ORDER BY created_at DESC
        LIMIT 25
    ")->fetchAll();

    $refundOrders = $conn->query("
        SELECT order_id, order_code, customer_name, customer_phone, final_amount, paid_amount,
               overpaid_amount, payment_status, refund_status, refund_note, created_at
        FROM orders
        WHERE overpaid_amount > 0 OR refund_status IN ('CHO_HOAN_TIEN', 'DA_HOAN_TIEN')
        ORDER BY FIELD(refund_status, 'CHO_HOAN_TIEN', 'DA_HOAN_TIEN', 'NONE'), order_id DESC
        LIMIT 30
    ")->fetchAll();
}

// 4. Dữ liệu Tab 3: Kho sách (phân trang 15 sản phẩm/trang)
$bookSearch     = trim($_GET['bq'] ?? '');
$bookCatId      = intval($_GET['bcat'] ?? 0);
$bookPage       = max(1, intval($_GET['bpage'] ?? 1));
$bookPerPage    = 15;
$adminBooks     = [];
$bookTotalPages = 1;
$bookTotalRows  = 0;
if ($activeTab === 'books') {
    $bWhere  = ' WHERE 1=1';
    $bParams = [];
    if ($bookSearch !== '') {
        $bWhere   .= ' AND (b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ?)';
        $lk        = "%{$bookSearch}%";
        $bParams[] = $lk;
        $bParams[] = $lk;
        $bParams[] = $lk;
    }
    if ($bookCatId > 0) {
        $bWhere   .= ' AND (b.category_id = ? OR c.parent_id = ?)';
        $bParams[] = $bookCatId;
        $bParams[] = $bookCatId;
    }
    $bcStmt = $conn->prepare('SELECT COUNT(*) FROM books b JOIN categories c ON b.category_id = c.category_id' . $bWhere);
    $bcStmt->execute($bParams);
    $bookTotalRows  = (int)$bcStmt->fetchColumn();
    $bookTotalPages = max(1, (int)ceil($bookTotalRows / $bookPerPage));
    if ($bookPage > $bookTotalPages) {
        $bookPage = $bookTotalPages;
    }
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

// 5. Dữ liệu Tab 4: Mã giảm giá
$promos = ($activeTab === 'promos')
    ? $conn->query('SELECT * FROM promotions ORDER BY promo_id DESC')->fetchAll()
    : [];

// 6. Dữ liệu Tab 5: Thành viên
$usersList = ($activeTab === 'users')
    ? $conn->query('
        SELECT u.user_id, u.username, u.full_name, u.email, u.phone, u.address, u.role, u.created_at,
               COUNT(o.order_id) AS order_count
        FROM users u
        LEFT JOIN orders o ON o.user_id = u.user_id
        GROUP BY u.user_id
        ORDER BY u.user_id DESC
    ')->fetchAll()
    : [];
