<?php
// =============================================================================
// File: admin_logout.php
// Vai trò: Đăng xuất an toàn khỏi Cổng quản trị và quay về admin_login.php.
// Ánh xạ báo cáo: FR-08, NFR-03 (session_regenerate_id chống giữ phiên cũ).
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

header('Location: admin_login.php');
exit;
