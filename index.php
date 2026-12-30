<?php
// =============================================================================
// File: index.php
// Vai trò: Trang chủ cửa hàng DUBATU (Hero Top 3 bán chạy, Danh mục động,
//          Top 10 bán chạy, Kho mã giảm giá, Tab tủ sách, Ấn bản mới).
// Ánh xạ báo cáo: FR-01.
// =============================================================================
$pageTitle = 'Trang chủ';
require_once __DIR__ . '/header.php';

// 1. Sách nổi bật & bán chạy
$bestsellers = $conn->query("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    ORDER BY b.sold_count DESC
    LIMIT 10
")->fetchAll();

// Chọn 3 đầu sách tiêu biểu cho khung Hero (ưu tiên sách, loại trừ văn phòng phẩm)
$heroBooks = $conn->query("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    WHERE c.slug NOT IN ('van-phong-pham', 'so-tay-but-ky')
    ORDER BY b.sold_count DESC
    LIMIT 3
")->fetchAll();
if (empty($heroBooks)) {
    $heroBooks = array_slice($bestsellers, 0, 3);
}
$featuredHero = $heroBooks[0] ?? null;

// 2. Danh mục hiển thị nhanh (lấy động các danh mục có sách)
$featuredCategories = $conn->query("
    SELECT c.category_id, c.name, c.slug, c.icon, COUNT(b.book_id) AS book_count
    FROM categories c
    JOIN books b ON b.category_id = c.category_id
    GROUP BY c.category_id
    ORDER BY c.category_id ASC
")->fetchAll();

// 3. Dữ liệu theo từng tủ sách cho khu vực Tab khám phá
$shelfBooksByCat = [];
$shelfStmt = $conn->prepare("
    SELECT b.*, c.name AS category_name
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    WHERE b.category_id = ?
    ORDER BY b.sold_count DESC
    LIMIT 5
");
foreach ($featuredCategories as $fc) {
    $shelfStmt->execute([(int)$fc['category_id']]);
    $shelfBooksByCat[(int)$fc['category_id']] = $shelfStmt->fetchAll();
}

// 4. Sách mới xuất bản / giảm giá sâu
$newArrivals = $conn->query("
    SELECT b.*, c.name AS category_name
    FROM books b
    JOIN categories c ON b.category_id = c.category_id
    ORDER BY b.publish_year DESC, b.book_id DESC
    LIMIT 5
")->fetchAll();

// 5. Mã khuyến mãi đang hoạt động
$promos = $conn->query("
    SELECT * FROM promotions
    WHERE is_active = 1 AND end_date >= CURDATE()
    ORDER BY first_order_only DESC, min_order_value ASC
")->fetchAll();
?>

<!-- 1. HERO EDITORIAL BANNER -->
<section class="bg-linen/75 border-b border-sand">
    <div class="max-w-7xl mx-auto px-4 py-10 lg:py-14">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10 items-center">

            <!-- Cột trái: Thông điệp & Điều hướng chính -->
            <div class="lg:col-span-7 space-y-6">
                <div class="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.14em] text-forest">
                    <span class="w-6 h-[2px] bg-forest inline-block"></span>
                    <span>Nhà sách trực tuyến DUBATU</span>
                </div>

                <h1 class="font-serif-editorial text-3xl sm:text-4xl lg:text-[46px] font-bold text-ink leading-[1.18] tracking-tight">
                    Không gian sách chọn lọc cho những giờ đọc trọn vẹn.
                </h1>

                <p class="text-sm sm:text-base text-stone-600 leading-relaxed max-w-xl">
                    Khám phá hơn <strong class="text-ink"><?= number_format($totalCatalogBooks) ?> đầu sách &amp; văn phòng phẩm</strong> từ các nhà xuất bản uy tín. Đặt mua tiện lợi với giỏ hàng chọn lọc, ưu đãi thành viên và thanh toán QR nhanh gọn, minh bạch.
                </p>

                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <a href="category.php"
                       class="inline-flex items-center gap-2 bg-forest hover:bg-forest-hover text-white font-semibold px-6 py-3 rounded-lg text-sm transition shadow-sm">
                        <span>Khám phá tủ sách</span>
                        <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                    <a href="#voucherSection"
                       class="inline-flex items-center gap-2 bg-white hover:bg-paper border border-[#D4CBB9] text-ink font-semibold px-5 py-3 rounded-lg text-sm transition">
                        <i class="fa-solid fa-ticket text-terracotta text-xs"></i>
                        <span>Xem mã giảm giá</span>
                    </a>
                </div>

                <!-- 3 chỉ số ngắn gọn, trung thực -->
                <div class="grid grid-cols-3 gap-4 pt-5 border-t border-sand max-w-lg">
                    <div>
                        <div class="font-serif-editorial text-xl sm:text-2xl font-bold text-ink"><?= number_format($totalCatalogBooks) ?>+</div>
                        <div class="text-[11px] sm:text-xs text-stone-500 mt-0.5">Đầu sách &amp; VPP</div>
                    </div>
                    <div>
                        <div class="font-serif-editorial text-xl sm:text-2xl font-bold text-ink"><?= count($featuredCategories) ?></div>
                        <div class="text-[11px] sm:text-xs text-stone-500 mt-0.5">Chủ đề tuyển chọn</div>
                    </div>
                    <div>
                        <div class="font-serif-editorial text-xl sm:text-2xl font-bold text-terracotta">QR</div>
                        <div class="text-[11px] sm:text-xs text-stone-500 mt-0.5">Thanh toán tức thì</div>
                    </div>
                </div>
            </div>

            <!-- Cột phải: Tủ sách nổi bật tuần này (dữ liệu thật từ CSDL) -->
            <?php if ($featuredHero): ?>
            <div class="lg:col-span-5">
                <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 shadow-[0_12px_32px_-20px_rgba(31,29,26,0.2)] space-y-5">
                    <div class="flex items-center justify-between text-xs pb-3 border-b border-sand/80">
                        <span class="font-serif-editorial font-semibold text-ink text-sm">Độc giả tìm đọc nhiều nhất</span>
                        <a href="category.php?sort=bestseller" class="text-forest hover:underline font-medium">Xem bảng xếp hạng</a>
                    </div>

                    <!-- Sách tiêu điểm #1 -->
                    <div class="flex gap-4 sm:gap-5 items-start">
                        <a href="book-detail.php?id=<?= (int)$featuredHero['book_id'] ?>" class="shrink-0 w-24 sm:w-28">
                            <div class="book-cover-frame w-full bg-stone-200">
                                <img src="<?= htmlspecialchars($featuredHero['image_url']) ?>"
                                     alt="<?= htmlspecialchars($featuredHero['title']) ?>"
                                     class="w-full h-full object-cover">
                            </div>
                        </a>
                        <div class="min-w-0 flex-1 space-y-1.5">
                            <span class="inline-block text-[10px] font-semibold uppercase tracking-wider px-2 py-0.5 rounded bg-forest-soft text-forest">
                                #1 Bán chạy · <?= htmlspecialchars($featuredHero['category_name']) ?>
                            </span>
                            <h2 class="font-serif-editorial font-bold text-base sm:text-lg text-ink leading-snug line-clamp-2">
                                <a href="book-detail.php?id=<?= (int)$featuredHero['book_id'] ?>" class="hover:text-forest transition">
                                    <?= htmlspecialchars($featuredHero['title']) ?>
                                </a>
                            </h2>
                            <div class="text-xs text-stone-500"><?= htmlspecialchars($featuredHero['author']) ?> · <?= htmlspecialchars($featuredHero['publisher']) ?></div>
                            <div class="flex items-baseline gap-2 pt-1">
                                <span class="text-lg font-bold text-terracotta"><?= formatVND($featuredHero['discount_price']) ?></span>
                                <?php if ((float)$featuredHero['price'] > (float)$featuredHero['discount_price']): ?>
                                    <span class="text-xs text-stone-400 line-through"><?= formatVND($featuredHero['price']) ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="pt-1 flex items-center gap-2">
                                <a href="book-detail.php?id=<?= (int)$featuredHero['book_id'] ?>"
                                   class="text-xs font-semibold text-forest hover:underline inline-flex items-center gap-1">
                                    Xem chi tiết sách <i class="fa-solid fa-angle-right text-[10px]"></i>
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- 2 cuốn nổi bật tiếp theo -->
                    <?php if (count($heroBooks) > 1): ?>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-4 border-t border-sand/80">
                        <?php foreach (array_slice($heroBooks, 1, 2) as $idx => $hb): ?>
                            <a href="book-detail.php?id=<?= (int)$hb['book_id'] ?>"
                               class="flex items-center gap-3 p-2.5 rounded-xl bg-paper hover:bg-linen border border-sand/80 transition group">
                                <div class="w-11 shrink-0 book-cover-frame bg-stone-200">
                                    <img src="<?= htmlspecialchars($hb['image_url']) ?>" alt="" class="w-full h-full object-cover">
                                </div>
                                <div class="min-w-0">
                                    <div class="text-[10px] font-semibold text-stone-400">#<?= $idx + 2 ?> Bán chạy</div>
                                    <div class="text-xs font-semibold text-ink line-clamp-1 group-hover:text-forest"><?= htmlspecialchars($hb['title']) ?></div>
                                    <div class="text-xs font-bold text-terracotta mt-0.5"><?= formatVND($hb['discount_price']) ?></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</section>

<main class="max-w-7xl mx-auto px-4 py-10 space-y-14 w-full">

    <!-- 2. DANH MỤC TỦ SÁCH (SỐ LƯỢNG ĐỘNG TỪ CSDL) -->
    <section class="space-y-4">
        <div class="flex items-end justify-between gap-4">
            <div>
                <h2 class="font-serif-editorial text-xl sm:text-2xl font-bold text-ink">Danh mục tủ sách</h2>
                <p class="text-xs sm:text-sm text-stone-500 mt-0.5">Chọn nhanh theo thể loại bạn quan tâm</p>
            </div>
            <a href="category.php" class="text-xs sm:text-sm font-semibold text-forest hover:underline shrink-0">
                Xem tất cả <i class="fa-solid fa-arrow-right text-[11px] ml-1"></i>
            </a>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-7 gap-3">
            <?php foreach ($featuredCategories as $fc): ?>
                <a href="category.php?slug=<?= urlencode($fc['slug']) ?>"
                   class="bg-white hover:bg-forest-soft/50 border border-sand hover:border-forest/35 rounded-xl p-3.5 flex flex-col justify-between gap-3 transition group">
                    <div class="w-9 h-9 rounded-lg bg-linen group-hover:bg-forest text-forest group-hover:text-white flex items-center justify-center text-sm transition">
                        <i class="fa-solid <?= htmlspecialchars($fc['icon'] ?: 'fa-book') ?>"></i>
                    </div>
                    <div>
                        <div class="text-xs font-semibold text-ink group-hover:text-forest leading-snug line-clamp-2">
                            <?= htmlspecialchars($fc['name']) ?>
                        </div>
                        <div class="text-[11px] text-stone-400 mt-0.5"><?= (int)$fc['book_count'] ?> sản phẩm</div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 3. SÁCH BÁN CHẠY NHẤT -->
    <section class="space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 pb-3 border-b border-sand">
            <div>
                <span class="text-[11px] font-semibold uppercase tracking-[0.14em] text-terracotta">Được độc giả chọn nhiều</span>
                <h2 class="font-serif-editorial text-2xl sm:text-[26px] font-bold text-ink mt-0.5">Sách bán chạy tại DUBATU</h2>
            </div>
            <a href="category.php?sort=bestseller" class="text-xs sm:text-sm font-semibold text-forest hover:underline inline-flex items-center gap-1.5">
                <span>Xem toàn bộ <?= number_format($totalCatalogBooks) ?> sản phẩm</span>
                <i class="fa-solid fa-chevron-right text-[10px]"></i>
            </a>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 sm:gap-5">
            <?php foreach ($bestsellers as $b): ?>
                <?php include __DIR__ . '/components/book_card.php'; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- 4. GÓC ƯU ĐÃI & MÃ GIẢM GIÁ (DẠNG CUỐNG VÉ) -->
    <?php if (!empty($promos)): ?>
    <section id="voucherSection" class="bg-linen/80 border border-sand rounded-2xl p-6 sm:p-8 space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
            <div>
                <span class="text-[11px] font-semibold uppercase tracking-[0.14em] text-forest">Ưu đãi thanh toán</span>
                <h2 class="font-serif-editorial text-2xl font-bold text-ink mt-0.5">Kho mã giảm giá DUBATU</h2>
                <p class="text-xs sm:text-sm text-stone-600 mt-1">Áp dụng trực tiếp tại giỏ hàng khi đặt mua sách bằng Chuyển khoản QR hoặc COD.</p>
            </div>
            <a href="cart.php" class="text-xs sm:text-sm font-semibold text-forest hover:underline shrink-0">
                Đi tới giỏ hàng <i class="fa-solid fa-arrow-right text-[11px] ml-1"></i>
            </a>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
            <?php foreach ($promos as $p):
                $isFirst = !empty($p['first_order_only']);
            ?>
                <div class="voucher-ticket rounded-xl p-4 flex flex-col justify-between gap-4 shadow-sm">
                    <div class="space-y-2">
                        <div class="flex items-center justify-between gap-2">
                            <span class="font-mono-code text-xs font-semibold px-2.5 py-1 rounded <?= $isFirst ? 'bg-terracotta text-white' : 'bg-forest text-white' ?>">
                                <?= htmlspecialchars($p['promo_code']) ?>
                            </span>
                            <?php if ($isFirst): ?>
                                <span class="text-[10px] font-semibold text-terracotta bg-terracotta-soft px-2 py-0.5 rounded-full">
                                    Đơn đầu tiên
                                </span>
                            <?php else: ?>
                                <span class="text-[11px] font-bold text-forest">
                                    -<?= (int)$p['discount_percent'] ?>%
                                </span>
                            <?php endif; ?>
                        </div>

                        <h3 class="font-semibold text-sm text-ink leading-snug pt-0.5">
                            <?= htmlspecialchars($p['title']) ?>
                        </h3>
                        <p class="text-xs text-stone-500 leading-relaxed line-clamp-2">
                            <?= htmlspecialchars($p['description']) ?>
                        </p>
                    </div>

                    <div class="pt-3 border-t border-dashed border-sand space-y-2.5">
                        <div class="flex items-center justify-between text-[11px] text-stone-500">
                            <span>Đơn từ <strong class="text-ink"><?= formatVND($p['min_order_value']) ?></strong></span>
                            <span>Tối đa <strong class="text-terracotta"><?= formatVND($p['max_discount']) ?></strong></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <a href="cart.php?apply=<?= urlencode($p['promo_code']) ?>"
                               class="flex-1 text-center py-2 rounded-lg text-xs font-semibold transition <?= $isFirst ? 'bg-terracotta hover:bg-terracotta-hover text-white' : 'bg-forest hover:bg-forest-hover text-white' ?>">
                                Áp dụng ngay
                            </a>
                            <button type="button"
                                    onclick="copyTextValue('<?= htmlspecialchars($p['promo_code'], ENT_QUOTES) ?>', 'mã <?= htmlspecialchars($p['promo_code'], ENT_QUOTES) ?>')"
                                    title="Sao chép mã"
                                    class="px-2.5 py-2 rounded-lg border border-sand hover:border-forest text-stone-600 hover:text-forest text-xs transition">
                                <i class="fa-regular fa-copy"></i>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- 5. KHÁM PHÁ THEO TỦ SÁCH (CHUYỂN TAB NGAY TẠI TRANG CHỦ) -->
    <?php if (!empty($featuredCategories)): ?>
    <section class="space-y-5">
        <div class="space-y-4 pb-3 border-b border-sand">
            <div>
                <span class="text-[11px] font-semibold uppercase tracking-[0.14em] text-forest">Tuyển chọn theo chuyên mục</span>
                <h2 class="font-serif-editorial text-2xl sm:text-[26px] font-bold text-ink mt-0.5">Khám phá từng tủ sách</h2>
            </div>

            <div class="flex items-center gap-2 flex-wrap" role="tablist">
                <?php foreach ($featuredCategories as $idx => $fc): ?>
                    <button type="button"
                            data-shelf-tab="<?= (int)$fc['category_id'] ?>"
                            onclick="switchShelfTab(<?= (int)$fc['category_id'] ?>)"
                            class="shelf-tab-btn shrink-0 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition <?= $idx === 0 ? 'bg-forest text-white border-forest' : 'bg-white text-stone-600 border-sand hover:border-forest/40 hover:text-forest' ?>">
                        <?= htmlspecialchars($fc['name']) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <?php foreach ($featuredCategories as $idx => $fc):
            $cid = (int)$fc['category_id'];
            $shelfItems = $shelfBooksByCat[$cid] ?? [];
        ?>
            <div data-shelf-panel="<?= $cid ?>" class="shelf-panel <?= $idx === 0 ? '' : 'hidden' ?> space-y-4">
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 sm:gap-5">
                    <?php foreach ($shelfItems as $b): ?>
                        <?php include __DIR__ . '/components/book_card.php'; ?>
                    <?php endforeach; ?>
                </div>
                <div class="text-center pt-2">
                    <a href="category.php?slug=<?= urlencode($fc['slug']) ?>"
                       class="inline-flex items-center gap-2 px-5 py-2.5 rounded-lg border border-sand bg-white hover:border-forest hover:text-forest text-xs font-semibold text-stone-700 transition">
                        <span>Xem thêm trong mục <?= htmlspecialchars($fc['name']) ?> (<?= (int)$fc['book_count'] ?>)</span>
                        <i class="fa-solid fa-arrow-right text-[10px]"></i>
                    </a>
                </div>
            </div>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>

    <!-- 6. ẤN BẢN MỚI PHÁT HÀNH -->
    <?php if (!empty($newArrivals)): ?>
    <section class="space-y-5">
        <div class="flex items-end justify-between gap-4 pb-3 border-b border-sand">
            <div>
                <span class="text-[11px] font-semibold uppercase tracking-[0.14em] text-stone-500">Cập nhật thường xuyên</span>
                <h2 class="font-serif-editorial text-2xl font-bold text-ink mt-0.5">Ấn bản mới lên kệ</h2>
            </div>
            <a href="category.php?sort=newest" class="text-xs sm:text-sm font-semibold text-forest hover:underline">
                Xem sách mới <i class="fa-solid fa-chevron-right text-[10px] ml-1"></i>
            </a>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 sm:gap-5">
            <?php foreach ($newArrivals as $b): ?>
                <?php include __DIR__ . '/components/book_card.php'; ?>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- 7. CAM KẾT DỊCH VỤ -->
    <section class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 pt-4">
        <div class="bg-white border border-sand rounded-xl p-5 flex items-start gap-3.5">
            <div class="w-10 h-10 rounded-lg bg-forest-soft text-forest flex items-center justify-center shrink-0">
                <i class="fa-solid fa-certificate"></i>
            </div>
            <div>
                <h4 class="font-semibold text-sm text-ink">100% Sách chính hãng</h4>
                <p class="text-xs text-stone-500 mt-1 leading-relaxed">Nhập trực tiếp từ NXB Trẻ, Nhã Nam, Hội Nhà Văn, Thế Giới...</p>
            </div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-5 flex items-start gap-3.5">
            <div class="w-10 h-10 rounded-lg bg-forest-soft text-forest flex items-center justify-center shrink-0">
                <i class="fa-solid fa-truck-fast"></i>
            </div>
            <div>
                <h4 class="font-semibold text-sm text-ink">Giao hàng toàn quốc</h4>
                <p class="text-xs text-stone-500 mt-1 leading-relaxed">Đóng gói chống sốc kỹ lưỡng, theo dõi đơn hàng trực tuyến dễ dàng.</p>
            </div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-5 flex items-start gap-3.5">
            <div class="w-10 h-10 rounded-lg bg-forest-soft text-forest flex items-center justify-center shrink-0">
                <i class="fa-solid fa-building-columns"></i>
            </div>
            <div>
                <h4 class="font-semibold text-sm text-ink">Chuyển khoản QR 24/7</h4>
                <p class="text-xs text-stone-500 mt-1 leading-relaxed">Điền sẵn đúng số tiền &amp; mã đơn hàng, hoặc thanh toán COD tại nhà.</p>
            </div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-5 flex items-start gap-3.5">
            <div class="w-10 h-10 rounded-lg bg-forest-soft text-forest flex items-center justify-center shrink-0">
                <i class="fa-solid fa-rotate-left"></i>
            </div>
            <div>
                <h4 class="font-semibold text-sm text-ink">Đổi trả trong 7 ngày</h4>
                <p class="text-xs text-stone-500 mt-1 leading-relaxed">Miễn phí đổi mới nếu sách bị lỗi in ấn hoặc móp méo khi vận chuyển.</p>
            </div>
        </div>
    </section>

</main>

<script>
    function switchShelfTab(catId) {
        document.querySelectorAll('.shelf-tab-btn').forEach(btn => {
            const active = parseInt(btn.dataset.shelfTab, 10) === catId;
            btn.className = 'shelf-tab-btn shrink-0 px-3.5 py-1.5 rounded-full text-xs font-semibold border transition ' +
                (active
                    ? 'bg-forest text-white border-forest'
                    : 'bg-white text-stone-600 border-sand hover:border-forest/40 hover:text-forest');
        });
        document.querySelectorAll('.shelf-panel').forEach(panel => {
            const active = parseInt(panel.dataset.shelfPanel, 10) === catId;
            panel.classList.toggle('hidden', !active);
        });
    }
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
