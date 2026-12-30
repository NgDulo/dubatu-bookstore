<?php
// =============================================================================
// File: config/db.php
// Vai trò: Điểm khởi tạo duy nhất cho môi trường Deploy (Docker / Render / TiDB Cloud).
// Luồng khởi chạy:
//   1) Nạp 4 thư viện nghiệp vụ dùng chung (LocalQr, Helpers, CartService, OrderService).
//   2) Khởi tạo Session bảo mật (HttpOnly, SameSite=Lax, tự bật Secure trên HTTPS).
//   3) Đọc toàn bộ cấu hình CSDL, Thanh toán & Bảo mật từ Biến môi trường (Env Vars).
//   4) Kết nối PDO MySQL/TiDB (tắt emulate prepares chống SQLi, hỗ trợ TLS cổng 4000).
//   5) Tự đảm bảo bảng/cột đối soát tồn tại 1 lần/phiên & khởi tạo giỏ hàng khách.
// =============================================================================

ob_start();

// Bước 0: Nạp các module thư viện dùng chung
require_once __DIR__ . '/../lib/LocalQr.php';
require_once __DIR__ . '/../lib/Helpers.php';
require_once __DIR__ . '/../lib/CartService.php';
require_once __DIR__ . '/../lib/OrderService.php';

// -----------------------------------------------------------------------------
// BƯỚC 1: KHỞI TẠO PHIÊN LÀM VIỆC AN TOÀN (NFR-03)
// -----------------------------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', '604800'); // Giữ phiên đăng nhập/giỏ hàng 7 ngày
    session_set_cookie_params([
        'lifetime' => 604800,
        'path'     => '/',
        'secure'   => isHttpsRequest(), // Tự bật cờ Secure khi chạy qua HTTPS (Render)
        'httponly' => true,             // Chặn JavaScript đọc cookie (chống đánh cắp phiên XSS)
        'samesite' => 'Lax',            // Giảm thiểu rủi ro CSRF liên trang
    ]);
    session_start();
}

// -----------------------------------------------------------------------------
// BƯỚC 2: ĐỌC BIẾN MÔI TRƯỜNG DEPLOY (BỎ HOÀN TOÀN CẤU HÌNH LOCALHOST/XAMPP)
// -----------------------------------------------------------------------------
$envGet = static function (array $keys, string $default = ''): string {
    foreach ($keys as $k) {
        $val = getenv($k);
        if ($val !== false && $val !== '') {
            return (string)$val;
        }
        if (isset($_ENV[$k]) && $_ENV[$k] !== '') {
            return (string)$_ENV[$k];
        }
    }
    return $default;
};

// Hỗ trợ chuỗi kết nối DATABASE_URL / MYSQL_URL chuẩn Cloud PaaS (Render, Railway, Aiven, TiDB)
$dbUrl = $envGet(['DATABASE_URL', 'MYSQL_URL', 'JAWSDB_URL', 'CLEARDB_DATABASE_URL']);
if ($dbUrl !== '' && ($parsedUrl = parse_url($dbUrl))) {
    $host     = $parsedUrl['host'] ?? '';
    $port     = (string)($parsedUrl['port'] ?? '3306');
    $dbname   = isset($parsedUrl['path']) ? ltrim($parsedUrl['path'], '/') : '';
    $username = isset($parsedUrl['user']) ? rawurldecode($parsedUrl['user']) : '';
    $password = isset($parsedUrl['pass']) ? rawurldecode($parsedUrl['pass']) : '';
    $useSsl   = (stripos($dbUrl, 'ssl') !== false || $port === '4000');
} else {
    $host     = $envGet(['DB_HOST', 'MYSQLHOST']);
    $port     = $envGet(['DB_PORT', 'MYSQLPORT'], '3306');
    $dbname   = $envGet(['DB_NAME', 'MYSQLDATABASE']);
    $username = $envGet(['DB_USER', 'MYSQLUSER']);
    $password = $envGet(['DB_PASS', 'DB_PASSWORD', 'MYSQLPASSWORD']);
    $sslRaw   = strtolower($envGet(['DB_SSL', 'MYSQL_SSL']));
    $useSsl   = in_array($sslRaw, ['1', 'true', 'yes', 'required'], true) || $port === '4000';
}

if ($host === '' || $dbname === '' || $username === '') {
    http_response_code(503);
    error_log('[DUBATU] Thiếu biến môi trường CSDL bắt buộc (DB_HOST, DB_NAME, DB_USER).');
    die('Hệ thống chưa được cấu hình biến môi trường cơ sở dữ liệu để vận hành.');
}

// Hằng số cấu hình tài khoản ngân hàng (tự sinh QR nội bộ), Webhook & Pull Sync
define('PAYMENT_BANK_ID',      $envGet(['PAYMENT_BANK_ID', 'VIETQR_BANK_ID'], 'MB'));
define('PAYMENT_BANK_NAME',    $envGet(['PAYMENT_BANK_NAME', 'VIETQR_BANK_NAME'], 'MB Bank (Ngân hàng TMCP Quân Đội)'));
define('PAYMENT_ACCOUNT_NO',   $envGet(['PAYMENT_ACCOUNT_NO', 'VIETQR_ACCOUNT_NO'], '009343021111'));
define('PAYMENT_ACCOUNT_NAME', $envGet(['PAYMENT_ACCOUNT_NAME', 'VIETQR_ACCOUNT_NAME'], 'NGUYEN DUC LONG'));
define('WEBHOOK_SECRET',       $envGet(['WEBHOOK_SECRET'], 'DUBATU-WEBHOOK-2026'));
define('BANK_SYNC_API_URL',    $envGet(['BANK_SYNC_API_URL']));
define('BANK_SYNC_API_TOKEN',  $envGet(['BANK_SYNC_API_TOKEN']));

