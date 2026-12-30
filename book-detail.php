<?php
// =============================================================================
// File: book-detail.php
// Vai trò: Trang chi tiết sản phẩm (bìa 2:3, giá/tiết kiệm, tồn kho, thông số XB,
//          sách cùng chuyên mục & form Thêm vào giỏ / Mua ngay có CSRF).
// Ánh xạ báo cáo: FR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

$bookId = isset($_GET['id']) ? intval($_GET['id']) : 0;

$stmt = $conn->prepare("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug,
           pc.name AS parent_category_name, pc.slug AS parent_category_slug
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    LEFT JOIN categories pc ON c.parent_id = pc.category_id
    WHERE b.book_id = ?
");
$stmt->execute([$bookId]);
$book = $stmt->fetch();

$cartError = '';
if ($book && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrfToken()) {
        $cartError = "Phiên làm việc đã hết hạn. Vui lòng thử lại.";
    } else {
        $qty    = max(1, intval($_POST['quantity'] ?? 1));
        $action = $_POST['action'] ?? 'add';
        $result = addBookToCart($conn, $bookId, $qty, $action === 'buy_now');
        if ($result['ok']) {
            header("Location: " . ($action === 'buy_now' ? "checkout.php" : "cart.php"));
            exit;
        } else {
            $cartError = $result['message'];
        }
    }
}

$pageTitle = $book ? $book['title'] : 'Không tìm thấy sản phẩm';
require_once __DIR__ . '/header.php';

if (!$book) {
    echo '
    <main class="max-w-2xl mx-auto px-4 py-20 text-center space-y-4">
        <div class="w-16 h-16 mx-auto rounded-full bg-linen text-stone-400 flex items-center justify-center text-2xl">
            <i class="fa-solid fa-book-open"></i>
        </div>
        <h1 class="font-serif-editorial text-2xl font-bold text-ink">Không tìm thấy sản phẩm yêu cầu</h1>
        <p class="text-sm text-stone-500">Cuốn sách này có thể đã ngừng kinh doanh hoặc đường dẫn không còn chính xác.</p>
        <a href="category.php" class="inline-block bg-forest hover:bg-forest-hover text-white px-6 py-2.5 rounded-lg font-semibold text-xs transition">
            Quay lại tủ sách
        </a>
    </main>';
    require_once __DIR__ . '/footer.php';
    exit;
}

$discountPercent = calcDiscountPercent($book['price'], $book['discount_price']);
$savings         = max(0, (float)$book['price'] - (float)$book['discount_price']);
$stock           = (int)$book['stock'];
$isOutOfStock    = ($stock <= 0);

