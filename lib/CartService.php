<?php
// =============================================================================
// File: lib/CartService.php
// Vai trò: Nghiệp vụ Giỏ hàng chọn lọc & Cây danh mục 2 cấp động.
// Ánh xạ báo cáo: FR-01 (Danh mục động), FR-02 & FR-03 (Giỏ hàng chọn lọc,
//                 kiểm tra books.stock, đồng bộ bền vững bảng user_cart).
// =============================================================================

/**
 * Đếm tổng số lượng cuốn sách đang có trong giỏ phiên hiện tại (hiển thị badge Header).
 */
function getCartTotalQty(): int
{
    $count = 0;
    foreach (($_SESSION['cart'] ?? []) as $item) {
        $count += (int)($item['qty'] ?? 0);
    }
    return $count;
}

/**
 * Lọc danh sách sản phẩm ĐANG ĐƯỢC TÍCH CHỌN (selected = true) để thanh toán (FR-03).
 */
function getSelectedCartItems(): array
{
    $selected = [];
    foreach (($_SESSION['cart'] ?? []) as $id => $item) {
        if (!empty($item['selected'])) {
            $selected[$id] = $item;
        }
    }
    return $selected;
}

/**
 * Đồng bộ giỏ hàng hiện tại trong Session xuống bảng user_cart khi khách đã đăng nhập.
 */
function syncCartToDb(PDO $conn): void
{
    if (!isLoggedIn() || isAdmin()) {
        return;
    }
    $userId = (int)$_SESSION['user']['user_id'];

    $conn->prepare("DELETE FROM user_cart WHERE user_id = ?")->execute([$userId]);
    if (empty($_SESSION['cart'])) {
        return;
    }

    $ins = $conn->prepare("
        INSERT INTO user_cart (user_id, book_id, quantity, selected)
        VALUES (?, ?, ?, ?)
    ");
    foreach ($_SESSION['cart'] as $bid => $item) {
        $ins->execute([
            $userId,
            (int)$bid,
            max(1, (int)$item['qty']),
            !empty($item['selected']) ? 1 : 0,
        ]);
    }
}

/**
 * Tải giỏ hàng đã lưu từ bảng user_cart và GỘP với giỏ tạm (chặn cộng vượt tồn kho).
 * Được gọi ngay sau khi đăng nhập thành công (login.php) hoặc mở phiên mới.
 */
function loadCartFromDb(PDO $conn): void
{
    if (!isLoggedIn() || isAdmin()) {
        return;
    }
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
        $bid   = (int)$row['book_id'];
        $stock = (int)$row['stock'];
        if ($stock <= 0) {
            continue;
        }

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
                'selected'   => ((int)$row['selected'] === 1),
            ];
        }
    }

    $_SESSION['cart']        = $merged;
    $_SESSION['cart_loaded'] = true;
    syncCartToDb($conn);
}

/**
 * Làm mới giá bán và tồn kho mới nhất từ CSDL cho mọi sản phẩm trong giỏ (tránh hiển thị giá/kho cũ).
 */
function refreshCartItemsFromDb(PDO $conn): void
{
    if (empty($_SESSION['cart'])) {
        return;
    }
    $ids          = array_map('intval', array_keys($_SESSION['cart']));
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt         = $conn->prepare("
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
        $db    = $dbBooks[$bidInt];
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

/**
 * Thêm sách vào giỏ hàng có kiểm tra tồn kho thực tế (hỗ trợ cả "Thêm giỏ" lẫn "Mua ngay").
 */
function addBookToCart(PDO $conn, int $bookId, int $qty = 1, bool $buyNow = false): array
{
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

    // Nếu bấm "Mua ngay": tạm bỏ chọn các món khác trong giỏ để chỉ thanh toán món vừa bấm
    if ($buyNow) {
        foreach ($_SESSION['cart'] as $k => $v) {
            $_SESSION['cart'][$k]['selected'] = false;
        }
    }

    $currentQty   = isset($_SESSION['cart'][$bookId]) ? (int)$_SESSION['cart'][$bookId]['qty'] : 0;
    $newQty       = $buyNow ? $qty : min($stock, $currentQty + $qty);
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
        'selected'   => true,
    ];

    syncCartToDb($conn);

    return [
        'ok'         => true,
        'cart_count' => getCartTotalQty(),
        'item_qty'   => $newQty,
        'title'      => $book['title'],
        'message'    => $reachedLimit
            ? "Đã cập nhật tối đa {$stock} cuốn theo tồn kho hiện có."
            : "Đã thêm \"{$book['title']}\" vào giỏ hàng.",
    ];
}

/**
 * Xây dựng cây danh mục 2 cấp (cha -> con) kèm số lượng sản phẩm động từ CSDL (FR-01).
 */
function getCategoriesWithCounts(PDO $conn): array
{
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
            $byId[$pid]['children'][]   = $cat;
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
