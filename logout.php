<?php
// =============================================================================
// File: logout.php
// Vai trò: Đăng xuất an toàn cho khách hàng, dọn sạch giỏ tạm phiên (chống lẫn
//          tài khoản trên cùng trình duyệt) & tái tạo Session ID mới.
// Lưu ý: Giỏ hàng thành viên đã được đồng bộ bền vững trong bảng user_cart.
// Ánh xạ báo cáo: FR-08, NFR-03.
// =============================================================================
require_once __DIR__ . '/config/db.php';

unset(
    $_SESSION['user'],
    $_SESSION['cart'],
    $_SESSION['cart_loaded'],
    $_SESSION['applied_voucher']
);
$_SESSION['cart'] = [];
session_regenerate_id(true);

header("Location: index.php");
exit;
?>
