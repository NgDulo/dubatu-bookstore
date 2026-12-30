<?php
// =============================================================================
// File: category.php
// Vai trò: Danh mục 2 cấp, tìm kiếm 4 cột (tên/tác giả/ISBN/NXB), lọc giá/bìa,
//          sắp xếp 5 tiêu chí (whitelist chống SQLi cho ORDER BY) & phân trang.
// Ánh xạ báo cáo: FR-01, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';

$slug        = trim($_GET['slug'] ?? '');
$search      = trim($_GET['q'] ?? '');
$priceFilter = $_GET['price'] ?? 'all';
$coverFilter = trim($_GET['cover'] ?? 'all');
$sort        = $_GET['sort'] ?? 'bestseller';
$page        = max(1, intval($_GET['page'] ?? 1));
$perPage     = 16;
$offset      = ($page - 1) * $perPage;

$allowedPrice = ['all', 'under100', '100to200', 'above200'];
if (!in_array($priceFilter, $allowedPrice, true)) $priceFilter = 'all';

$allowedSort = [
    'bestseller' => 'b.sold_count DESC, b.book_id DESC',
    'newest'     => 'b.publish_year DESC, b.book_id DESC',
    'price_asc'  => 'b.discount_price ASC, b.book_id DESC',
    'price_desc' => 'b.discount_price DESC, b.book_id DESC',
    'discount'   => '((b.price - b.discount_price) / NULLIF(b.price, 0)) DESC, b.sold_count DESC',
];
if (!array_key_exists($sort, $allowedSort)) $sort = 'bestseller';
$orderBy = $allowedSort[$sort];

// Tìm thông tin danh mục đang chọn
$activeCategory = null;
if ($slug !== '') {
    $catStmt = $conn->prepare("SELECT * FROM categories WHERE slug = ? LIMIT 1");
    $catStmt->execute([$slug]);
    $activeCategory = $catStmt->fetch();
}

$where  = " WHERE 1=1";
$params = [];

if ($slug !== '') {
    $where .= " AND (c.slug = ? OR c.parent_id IN (SELECT category_id FROM categories WHERE slug = ?))";
    $params[] = $slug;
    $params[] = $slug;
}
if ($search !== '') {
    $where .= " AND (b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ? OR b.publisher LIKE ?)";
    $like = "%{$search}%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($priceFilter === 'under100') {
    $where .= " AND b.discount_price < 100000";
} elseif ($priceFilter === '100to200') {
    $where .= " AND b.discount_price BETWEEN 100000 AND 200000";
} elseif ($priceFilter === 'above200') {
    $where .= " AND b.discount_price > 200000";
}
if ($coverFilter !== 'all' && $coverFilter !== '') {
    $where .= " AND b.cover_type = ?";
    $params[] = $coverFilter;
}

$countStmt = $conn->prepare("SELECT COUNT(*) FROM books b JOIN categories c ON b.category_id = c.category_id" . $where);
$countStmt->execute($params);
$totalItems = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalItems / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$sql  = "SELECT b.*, c.name AS category_name FROM books b JOIN categories c ON b.category_id = c.category_id"
      . $where . " ORDER BY {$orderBy} LIMIT {$perPage} OFFSET {$offset}";
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$books = $stmt->fetchAll();

// Danh sách các loại hình thức bìa hiện có trong DB
$coverTypes = $conn->query("SELECT DISTINCT cover_type FROM books WHERE cover_type IS NOT NULL AND cover_type != '' ORDER BY cover_type ASC")->fetchAll(PDO::FETCH_COLUMN);

function buildCatUrl(array $overrides = []) {
    $base = [
        'slug'  => $_GET['slug'] ?? '',
        'q'     => $_GET['q'] ?? '',
        'price' => $_GET['price'] ?? 'all',
        'cover' => $_GET['cover'] ?? 'all',
        'sort'  => $_GET['sort'] ?? 'bestseller',
        'page'  => 1,
    ];
    $merged = array_merge($base, $overrides);
    $clean = [];
    foreach ($merged as $k => $v) {
        if ($v === '' || ($k === 'price' && $v === 'all') || ($k === 'cover' && $v === 'all') || ($k === 'sort' && $v === 'bestseller') || ($k === 'page' && (int)$v <= 1)) {
            continue;
        }
        $clean[$k] = $v;
    }
    return 'category.php' . (!empty($clean) ? ('?' . http_build_query($clean)) : '');
}

