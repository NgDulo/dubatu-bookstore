<?php
// =============================================================================
// File: cart_add.php
// Vai trò: Endpoint AJAX POST thêm nhanh sản phẩm vào giỏ (có CSRF & kiểm tra kho).
// Ánh xạ báo cáo: FR-02, FR-03, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Phương thức không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!verifyCsrfToken()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Phiên làm việc hết hạn, vui lòng tải lại trang.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$bookId = intval($_POST['book_id'] ?? 0);
$qty    = max(1, intval($_POST['quantity'] ?? 1));

$result = addBookToCart($conn, $bookId, $qty, false);
if (!$result['ok']) {
    http_response_code(422);
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
exit;
?>
