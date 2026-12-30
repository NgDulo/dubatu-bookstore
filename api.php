<?php
// =============================================================================
// File: api.php
// Vai trò: REST API JSON phục vụ ứng dụng đối tác / Mobile App.
// Gồm 3 endpoint:
//   1) GET  api.php?action=init         : Danh mục, 140 sách (kèm URL QR) & voucher (KHÔNG lộ đơn hàng).
//   2) POST api.php?action=check_promo  : Kiểm tra điều kiện & tính tiền giảm (evaluatePromotion).
//   3) POST api.php?action=create_order : Tạo đơn nguyên tử ACID (yêu cầu X-Api-Key), trả URL QR SVG nội bộ.
// Ánh xạ báo cáo: FR-11, BR-01..BR-05, NFR-01, NFR-02, NFR-04.
// =============================================================================
require_once __DIR__ . '/config/db.php';

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, X-Api-Key");
header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

// Khóa xác thực cho ứng dụng đối tác (ưu tiên biến môi trường khi deploy)
define('PARTNER_API_KEY', getenv('PARTNER_API_KEY') ?: 'DUBATU-PARTNER-2026');

function sendJson($statusCode, $payload) {
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$action = $_GET['action'] ?? '';

// =========================================================================
// 1. GET api.php?action=init — Lấy danh mục, sách (kèm URL QR) & voucher
// =========================================================================
if ($action === 'init' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $categories = $conn->query("
            SELECT category_id, parent_id, name, slug, icon
            FROM categories
            ORDER BY parent_id ASC, category_id ASC
        ")->fetchAll();

        $books = $conn->query("
            SELECT b.*, c.name AS category_name, c.slug AS category_slug, c.parent_id
            FROM books b
            JOIN categories c ON b.category_id = c.category_id
            ORDER BY b.sold_count DESC
        ")->fetchAll();

        foreach ($books as &$b) {
            $b['qr_info_url'] = buildAbsoluteAppUrl(buildBookQrUrl($b));
        }
        unset($b);

        $promotions = $conn->query("
            SELECT promo_id, promo_code, title, description, discount_percent,
                   max_discount, min_order_value, end_date, first_order_only
            FROM promotions
            WHERE is_active = 1 AND end_date >= CURDATE()
            ORDER BY first_order_only DESC, min_order_value ASC
        ")->fetchAll();

        // Không trả danh sách đơn hàng công khai để bảo vệ thông tin khách hàng (NFR-06)
        sendJson(200, [
            "status"     => "success",
            "categories" => $categories,
            "books"      => $books,
            "promotions" => $promotions
        ]);
    } catch (Exception $e) {
        sendJson(500, ["status" => "error", "message" => "Lỗi tải dữ liệu hệ thống."]);
    }
}

// =========================================================================
// 2. POST api.php?action=check_promo — Kiểm tra điều kiện & tính tiền giảm
// =========================================================================
if ($action === 'check_promo' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data       = json_decode(file_get_contents("php://input"), true);
    $code       = strtoupper(trim($data['promo_code'] ?? ''));
    $orderTotal = floatval($data['order_total'] ?? 0);
    $phone      = trim($data['customer_phone'] ?? '');

    if ($code === '' || $orderTotal <= 0) {
        sendJson(400, ["status" => "error", "message" => "Vui lòng truyền mã khuyến mãi và tổng tiền hợp lệ."]);
    }

    // Đánh giá voucher bằng hàm tập trung evaluatePromotion() (BR-02, BR-03)
    $check = evaluatePromotion($conn, $code, $orderTotal, $phone, null);
    if (!$check['ok']) {
        sendJson($check['code'], ["status" => "error", "message" => $check['message']]);
    }
    $promo = $check['promo'];

    sendJson(200, [
        "status"          => "success",
        "promo"           => [
            "promo_code"       => $promo['promo_code'],
            "title"            => $promo['title'],
            "discount_percent" => (int)$promo['discount_percent'],
            "max_discount"     => (float)$promo['max_discount'],
            "min_order_value"  => (float)$promo['min_order_value'],
            "first_order_only" => (int)$promo['first_order_only']
        ],
        "discount_amount" => $check['discount'],
        "final_amount"    => $check['final'],
        "message"         => $check['message']
    ]);
}

// =========================================================================
// 3. POST api.php?action=create_order — Tạo đơn trong Transaction & VietQR
// =========================================================================
if ($action === 'create_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Kiểm tra API Key của ứng dụng đối tác (dùng hàm dùng chung getHttpHeader + hash_equals)
    $apiKey = getHttpHeader('X-Api-Key');
    if ($apiKey === '' || !hash_equals(PARTNER_API_KEY, $apiKey)) {
        sendJson(401, ["status" => "error", "message" => "Thiếu hoặc sai khóa xác thực X-Api-Key."]);
    }

    $data = json_decode(file_get_contents("php://input"), true);
    if (!is_array($data)) {
        sendJson(400, ["status" => "error", "message" => "Dữ liệu JSON không hợp lệ."]);
    }

    $customerName    = trim($data['customer_name'] ?? '');
    $customerPhone   = trim($data['customer_phone'] ?? '');
    $customerAddress = trim($data['customer_address'] ?? '');
    $paymentMethod   = strtoupper(trim($data['payment_method'] ?? 'BANK_QR'));
    $promoCode       = strtoupper(trim($data['promo_code'] ?? ''));
    $rawItems        = $data['items'] ?? [];

    if ($customerName === '' || $customerPhone === '' || $customerAddress === '' || !is_array($rawItems) || empty($rawItems)) {
        sendJson(400, ["status" => "error", "message" => "Vui lòng nhập đầy đủ thông tin giao hàng và danh sách sách."]);
    }

    if (!in_array($paymentMethod, ['BANK_QR', 'VIETQR', 'COD'], true)) {
        sendJson(400, ["status" => "error", "message" => "Phương thức thanh toán chỉ hỗ trợ BANK_QR hoặc COD."]);
    }

    // Gom nhóm số lượng theo book_id và sắp xếp tăng dần để tránh deadlock khi khóa dòng
    $requestedQty = [];
    foreach ($rawItems as $item) {
        $bid = intval($item['book_id'] ?? 0);
        $qty = intval($item['qty'] ?? 0);
        if ($bid <= 0 || $qty <= 0) {
            sendJson(400, ["status" => "error", "message" => "Mã sách (book_id) và số lượng (qty) phải là số nguyên dương."]);
        }
        $requestedQty[$bid] = ($requestedQty[$bid] ?? 0) + $qty;
    }
    ksort($requestedQty);

    try {
        $conn->beginTransaction();

        // 1. Đọc lại giá và khóa tồn kho từ CSDL (bỏ qua hoàn toàn giá phía client gửi)
        $totalAmount   = 0;
        $verifiedItems = [];
        $lockStmt      = $conn->prepare("SELECT book_id, title, discount_price, stock FROM books WHERE book_id = ? FOR UPDATE");

        foreach ($requestedQty as $bid => $qty) {
            $lockStmt->execute([$bid]);
            $book = $lockStmt->fetch();

            if (!$book) {
                $conn->rollBack();
                sendJson(404, ["status" => "error", "message" => "Không tìm thấy sách có book_id = {$bid}."]);
            }

            if ((int)$book['stock'] < $qty) {
                $conn->rollBack();
                sendJson(409, [
                    "status"  => "error",
                    "message" => "Sách '{$book['title']}' chỉ còn {$book['stock']} cuốn trong kho, không đủ số lượng {$qty}."
                ]);
            }

            $unitPrice = (float)$book['discount_price'];
            $totalAmount += $unitPrice * $qty;
            $verifiedItems[] = [
                'book_id'    => (int)$book['book_id'],
                'qty'        => $qty,
                'unit_price' => $unitPrice
            ];
        }

        // 2. Xác thực và tính lại Voucher phía máy chủ (BR-02, BR-03)
        $discountAmount = 0;
        $appliedCode    = null;

        if ($promoCode !== '') {
            $promoCheck = evaluatePromotion($conn, $promoCode, (float)$totalAmount, $customerPhone, null);
            if (!$promoCheck['ok']) {
                $conn->rollBack();
                sendJson($promoCheck['code'], ["status" => "error", "message" => $promoCheck['message']]);
            }
            $discountAmount = $promoCheck['discount'];
            $appliedCode    = $promoCheck['promo']['promo_code'];
        }

        $finalAmount = max(0, $totalAmount - $discountAmount);

        // 3. Sinh mã đơn duy nhất DBT + 6 chữ số (BR-05)
        $orderCode = generateUniqueOrderCode($conn);

        // 4. Tự sinh URL ảnh QR SVG nội bộ & chuỗi EMVCo/NAPAS 247 (KHÔNG gọi bên thứ 3)
        $isQrMethod    = in_array($paymentMethod, ['BANK_QR', 'VIETQR'], true);
        $vietqrUrl     = $isQrMethod ? buildVietQrUrl($finalAmount, $orderCode) : null;
        $qrFullUrl     = ($vietqrUrl !== null) ? buildAbsoluteAppUrl($vietqrUrl) : null;
        $qrPayload     = $isQrMethod ? buildLocalQrPayload($finalAmount, $orderCode) : null;
        $paymentStatus = $isQrMethod ? 'Chờ thanh toán QR' : 'Thanh toán COD';

        // 5. Lưu orders, order_items và cập nhật tồn kho + lượt bán
        $insertOrder = $conn->prepare("
            INSERT INTO orders (
                order_code, user_id, customer_name, customer_phone, customer_address,
                promo_code, total_amount, discount_amount, final_amount,
                payment_method, payment_status, vietqr_url
            ) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $insertOrder->execute([
            $orderCode, $customerName, $customerPhone, $customerAddress,
            $appliedCode, $totalAmount, $discountAmount, $finalAmount,
            $paymentMethod, $paymentStatus, $vietqrUrl
        ]);
        $orderId = (int)$conn->lastInsertId();

        $insertItem = $conn->prepare("INSERT INTO order_items (order_id, book_id, quantity, unit_price) VALUES (?, ?, ?, ?)");
        $updateBook = $conn->prepare("UPDATE books SET stock = stock - ?, sold_count = sold_count + ? WHERE book_id = ?");

        foreach ($verifiedItems as $vi) {
            $insertItem->execute([$orderId, $vi['book_id'], $vi['qty'], $vi['unit_price']]);
            $updateBook->execute([$vi['qty'], $vi['qty'], $vi['book_id']]);
        }

        $conn->commit();

        sendJson(201, [
            "status"          => "success",
            "order_id"        => $orderId,
            "order_code"      => $orderCode,
            "total_amount"    => $totalAmount,
            "discount_amount" => $discountAmount,
            "final_amount"    => $finalAmount,
            "payment_method"  => $paymentMethod,
            "payment_status"  => $paymentStatus,
            "qr_mode"         => $isQrMethod ? "SELF_HOSTED_EMV_NAPAS" : null,
            "qr_url"          => $qrFullUrl,
            "vietqr_url"      => $qrFullUrl,
            "qr_payload"      => $qrPayload,
            "bank_info"       => $isQrMethod ? [
                "bank"         => VIETQR_BANK_NAME,
                "bank_bin"     => LocalQr::resolveBankBin(VIETQR_BANK_ID),
                "account_no"   => VIETQR_ACCOUNT_NO,
                "account_name" => VIETQR_ACCOUNT_NAME,
                "content"      => "THANH TOAN " . $orderCode
            ] : null
        ]);

    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        sendJson(500, ["status" => "error", "message" => "Lỗi xử lý đơn hàng: " . $e->getMessage()]);
    }
}

// Endpoint không hợp lệ
sendJson(404, ["status" => "error", "message" => "Endpoint hoặc phương thức HTTP không được hỗ trợ."]);
?>