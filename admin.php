<?php
// =============================================================================
// File: admin.php
// Vai trò: Bộ điều phối (Front Controller) của Cổng quản trị DUBATU Admin Portal.
// Thiết kế: Tách biệt HOÀN TOÀN khỏi giao diện cửa hàng khách hàng (header/footer).
// Các file con nằm trong thư mục /admin (bị .htaccess chặn truy cập trực tiếp):
//   - admin/actions.php       : Xử lý 12 thao tác POST (có CSRF & Transaction ACID).
//   - admin/data.php          : Truy vấn KPI & dữ liệu riêng của tab đang mở.
//   - admin/layout_header.php : Khung Sidebar trái + Topbar + 5 KPI tổng quan.
//   - admin/views/*.php       : Giao diện từng phân khu (orders, reconcile, books, promos, users).
//   - admin/layout_footer.php : Đóng khung HTML & tiện ích JS riêng cho Admin.
// =============================================================================
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/BankSync.php';

// 1. Kiểm tra phân quyền Quản trị viên (chưa đăng nhập -> chuyển tới cổng admin_login.php)
if (!isAdmin()) {
    header('Location: admin_login.php');
    exit;
}

// 2. Xác thực tham số tab hợp lệ (whitelist chống Include Injection)
$allowedTabs = ['orders', 'reconcile', 'books', 'promos', 'users'];
$activeTab   = $_GET['tab'] ?? 'orders';
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'orders';
}

// 3. Khởi tạo thông báo phản hồi & xử lý các yêu cầu POST
$msg = '';
$err = '';
require __DIR__ . '/admin/actions.php';

// 4. Đảm bảo $activeTab vẫn hợp lệ sau xử lý POST và nạp dữ liệu tương ứng
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'orders';
}
require __DIR__ . '/admin/data.php';

// 5. Render khung giao diện Admin độc lập + view của tab đang mở
require __DIR__ . '/admin/layout_header.php';
require __DIR__ . '/admin/views/' . $activeTab . '.php';
require __DIR__ . '/admin/layout_footer.php';