// Alias tương thích ngược cho các module cũ
define('VIETQR_BANK_ID',      PAYMENT_BANK_ID);
define('VIETQR_BANK_NAME',    PAYMENT_BANK_NAME);
define('VIETQR_ACCOUNT_NO',   PAYMENT_ACCOUNT_NO);
define('VIETQR_ACCOUNT_NAME', PAYMENT_ACCOUNT_NAME);

// -----------------------------------------------------------------------------
// BƯỚC 3: KẾT NỐI PDO & BẬT MÃ HÓA TLS CHO TIDB CLOUD (NFR-02, NFR-03)
// -----------------------------------------------------------------------------
try {
    $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
    $pdoOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false, // Prepared Statement thật tại DB engine (chống SQLi)
    ];

    if ($useSsl && defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
        $sslCa = $envGet(['DB_SSL_CA']);
        if ($sslCa !== '' && is_file($sslCa)) {
            $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
        } elseif (is_file('/etc/ssl/certs/ca-certificates.crt')) {
            $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
        }
        $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }

    $conn = new PDO($dsn, $username, $password, $pdoOptions);

    // -------------------------------------------------------------------------
    // BƯỚC 4: TỰ ĐẢM BẢO BẢNG/CỘT ĐỐI SOÁT DÒNG TIỀN (CHẠY 1 LẦN/PHIÊN)
    // -------------------------------------------------------------------------
    if (empty($_SESSION['_dubatu_schema_v4_checked'])) {
        $conn->exec("
            CREATE TABLE IF NOT EXISTS user_cart (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                book_id INT NOT NULL,
                quantity INT NOT NULL DEFAULT 1,
                selected TINYINT(1) NOT NULL DEFAULT 1,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_book (user_id, book_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $conn->exec("
            CREATE TABLE IF NOT EXISTS payment_transactions (
                tx_id INT AUTO_INCREMENT PRIMARY KEY,
                gateway_tx_id VARCHAR(100) NOT NULL,
                gateway_name VARCHAR(50) NOT NULL DEFAULT 'SELF_HOSTED',
                order_id INT DEFAULT NULL,
                extracted_order_code VARCHAR(30) DEFAULT NULL,
                transfer_amount DECIMAL(18,0) NOT NULL,
                transfer_content VARCHAR(500) NOT NULL,
                bank_account VARCHAR(50) DEFAULT '',
                transfer_time DATETIME DEFAULT CURRENT_TIMESTAMP,
                match_status VARCHAR(40) NOT NULL,
                note VARCHAR(300) DEFAULT '',
                raw_payload TEXT DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_gateway_tx_id (gateway_tx_id),
                KEY idx_ptx_order_id (order_id),
                KEY idx_ptx_match_status (match_status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $orderColsToEnsure = [
            'paid_amount'         => "ALTER TABLE orders ADD COLUMN paid_amount DECIMAL(18,0) NOT NULL DEFAULT 0",
            'overpaid_amount'     => "ALTER TABLE orders ADD COLUMN overpaid_amount DECIMAL(18,0) NOT NULL DEFAULT 0",
            'refund_status'       => "ALTER TABLE orders ADD COLUMN refund_status VARCHAR(30) NOT NULL DEFAULT 'NONE'",
            'refund_note'         => "ALTER TABLE orders ADD COLUMN refund_note VARCHAR(300) DEFAULT ''",
            'prev_payment_status' => "ALTER TABLE orders ADD COLUMN prev_payment_status VARCHAR(50) DEFAULT NULL",
            'cancel_reason'       => "ALTER TABLE orders ADD COLUMN cancel_reason VARCHAR(300) DEFAULT ''",
            'cancel_requested_at' => "ALTER TABLE orders ADD COLUMN cancel_requested_at DATETIME DEFAULT NULL",
        ];
        foreach ($orderColsToEnsure as $colName => $alterSql) {
            try {
                $colCheck = $conn->query("SHOW COLUMNS FROM orders LIKE " . $conn->quote($colName));
                if ($colCheck && !$colCheck->fetch()) {
                    $conn->exec($alterSql);
                }
            } catch (PDOException $e) {
                error_log('[DUBATU] Auto-migration skip (' . $colName . '): ' . $e->getMessage());
            }
        }
        $_SESSION['_dubatu_schema_v4_checked'] = true;
    }
} catch (PDOException $e) {
    http_response_code(503);
    error_log('[DUBATU] Lỗi kết nối CSDL: ' . $e->getMessage());
    die('Không thể kết nối tới cơ sở dữ liệu. Vui lòng thử lại sau ít phút.');
}

// -----------------------------------------------------------------------------
// BƯỚC 5: CHUẨN HÓA GIỎ HÀNG PHIÊN (CHỈ NẠP TỪ DB CHO TÀI KHOẢN KHÁCH HÀNG)
// -----------------------------------------------------------------------------
if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}
foreach ($_SESSION['cart'] as $k => $v) {
    if (!array_key_exists('selected', $_SESSION['cart'][$k])) {
        $_SESSION['cart'][$k]['selected'] = true;
    }
}
if (isLoggedIn() && !isAdmin() && empty($_SESSION['cart_loaded'])) {
    loadCartFromDb($conn);
}