$pageTitle = $activeCategory
    ? $activeCategory['name']
    : ($search !== '' ? 'Tìm kiếm: ' . $search : 'Tất cả sách');

require_once __DIR__ . '/header.php';
?>

<main class="max-w-7xl mx-auto px-4 py-7 space-y-6 w-full">

    <!-- Breadcrumb & Tiêu đề mục -->
    <div class="space-y-2">
        <nav class="text-xs text-stone-500 flex items-center gap-2 flex-wrap">
            <a href="index.php" class="hover:text-forest transition">Trang chủ</a>
            <i class="fa-solid fa-chevron-right text-[9px] text-stone-400"></i>
            <?php if ($activeCategory): ?>
                <a href="category.php" class="hover:text-forest transition">Tủ sách</a>
                <i class="fa-solid fa-chevron-right text-[9px] text-stone-400"></i>
                <span class="text-ink font-medium"><?= htmlspecialchars($activeCategory['name']) ?></span>
            <?php else: ?>
                <span class="text-ink font-medium"><?= $search !== '' ? 'Kết quả tìm kiếm' : 'Tất cả sản phẩm' ?></span>
            <?php endif; ?>
        </nav>

        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-2">
            <div>
                <h1 class="font-serif-editorial text-2xl sm:text-3xl font-bold text-ink">
                    <?php if ($activeCategory): ?>
                        <?= htmlspecialchars($activeCategory['name']) ?>
                    <?php elseif ($search !== ''): ?>
                        Kết quả cho “<?= htmlspecialchars($search) ?>”
                    <?php else: ?>
                        Toàn bộ tủ sách DUBATU
                    <?php endif; ?>
                </h1>
                <p class="text-xs text-stone-500 mt-1">
                    Hiển thị <strong class="text-ink"><?= count($books) ?></strong> trong tổng số <strong class="text-ink"><?= number_format($totalItems) ?></strong> sản phẩm phù hợp
                </p>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">

        <!-- Cột trái: Bộ lọc giữ nguyên các tham số đang chọn -->
        <aside class="lg:col-span-3 bg-white border border-sand rounded-2xl p-5 space-y-6">
            <!-- Bộ lọc danh mục -->
            <div>
                <h2 class="font-serif-editorial font-bold text-ink text-sm pb-2.5 border-b border-sand flex items-center justify-between">
                    <span>Danh mục tủ sách</span>
                    <?php if ($slug !== ''): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['slug' => ''])) ?>" class="font-sans text-[11px] font-medium text-terracotta hover:underline">Bỏ lọc</a>
                    <?php endif; ?>
                </h2>

                <ul class="space-y-1 mt-3 text-xs">
                    <li>
                        <a href="<?= htmlspecialchars(buildCatUrl(['slug' => ''])) ?>"
                           class="flex items-center justify-between py-1.5 px-2.5 rounded-lg transition <?= $slug === '' ? 'bg-forest text-white font-semibold' : 'text-stone-700 hover:bg-linen hover:text-forest' ?>">
                            <span>Tất cả sản phẩm</span>
                            <span class="<?= $slug === '' ? 'text-white/80' : 'text-stone-400' ?>"><?= $totalCatalogBooks ?></span>
                        </a>
                    </li>
                    <?php foreach ($navTree as $parent): ?>
                        <li class="pt-1.5">
                            <a href="<?= htmlspecialchars(buildCatUrl(['slug' => $parent['slug']])) ?>"
                               class="flex items-center justify-between py-1.5 px-2.5 rounded-lg font-semibold transition <?= $slug === $parent['slug'] ? 'bg-forest-soft text-forest' : 'text-ink hover:bg-linen hover:text-forest' ?>">
                                <span><?= htmlspecialchars($parent['name']) ?></span>
                                <span class="text-[11px] font-normal text-stone-400"><?= $parent['total_count'] ?></span>
                            </a>
                            <?php if (!empty($parent['children'])): ?>
                                <ul class="pl-3 mt-1 space-y-0.5 border-l border-sand ml-2.5">
                                    <?php foreach ($parent['children'] as $child): ?>
                                        <li>
                                            <a href="<?= htmlspecialchars(buildCatUrl(['slug' => $child['slug']])) ?>"
                                               class="flex items-center justify-between py-1 px-2.5 rounded-md transition <?= $slug === $child['slug'] ? 'bg-forest-soft text-forest font-semibold' : 'text-stone-600 hover:text-forest hover:bg-linen/70' ?>">
                                                <span><?= htmlspecialchars($child['name']) ?></span>
                                                <span class="text-[11px] text-stone-400"><?= $child['direct_count'] ?></span>
                                            </a>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <!-- Khoảng giá -->
            <div class="pt-4 border-t border-sand">
                <h3 class="font-serif-editorial font-bold text-ink text-sm mb-2.5">Khoảng giá</h3>
                <?php
                $priceOptions = [
                    'all'      => 'Tất cả mức giá',
                    'under100' => 'Dưới 100.000đ',
                    '100to200' => '100.000đ – 200.000đ',
                    'above200' => 'Trên 200.000đ',
                ];
                ?>
                <div class="space-y-1 text-xs">
                    <?php foreach ($priceOptions as $pk => $pLabel): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['price' => $pk])) ?>"
                           class="flex items-center gap-2 py-1.5 px-2.5 rounded-lg transition <?= $priceFilter === $pk ? 'bg-forest-soft text-forest font-semibold' : 'text-stone-600 hover:bg-linen hover:text-ink' ?>">
                            <span class="w-3.5 h-3.5 rounded-full border flex items-center justify-center <?= $priceFilter === $pk ? 'border-forest bg-forest' : 'border-stone-300' ?>">
                                <?php if ($priceFilter === $pk): ?>
                                    <span class="w-1.5 h-1.5 rounded-full bg-white"></span>
                                <?php endif; ?>
                            </span>
                            <span><?= $pLabel ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Hình thức bìa -->
            <?php if (!empty($coverTypes)): ?>
            <div class="pt-4 border-t border-sand">
                <h3 class="font-serif-editorial font-bold text-ink text-sm mb-2.5">Hình thức</h3>
                <div class="flex flex-wrap gap-1.5 text-xs">
                    <a href="<?= htmlspecialchars(buildCatUrl(['cover' => 'all'])) ?>"
                       class="px-3 py-1.5 rounded-lg border transition <?= $coverFilter === 'all' ? 'bg-forest text-white border-forest font-semibold' : 'bg-paper text-stone-600 border-sand hover:border-forest/40' ?>">
                        Tất cả
                    </a>
                    <?php foreach ($coverTypes as $ct): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['cover' => $ct])) ?>"
                           class="px-3 py-1.5 rounded-lg border transition <?= $coverFilter === $ct ? 'bg-forest text-white border-forest font-semibold' : 'bg-paper text-stone-600 border-sand hover:border-forest/40' ?>">
                            <?= htmlspecialchars($ct) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </aside>

        <!-- Cột phải: Thanh sắp xếp, thẻ bộ lọc & lưới sản phẩm -->
        <section class="lg:col-span-9 space-y-5">

            <!-- Thanh công cụ sắp xếp & trạng thái lọc -->
            <div class="bg-white border border-sand rounded-xl px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-stone-500">Trang <strong class="text-ink"><?= $page ?></strong> / <?= $totalPages ?></span>

                    <?php if ($activeCategory): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['slug' => ''])) ?>"
                           class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-forest-soft border border-[#C6DDD0] text-forest hover:border-terracotta hover:text-terracotta transition">
                            <span>Danh mục: <?= htmlspecialchars($activeCategory['name']) ?></span>
                            <i class="fa-solid fa-xmark text-[10px]"></i>
                        </a>
                    <?php endif; ?>

                    <?php if ($search !== ''): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['q' => ''])) ?>"
                           class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-linen border border-sand text-ink hover:border-terracotta hover:text-terracotta transition">
                            <span>Từ khóa: “<?= htmlspecialchars($search) ?>”</span>
                            <i class="fa-solid fa-xmark text-[10px]"></i>
                        </a>
                    <?php endif; ?>

                    <?php if ($priceFilter !== 'all'): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['price' => 'all'])) ?>"
                           class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-linen border border-sand text-ink hover:border-terracotta hover:text-terracotta transition">
                            <span><?= $priceOptions[$priceFilter] ?></span>
                            <i class="fa-solid fa-xmark text-[10px]"></i>
                        </a>
                    <?php endif; ?>

                    <?php if ($coverFilter !== 'all'): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['cover' => 'all'])) ?>"
                           class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-linen border border-sand text-ink hover:border-terracotta hover:text-terracotta transition">
                            <span><?= htmlspecialchars($coverFilter) ?></span>
                            <i class="fa-solid fa-xmark text-[10px]"></i>
                        </a>
                    <?php endif; ?>

                    <?php if ($slug !== '' || $search !== '' || $priceFilter !== 'all' || $coverFilter !== 'all'): ?>
                        <a href="category.php" class="text-terracotta hover:underline font-medium ml-1">Xóa tất cả lọc</a>
                    <?php endif; ?>
                </div>

                <!-- Chọn kiểu sắp xếp -->
                <div class="flex items-center gap-2 ml-auto">
                    <label for="sortSelect" class="text-stone-500 shrink-0">Sắp xếp:</label>
                    <select id="sortSelect"
                            onchange="window.location.href = this.value"
                            class="bg-paper border border-sand rounded-lg px-3 py-1.5 text-xs font-medium text-ink focus:outline-none focus:border-forest">
                        <option value="<?= htmlspecialchars(buildCatUrl(['sort' => 'bestseller'])) ?>" <?= $sort === 'bestseller' ? 'selected' : '' ?>>Bán chạy nhất</option>
                        <option value="<?= htmlspecialchars(buildCatUrl(['sort' => 'newest'])) ?>" <?= $sort === 'newest' ? 'selected' : '' ?>>Mới xuất bản</option>
                        <option value="<?= htmlspecialchars(buildCatUrl(['sort' => 'price_asc'])) ?>" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Giá thấp đến cao</option>
                        <option value="<?= htmlspecialchars(buildCatUrl(['sort' => 'price_desc'])) ?>" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Giá cao đến thấp</option>
                        <option value="<?= htmlspecialchars(buildCatUrl(['sort' => 'discount'])) ?>" <?= $sort === 'discount' ? 'selected' : '' ?>>Giảm giá nhiều nhất</option>
                    </select>
                </div>
            </div>

            <!-- Lưới sản phẩm -->
            <?php if (empty($books)): ?>
                <div class="bg-white border border-sand rounded-2xl p-12 text-center space-y-3">
                    <div class="w-14 h-14 mx-auto rounded-full bg-linen text-stone-400 flex items-center justify-center text-xl">
                        <i class="fa-solid fa-book-open"></i>
                    </div>
                    <h3 class="font-serif-editorial text-lg font-bold text-ink">Không tìm thấy cuốn sách phù hợp</h3>
                    <p class="text-xs text-stone-500 max-w-md mx-auto">Thử đổi từ khóa tìm kiếm, nới rộng khoảng giá hoặc xem lại toàn bộ danh mục tủ sách.</p>
                    <a href="category.php" class="inline-block mt-2 bg-forest hover:bg-forest-hover text-white text-xs font-semibold px-5 py-2.5 rounded-lg transition">
                        Xem toàn bộ tủ sách
                    </a>
                </div>
            <?php else: ?>
                <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-4 sm:gap-5">
                    <?php foreach ($books as $b): ?>
                        <?php include __DIR__ . '/components/book_card.php'; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Phân trang -->
            <?php if ($totalPages > 1): ?>
                <nav aria-label="Phân trang" class="flex items-center justify-center gap-1.5 pt-4 flex-wrap">
                    <?php if ($page > 1): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['page' => $page - 1])) ?>"
                           class="px-3 py-2 rounded-lg border border-sand bg-white hover:border-forest text-stone-600 hover:text-forest text-xs font-medium transition">
                            <i class="fa-solid fa-chevron-left text-[10px]"></i> Trước
                        </a>
                    <?php endif; ?>

                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['page' => $i])) ?>"
                           class="min-w-[36px] text-center px-3 py-2 rounded-lg border text-xs font-semibold transition <?= $i === $page ? 'bg-forest text-white border-forest' : 'bg-white text-stone-700 border-sand hover:border-forest hover:text-forest' ?>">
                            <?= $i ?>
                        </a>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="<?= htmlspecialchars(buildCatUrl(['page' => $page + 1])) ?>"
                           class="px-3 py-2 rounded-lg border border-sand bg-white hover:border-forest text-stone-600 hover:text-forest text-xs font-medium transition">
                            Sau <i class="fa-solid fa-chevron-right text-[10px]"></i>
                        </a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/footer.php'; ?>
