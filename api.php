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
// 3. POST api.php?action=create_order — Tạo đơn nguyên tử ACID & QR nội bộ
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

    if (!isQrPaymentMethod($paymentMethod) && $paymentMethod !== 'COD') {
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

    // Gọi hàm đặt hàng nguyên tử ACID dùng chung trong lib/OrderService.php
    $res = createOrderTransaction($conn, [
        'user_id'          => null,
        'customer_name'    => $customerName,
        'customer_phone'   => $customerPhone,
        'customer_address' => $customerAddress,
        'payment_method'   => $paymentMethod,
        'promo_code'       => $promoCode,
        'items'            => $requestedQty,
        'strict_promo'     => true,
    ]);

    if (!$res['ok']) {
        sendJson($res['http_code'], ["status" => "error", "message" => $res['message']]);
    }

    $isQrMethod = $res['is_qr_method'];
    $orderCode  = $res['order_code'];
    $qrFullUrl  = ($res['qr_relative_url'] !== null) ? buildAbsoluteAppUrl($res['qr_relative_url']) : null;
    $qrPayload  = $isQrMethod ? buildLocalQrPayload($res['final_amount'], $orderCode) : null;

    sendJson(201, [
        "status"          => "success",
        "order_id"        => $res['order_id'],
        "order_code"      => $orderCode,
        "total_amount"    => $res['total_amount'],
        "discount_amount" => $res['discount_amount'],
        "final_amount"    => $res['final_amount'],
        "payment_method"  => $res['payment_method'],
        "payment_status"  => $res['payment_status'],
        "qr_mode"         => $isQrMethod ? "SELF_HOSTED_EMV_NAPAS" : null,
        "qr_url"          => $qrFullUrl,
        "vietqr_url"      => $qrFullUrl,
        "qr_payload"      => $qrPayload,
        "bank_info"       => $isQrMethod ? [
            "bank"         => PAYMENT_BANK_NAME,
            "bank_bin"     => LocalQr::resolveBankBin(PAYMENT_BANK_ID),
            "account_no"   => PAYMENT_ACCOUNT_NO,
            "account_name" => PAYMENT_ACCOUNT_NAME,
            "content"      => "THANH TOAN " . $orderCode,
        ] : null,
    ]);
}

// Endpoint không hợp lệ
sendJson(404, ["status" => "error", "message" => "Endpoint hoặc phương thức HTTP không được hỗ trợ."]);
?>