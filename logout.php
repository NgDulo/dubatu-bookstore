<?php
// File: logout.php — Đăng xuất an toàn, dọn sạch giỏ tạm phiên để tránh lẫn giữa các tài khoản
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