$relatedStmt = $conn->prepare("
    SELECT b.*, c.name AS category_name
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    WHERE b.category_id = ? AND b.book_id != ?
    ORDER BY b.sold_count DESC
    LIMIT 5
");
$relatedStmt->execute([$book['category_id'], $bookId]);
$relatedBooks = $relatedStmt->fetchAll();
?>

<main class="max-w-7xl mx-auto px-4 py-7 space-y-10 w-full">

    <!-- Breadcrumb -->
    <nav class="text-xs text-stone-500 flex items-center gap-2 flex-wrap">
        <a href="index.php" class="hover:text-forest transition">Trang chủ</a>
        <i class="fa-solid fa-chevron-right text-[9px] text-stone-400"></i>
        <?php if (!empty($book['parent_category_name'])): ?>
            <a href="category.php?slug=<?= urlencode($book['parent_category_slug']) ?>" class="hover:text-forest transition">
                <?= htmlspecialchars($book['parent_category_name']) ?>
            </a>
            <i class="fa-solid fa-chevron-right text-[9px] text-stone-400"></i>
        <?php endif; ?>
        <a href="category.php?slug=<?= urlencode($book['category_slug']) ?>" class="hover:text-forest transition">
            <?= htmlspecialchars($book['category_name']) ?>
        </a>
        <i class="fa-solid fa-chevron-right text-[9px] text-stone-400"></i>
        <span class="text-ink font-medium truncate max-w-xs sm:max-w-md"><?= htmlspecialchars($book['title']) ?></span>
    </nav>

    <?php if ($cartError): ?>
        <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
            <i class="fa-solid fa-circle-exclamation text-rose-600"></i>
            <span><?= htmlspecialchars($cartError) ?></span>
        </div>
    <?php endif; ?>

    <!-- Khung thông tin chi tiết chính -->
    <div class="bg-white border border-sand rounded-2xl p-5 sm:p-8 shadow-sm">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10">

            <!-- Cột trái: Ảnh bìa -->
            <div class="lg:col-span-4 space-y-5">
                <div class="book-stage relative rounded-xl border border-sand/80 p-8 sm:p-10 flex items-center justify-center">
                    <div class="book-cover-frame w-[72%] max-w-[230px] bg-stone-200">
                        <img src="<?= htmlspecialchars($book['image_url']) ?>"
                             alt="<?= htmlspecialchars($book['title']) ?>"
                             class="w-full h-full object-cover">
                    </div>
                    <?php if ($discountPercent > 0): ?>
                        <span class="absolute top-3.5 left-3.5 bg-terracotta text-white text-xs font-bold px-2.5 py-1 rounded-md shadow-sm">
                            Giảm <?= $discountPercent ?>%
                        </span>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Cột phải: Thông tin bán hàng, đặt mua & thông số -->
            <div class="lg:col-span-8 space-y-6">
                <!-- Tiêu đề & tác giả -->
                <div class="space-y-2.5">
                    <a href="category.php?slug=<?= urlencode($book['category_slug']) ?>"
                       class="inline-block text-[11px] font-semibold uppercase tracking-wider px-2.5 py-1 rounded bg-forest-soft text-forest hover:bg-forest hover:text-white transition">
                        <?= htmlspecialchars($book['category_name']) ?>
                    </a>

                    <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink leading-snug">
                        <?= htmlspecialchars($book['title']) ?>
                    </h1>

                    <div class="flex flex-wrap items-center gap-x-5 gap-y-1.5 text-xs text-stone-600 pt-1">
                        <div>Tác giả: <strong class="text-ink"><?= htmlspecialchars($book['author']) ?></strong></div>
                        <div>NXB: <strong class="text-ink"><?= htmlspecialchars($book['publisher']) ?></strong></div>
                        <div>Năm XB: <strong class="text-ink"><?= (int)$book['publish_year'] ?></strong></div>
                        <div>Hình thức: <strong class="text-ink"><?= htmlspecialchars($book['cover_type'] ?: 'Bìa mềm') ?></strong></div>
                        <div>Đã bán: <strong class="text-forest"><?= number_format((int)$book['sold_count']) ?></strong></div>
                    </div>
                </div>

                <!-- Khung giá bán -->
                <div class="bg-paper border border-sand rounded-xl p-5 flex flex-wrap items-center justify-between gap-4">
                    <div class="flex flex-wrap items-baseline gap-3">
                        <span class="text-3xl font-bold text-terracotta">
                            <?= formatVND($book['discount_price']) ?>
                        </span>
                        <?php if ($savings > 0): ?>
                            <span class="text-base text-stone-400 line-through">
                                <?= formatVND($book['price']) ?>
                            </span>
                            <span class="text-xs font-semibold bg-terracotta-soft text-terracotta px-2.5 py-1 rounded-md">
                                Tiết kiệm <?= formatVND($savings) ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <!-- Tình trạng tồn kho -->
                    <div class="text-xs font-semibold">
                        <?php if ($isOutOfStock): ?>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-rose-50 text-rose-700 border border-rose-200">
                                <span class="w-2 h-2 rounded-full bg-rose-500"></span> Tạm hết hàng
                            </span>
                        <?php elseif ($stock <= 10): ?>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-amber-50 text-amber-800 border border-amber-200">
                                <span class="w-2 h-2 rounded-full bg-amber-500"></span> Chỉ còn <?= $stock ?> cuốn
                            </span>
                        <?php else: ?>
                            <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-forest-soft text-forest border border-[#C6DDD0]">
                                <span class="w-2 h-2 rounded-full bg-forest"></span> Còn hàng (<?= $stock ?> cuốn)
                            </span>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Form chọn số lượng & đặt mua -->
                <form method="POST" class="space-y-4">
                    <?= csrfField() ?>

                    <div class="flex flex-wrap items-center gap-4">
                        <label for="qtyInput" class="text-xs font-semibold text-stone-700">Số lượng:</label>
                        <div class="inline-flex items-center border border-[#D4CBB9] rounded-lg bg-white overflow-hidden">
                            <button type="button" <?= $isOutOfStock ? 'disabled' : '' ?>
                                    onclick="adjustDetailQty(-1)"
                                    class="w-9 h-9 text-stone-600 hover:bg-linen font-bold disabled:opacity-40 transition">−</button>
                            <input id="qtyInput" type="number" name="quantity"
                                   value="<?= $isOutOfStock ? 0 : 1 ?>"
                                   min="<?= $isOutOfStock ? 0 : 1 ?>"
                                   max="<?= $stock ?>"
                                   <?= $isOutOfStock ? 'disabled' : '' ?>
                                   class="w-14 h-9 text-center text-sm font-semibold text-ink border-x border-sand focus:outline-none">
                            <button type="button" <?= $isOutOfStock ? 'disabled' : '' ?>
                                    onclick="adjustDetailQty(1)"
                                    class="w-9 h-9 text-stone-600 hover:bg-linen font-bold disabled:opacity-40 transition">+</button>
                        </div>
                        <span class="text-xs text-stone-500">
                            <?= $isOutOfStock ? 'Sản phẩm tạm hết trong kho' : "Tối đa {$stock} sản phẩm" ?>
                        </span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                        <button type="submit" name="action" value="add" <?= $isOutOfStock ? 'disabled' : '' ?>
                                class="py-3 px-5 rounded-xl border-2 border-forest text-forest hover:bg-forest-soft font-semibold text-sm inline-flex items-center justify-center gap-2 transition disabled:opacity-40 disabled:cursor-not-allowed">
                            <i class="fa-solid fa-bag-shopping"></i>
                            <span>Thêm vào giỏ hàng</span>
                        </button>
                        <button type="submit" name="action" value="buy_now" <?= $isOutOfStock ? 'disabled' : '' ?>
                                class="py-3 px-5 rounded-xl bg-terracotta hover:bg-terracotta-hover text-white font-semibold text-sm inline-flex items-center justify-center gap-2 transition shadow-sm disabled:opacity-40 disabled:cursor-not-allowed">
                            <i class="fa-solid fa-bolt"></i>
                            <span>Mua ngay · Thanh toán QR</span>
                        </button>
                    </div>
                </form>

                <!-- Cam kết nhỏ -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5 pt-2 border-t border-sand text-xs text-stone-600">
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-circle-check text-forest"></i>
                        <span>Bản in chính hãng NXB</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-rotate-left text-forest"></i>
                        <span>Đổi trả miễn phí 7 ngày</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <i class="fa-solid fa-shield-halved text-forest"></i>
                        <span>Kiểm hàng trước khi nhận</span>
                    </div>
                </div>

                <!-- Giới thiệu & Tóm tắt -->
                <div class="space-y-2.5 pt-3 border-t border-sand">
                    <h2 class="font-serif-editorial text-lg font-bold text-ink">Giới thiệu tác phẩm</h2>
                    <div class="text-sm text-stone-700 leading-7 bg-paper border border-sand/80 rounded-xl p-5">
                        <?= nl2br(htmlspecialchars($book['description'] ?: 'Đang cập nhật mô tả cho ấn bản này.')) ?>
                    </div>
                </div>

                <!-- Bảng thông số xuất bản -->
                <div class="space-y-2.5 pt-2">
                    <h2 class="font-serif-editorial text-lg font-bold text-ink">Thông tin chi tiết</h2>
                    <div class="border border-sand rounded-xl overflow-hidden text-xs">
                        <?php
                        $specs = [
                            ['Mã ISBN / SKU', $book['isbn'], true],
                            ['Tác giả / Thương hiệu', $book['author'], false],
                            ['Dịch giả / Phiên bản', $book['translator'] ?: 'Bản gốc chính hãng', false],
                            ['Nhà xuất bản / Hãng', $book['publisher'], false],
                            ['Năm xuất bản', (int)$book['publish_year'], false],
                            ['Hình thức', $book['cover_type'] ?: 'Bìa mềm', false],
                            ['Số trang / Quy cách', (int)$book['page_count'] . ' trang', false],
                            ['Kích thước', $book['dimensions'] ?: '14.5 x 20.5 cm', false],
                            ['Trọng lượng', (int)$book['weight'] . ' gram', false],
                        ];
                        foreach ($specs as $i => $sp):
                        ?>
                            <div class="grid grid-cols-12 px-4 py-2.5 <?= $i % 2 === 0 ? 'bg-paper' : 'bg-white' ?> <?= $i > 0 ? 'border-t border-sand/70' : '' ?>">
                                <span class="col-span-5 sm:col-span-4 text-stone-500"><?= $sp[0] ?></span>
                                <span class="col-span-7 sm:col-span-8 text-ink font-medium <?= $sp[2] ? 'font-mono-code' : '' ?>">
                                    <?= htmlspecialchars((string)$sp[1]) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Sản phẩm cùng danh mục -->
    <?php if (!empty($relatedBooks)): ?>
    <section class="space-y-5">
        <div class="flex items-end justify-between gap-4 pb-3 border-b border-sand">
            <div>
                <h2 class="font-serif-editorial text-xl sm:text-2xl font-bold text-ink flex items-center gap-2">
                    <i class="fa-solid fa-book-open text-forest text-lg"></i>
                    <span>Sách cùng chuyên mục</span>
                </h2>
            </div>
            <a href="category.php?slug=<?= urlencode($book['category_slug']) ?>" class="text-xs font-semibold text-forest hover:underline">
                Xem tất cả <i class="fa-solid fa-chevron-right text-[10px] ml-1"></i>
            </a>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 sm:gap-5">
            <?php foreach ($relatedBooks as $b): ?>
                <?php include __DIR__ . '/components/book_card.php'; ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>
</main>

<script>
    const maxBookStock = <?= (int)$stock ?>;
    function adjustDetailQty(delta) {
        const input = document.getElementById('qtyInput');
        if (!input || input.disabled) return;
        let val = parseInt(input.value || '1', 10) + delta;
        if (val < 1) val = 1;
        if (val > maxBookStock) val = maxBookStock;
        input.value = val;
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
