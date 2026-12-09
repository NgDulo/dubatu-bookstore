<?php
// File: config/db.php
ob_start();

if (session_status() === PHP_SESSION_NONE) {
    // Giữ giỏ hàng trên trình duyệt trong 7 ngày
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ||
        ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443)
    );
    ini_set('session.gc_maxlifetime', 604800);
    session_set_cookie_params([
        'lifetime' => 604800,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Nạp file cấu hình riêng trên hosting (nếu có, ví dụ InfinityFree / cPanel)
$localEnvConfig = [];
$envFilePath = __DIR__ . '/env.php';
if (is_file($envFilePath)) {
    $loaded = require $envFilePath;
    if (is_array($loaded)) {
        $localEnvConfig = $loaded;
    }
}

$envGet = function (array $keys, $default = '') use ($localEnvConfig) {
    foreach ($keys as $k) {
        if (array_key_exists($k, $localEnvConfig) && $localEnvConfig[$k] !== '' && $localEnvConfig[$k] !== null) {
            return $localEnvConfig[$k];
        }
        $val = getenv($k);
        if ($val !== false && $val !== '') {
            return $val;
        }
        if (isset($_ENV[$k]) && $_ENV[$k] !== '') {
            return $_ENV[$k];
        }
    }
    return $default;
};

// Hỗ trợ chuỗi kết nối DATABASE_URL / MYSQL_URL (Render, Railway, Aiven, TiDB...)
$dbUrl = $envGet(['DATABASE_URL', 'MYSQL_URL', 'JAWSDB_URL', 'CLEARDB_DATABASE_URL'], '');
if ($dbUrl !== '' && ($parsedUrl = parse_url($dbUrl))) {
    $host     = $parsedUrl['host'] ?? 'localhost';
    $port     = (string)($parsedUrl['port'] ?? '3306');
    $dbname   = isset($parsedUrl['path']) ? ltrim($parsedUrl['path'], '/') : 'BookstoreDB';
    $username = isset($parsedUrl['user']) ? rawurldecode($parsedUrl['user']) : 'root';
    $password = isset($parsedUrl['pass']) ? rawurldecode($parsedUrl['pass']) : '';
    $useSsl   = (stripos($dbUrl, 'ssl') !== false || $port === '4000');
} else {
    $host     = $envGet(['DB_HOST', 'MYSQLHOST'], 'localhost');
    $port     = (string)$envGet(['DB_PORT', 'MYSQLPORT'], '3306');
    $dbname   = $envGet(['DB_NAME', 'MYSQLDATABASE'], 'BookstoreDB');
    $username = $envGet(['DB_USER', 'MYSQLUSER'], 'root');
    $password = $envGet(['DB_PASS', 'DB_PASSWORD', 'MYSQLPASSWORD'], '');
    $sslRaw   = strtolower((string)$envGet(['DB_SSL', 'MYSQL_SSL'], ''));
    $useSsl   = in_array($sslRaw, ['1', 'true', 'yes', 'required'], true) || $port === '4000';
}

// Thông tin tài khoản nhận thanh toán VietQR (MB Bank)
define('VIETQR_BANK_ID', $envGet(['VIETQR_BANK_ID'], 'MB'));
define('VIETQR_BANK_NAME', $envGet(['VIETQR_BANK_NAME'], 'MB Bank (Ngân hàng Quân Đội)'));
define('VIETQR_ACCOUNT_NO', $envGet(['VIETQR_ACCOUNT_NO'], '1205407868'));
define('VIETQR_ACCOUNT_NAME', $envGet(['VIETQR_ACCOUNT_NAME'], 'NGUYEN THI ANH THU'));

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
    $pdoOptions = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    if ($useSsl && defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
        $sslCa = $envGet(['DB_SSL_CA'], '');
        if ($sslCa !== '' && is_file($sslCa)) {
            $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
        } elseif (is_file('/etc/ssl/certs/ca-certificates.crt')) {
            $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = '/etc/ssl/certs/ca-certificates.crt';
        }
        $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }
    $conn = new PDO($dsn, $username, $password, $pdoOptions);

    // Chỉ kiểm tra tạo bảng user_cart 1 lần mỗi phiên để tránh chạy DDL trên mọi request
    if (empty($_SESSION['_user_cart_table_checked'])) {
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
        $_SESSION['_user_cart_table_checked'] = true;
    }
} catch (PDOException $e) {
    die("Lỗi kết nối cơ sở dữ liệu: " . htmlspecialchars($e->getMessage()));
}

function formatVND($num) {
    return number_format((float)$num, 0, ',', '.') . 'đ';
}

function calcDiscountPercent($price, $discountPrice) {
    $p = (float)$price;
    $d = (float)$discountPrice;
    if ($p <= 0 || $d >= $p) return 0;
    return (int)round((1 - ($d / $p)) * 100);
}

function isLoggedIn() {
    return isset($_SESSION['user']) && !empty($_SESSION['user']['user_id']);
}

function isAdmin() {
    return isLoggedIn() && ($_SESSION['user']['role'] ?? '') === 'admin';
}

function currentUser() {
    return $_SESSION['user'] ?? null;
}

function csrfToken() {
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

function csrfField() {
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrfToken($token = null) {
    $provided = $token ?? ($_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $expected = $_SESSION['_csrf_token'] ?? '';
    return $expected !== '' && is_string($provided) && hash_equals($expected, $provided);
}

function buildVietQrUrl($amount, $orderCode) {
    $amountInt = max(0, (int)round($amount));
    $memo = rawurlencode("THANH TOAN " . $orderCode);
    $accName = rawurlencode(VIETQR_ACCOUNT_NAME);
    return "https://img.vietqr.io/image/" . VIETQR_BANK_ID . "-" . VIETQR_ACCOUNT_NO
         . "-compact2.png?amount={$amountInt}&addInfo={$memo}&accountName={$accName}";
}

function buildBookQrUrl($book) {
    $lines = [
        "DUBATU BOOKSTORE",
        "Ten: " . $book['title'],
        "ISBN: " . $book['isbn'],
        "Tac gia: " . $book['author'],
        "NXB: " . $book['publisher'],
        "Gia: " . formatVND($book['discount_price'])
    ];
    $payload = rawurlencode(implode("\n", $lines));
    return "https://api.qrserver.com/v1/create-qr-code/?size=300x300&margin=16&ecc=M&charset-source=UTF-8&charset-target=UTF-8&data={$payload}";
}

function generateUniqueOrderCode(PDO $conn) {
    $checkStmt = $conn->prepare("SELECT 1 FROM orders WHERE order_code = ? LIMIT 1");
    for ($attempt = 0; $attempt < 15; $attempt++) {
        $candidate = "DBT" . str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $checkStmt->execute([$candidate]);
        if (!$checkStmt->fetch()) {
            return $candidate;
        }
    }
    throw new Exception("Không thể sinh mã đơn hàng duy nhất. Vui lòng thử lại.");
}

// Hoàn trả tồn kho và giảm sold_count khi đơn hàng bị hủy (BR-06)
function restoreOrderStock(PDO $conn, int $orderId) {
    $itemsStmt = $conn->prepare("SELECT book_id, quantity FROM order_items WHERE order_id = ? ORDER BY book_id ASC");
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll();

    $restoreStmt = $conn->prepare("
        UPDATE books
        SET stock = stock + ?, sold_count = GREATEST(0, sold_count - ?)
        WHERE book_id = ?
    ");
    foreach ($items as $it) {
        $qty = max(0, (int)$it['quantity']);
        if ($qty > 0) {
            $restoreStmt->execute([$qty, $qty, (int)$it['book_id']]);
        }
    }
}

function getOrderStatusMeta(string $status) {
    switch ($status) {
        case 'Chờ quét VietQR':
            return ['bg' => 'bg-amber-50 text-amber-800 border-amber-200', 'dot' => 'bg-amber-500', 'icon' => 'fa-qrcode'];
        case 'Đã thanh toán':
            return ['bg' => 'bg-emerald-50 text-emerald-800 border-emerald-200', 'dot' => 'bg-emerald-500', 'icon' => 'fa-circle-check'];
        case 'Thanh toán COD':
            return ['bg' => 'bg-sky-50 text-sky-800 border-sky-200', 'dot' => 'bg-sky-500', 'icon' => 'fa-truck'];
        case 'Đang giao':
            return ['bg' => 'bg-indigo-50 text-indigo-800 border-indigo-200', 'dot' => 'bg-indigo-500', 'icon' => 'fa-truck-fast'];
        case 'Hoàn tất':
            return ['bg' => 'bg-[#EDF4F0] text-[#1B4332] border-[#C6DDD0]', 'dot' => 'bg-[#1B4332]', 'icon' => 'fa-check-double'];
        case 'Đã hủy':
            return ['bg-rose-50 text-rose-700 border-rose-200', 'dot' => 'bg-rose-500', 'icon' => 'fa-ban'];
        default:
            return ['bg-stone-100 text-stone-700 border-stone-200', 'dot' => 'bg-stone-400', 'icon' => 'fa-clock'];
    }
}

function getCartTotalQty() {
    $count = 0;
    foreach (($_SESSION['cart'] ?? []) as $item) {
        $count += (int)($item['qty'] ?? 0);
    }
    return $count;
}

// Đồng bộ giỏ hàng hiện tại vào CSDL khi đã đăng nhập
function syncCartToDb(PDO $conn) {
    if (!isLoggedIn()) return;
    $userId = (int)$_SESSION['user']['user_id'];

    $conn->prepare("DELETE FROM user_cart WHERE user_id = ?")->execute([$userId]);
    if (empty($_SESSION['cart'])) return;

    $ins = $conn->prepare("
        INSERT INTO user_cart (user_id, book_id, quantity, selected)
        VALUES (?, ?, ?, ?)
    ");
    foreach ($_SESSION['cart'] as $bid => $item) {
        $ins->execute([
            $userId,
            (int)$bid,
            max(1, (int)$item['qty']),
            !empty($item['selected']) ? 1 : 0
        ]);
    }
}

// Tải lại các sản phẩm đã thêm từ trước trong CSDL vào Session (gộp với giỏ tạm nếu có)
function loadCartFromDb(PDO $conn) {
    if (!isLoggedIn()) return;
    $userId = (int)$_SESSION['user']['user_id'];

    $stmt = $conn->prepare("
        SELECT uc.book_id, uc.quantity, uc.selected,
               b.title, b.discount_price, b.price AS list_price, b.image_url, b.stock, b.author
        FROM user_cart uc
        JOIN books b ON uc.book_id = b.book_id
        WHERE uc.user_id = ?
        ORDER BY uc.id ASC
    ");
    $stmt->execute([$userId]);
    $savedRows = $stmt->fetchAll();

    $merged = $_SESSION['cart'] ?? [];
    foreach ($savedRows as $row) {
        $bid = (int)$row['book_id'];
        $stock = (int)$row['stock'];
        if ($stock <= 0) continue;

        if (isset($merged[$bid])) {
            $merged[$bid]['qty']        = min($stock, (int)$merged[$bid]['qty'] + (int)$row['quantity']);
            $merged[$bid]['selected']   = true;
            $merged[$bid]['price']      = (float)$row['discount_price'];
            $merged[$bid]['list_price'] = (float)$row['list_price'];
            $merged[$bid]['stock']      = $stock;
            $merged[$bid]['author']     = $row['author'];
        } else {
            $merged[$bid] = [
                'book_id'    => $bid,
                'title'      => $row['title'],
                'author'     => $row['author'],
                'price'      => (float)$row['discount_price'],
                'list_price' => (float)$row['list_price'],
                'image'      => $row['image_url'],
                'stock'      => $stock,
                'qty'        => min($stock, max(1, (int)$row['quantity'])),
                'selected'   => ((int)$row['selected'] === 1)
            ];
        }
    }

    $_SESSION['cart'] = $merged;
    $_SESSION['cart_loaded'] = true;
    syncCartToDb($conn);
}

// Làm mới giá, tồn kho và thông tin sách trong session từ DB để đảm bảo luôn chính xác
function refreshCartItemsFromDb(PDO $conn) {
    if (empty($_SESSION['cart'])) return;
    $ids = array_map('intval', array_keys($_SESSION['cart']));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("
        SELECT book_id, title, author, price, discount_price, image_url, stock
        FROM books
        WHERE book_id IN ({$placeholders})
    ");
    $stmt->execute($ids);
    $dbBooks = [];
    foreach ($stmt->fetchAll() as $row) {
        $dbBooks[(int)$row['book_id']] = $row;
    }

    $changed = false;
    foreach ($_SESSION['cart'] as $bid => $item) {
        $bidInt = (int)$bid;
        if (!isset($dbBooks[$bidInt])) {
            unset($_SESSION['cart'][$bid]);
            $changed = true;
            continue;
        }
        $db = $dbBooks[$bidInt];
        $stock = (int)$db['stock'];
        $_SESSION['cart'][$bid]['title']      = $db['title'];
        $_SESSION['cart'][$bid]['author']     = $db['author'];
        $_SESSION['cart'][$bid]['price']      = (float)$db['discount_price'];
        $_SESSION['cart'][$bid]['list_price'] = (float)$db['price'];
        $_SESSION['cart'][$bid]['image']      = $db['image_url'];
        $_SESSION['cart'][$bid]['stock']      = $stock;

        if ($stock <= 0) {
            $_SESSION['cart'][$bid]['selected'] = false;
            $changed = true;
        } elseif ($_SESSION['cart'][$bid]['qty'] > $stock) {
            $_SESSION['cart'][$bid]['qty'] = $stock;
            $changed = true;
        }
    }

    if ($changed) {
        syncCartToDb($conn);
    }
}

// Thêm sách vào giỏ hàng có kiểm tra tồn kho
function addBookToCart(PDO $conn, int $bookId, int $qty = 1, bool $buyNow = false) {
    $stmt = $conn->prepare("
        SELECT book_id, title, author, price, discount_price, image_url, stock
        FROM books
        WHERE book_id = ?
        LIMIT 1
    ");
    $stmt->execute([$bookId]);
    $book = $stmt->fetch();

    if (!$book) {
        return ['ok' => false, 'message' => 'Không tìm thấy sản phẩm yêu cầu.'];
    }
    $stock = (int)$book['stock'];
    if ($stock <= 0) {
        return ['ok' => false, 'message' => 'Sản phẩm hiện đã tạm hết hàng.'];
    }

    $qty = max(1, min($stock, $qty));

    if ($buyNow) {
        foreach ($_SESSION['cart'] as $k => $v) {
            $_SESSION['cart'][$k]['selected'] = false;
        }
    }

    $currentQty = isset($_SESSION['cart'][$bookId]) ? (int)$_SESSION['cart'][$bookId]['qty'] : 0;
    $newQty = $buyNow ? $qty : min($stock, $currentQty + $qty);
    $reachedLimit = (!$buyNow && ($currentQty + $qty) > $stock);

    $_SESSION['cart'][$bookId] = [
        'book_id'    => (int)$book['book_id'],
        'title'      => $book['title'],
        'author'     => $book['author'],
        'price'      => (float)$book['discount_price'],
        'list_price' => (float)$book['price'],
        'image'      => $book['image_url'],
        'stock'      => $stock,
        'qty'        => $newQty,
        'selected'   => true
    ];

    syncCartToDb($conn);

    return [
        'ok'         => true,
        'cart_count' => getCartTotalQty(),
        'item_qty'   => $newQty,
        'title'      => $book['title'],
        'message'    => $reachedLimit
            ? "Đã cập nhật tối đa {$stock} cuốn theo tồn kho hiện có."
            : "Đã thêm \"{$book['title']}\" vào giỏ hàng."
    ];
}

// Lấy cây danh mục kèm số lượng sản phẩm động
function getCategoriesWithCounts(PDO $conn) {
    $rows = $conn->query("
        SELECT c.*, COUNT(b.book_id) AS direct_count
        FROM categories c
        LEFT JOIN books b ON b.category_id = c.category_id
        GROUP BY c.category_id
        ORDER BY c.parent_id IS NOT NULL, c.parent_id ASC, c.category_id ASC
    ")->fetchAll();

    $byId = [];
    foreach ($rows as $r) {
        $r['direct_count'] = (int)$r['direct_count'];
        $r['total_count']  = $r['direct_count'];
        $r['children']     = [];
        $byId[(int)$r['category_id']] = $r;
    }

    $tree = [];
    foreach ($byId as $id => $cat) {
        if (!empty($cat['parent_id']) && isset($byId[(int)$cat['parent_id']])) {
            $pid = (int)$cat['parent_id'];
            $byId[$pid]['children'][] = $cat;
            $byId[$pid]['total_count'] += $cat['direct_count'];
        }
    }
    foreach ($byId as $id => $cat) {
        if (empty($cat['parent_id'])) {
            $tree[] = $cat;
        }
    }
    return ['tree' => $tree, 'flat' => array_values($byId), 'by_id' => $byId];
}

// Lấy danh sách các sản phẩm đang được tích chọn để thanh toán
function getSelectedCartItems() {
    $selected = [];
    foreach ($_SESSION['cart'] ?? [] as $id => $item) {
        if (!empty($item['selected'])) {
            $selected[$id] = $item;
        }
    }
    return $selected;
}

if (!isset($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

// Chuẩn hóa cờ 'selected' cho các item cũ trong session
foreach ($_SESSION['cart'] as $k => $v) {
    if (!array_key_exists('selected', $_SESSION['cart'][$k])) {
        $_SESSION['cart'][$k]['selected'] = true;
    }
}

// Tự động nạp giỏ hàng đã lưu từ trước khi người dùng mở web
if (isLoggedIn() && empty($_SESSION['cart_loaded'])) {
    loadCartFromDb($conn);
}
?>
