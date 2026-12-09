<?php
// File: config/env.example.php
// Khi deploy lên Shared Hosting (InfinityFree, cPanel, Hostinger...):
// 1. Copy file này thành: config/env.php
// 2. Điền thông tin MySQL mà nhà cung cấp hosting cấp cho bạn.
// Lưu ý: KHÔNG đẩy file config/env.php lên GitHub công khai.

return [
    'DB_HOST' => 'sqlXXX.infinityfree.com',
    'DB_PORT' => '3306',
    'DB_NAME' => 'if0_XXXXXXXX_bookstoredb',
    'DB_USER' => 'if0_XXXXXXXX',
    'DB_PASS' => 'MAT_KHAU_MYSQL_CUA_BAN',
    'DB_SSL'  => '0', // Đổi thành '1' nếu dùng TiDB Cloud hoặc Aiven MySQL
];
