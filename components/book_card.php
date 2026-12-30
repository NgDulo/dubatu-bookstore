<?php
// =============================================================================
// File: components/book_card.php
// Vai trò: Component hiển thị thẻ sản phẩm (bìa đứng 2:3, % giảm giá, SVG fallback,
//          nút thêm nhanh vào giỏ hàng qua AJAX).
// Đầu vào: Mảng $b (1 dòng sách từ bảng books, tùy chọn category_name).
// =============================================================================

$discountPercent = calcDiscountPercent($b['price'] ?? 0, $b['discount_price'] ?? 0);
$isOutOfStock    = ((int)($b['stock'] ?? 0) <= 0);
$fallbackSvg     = "data:image/svg+xml;charset=UTF-8," . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="300" height="450" viewBox="0 0 300 450">'
    . '<rect width="300" height="450" fill="#1B4332"/>'
    . '<rect x="18" y="18" width="264" height="414" fill="none" stroke="#E8C58E" stroke-opacity="0.45" stroke-width="2"/>'
    . '<text x="150" y="210" fill="#FBF9F5" font-family="Georgia,serif" font-size="22" font-weight="bold" text-anchor="middle">DUBATU</text>'
    . '<text x="150" y="242" fill="#E8C58E" font-family="sans-serif" font-size="13" text-anchor="middle">NHÀ SÁCH TRỰC TUYẾN</text>'
    . '</svg>'
);
?>
<article class="book-card rounded-xl overflow-hidden flex flex-col justify-between group">
    <div>
        <!-- Sân khấu bìa sách tỷ lệ đứng 2:3 -->
        <a href="book-detail.php?id=<?= (int)$b['book_id'] ?>" class="book-stage relative flex items-center justify-center p-4 sm:p-5">
            <div class="book-cover-frame w-[74%] max-w-[144px] bg-stone-200">
                <img src="<?= htmlspecialchars($b['image_url']) ?>"
                     alt="<?= htmlspecialchars($b['title']) ?>"
                     loading="lazy"
                     onerror="this.onerror=null;this.src='<?= $fallbackSvg ?>';"
                     class="w-full h-full object-cover">
            </div>

            <?php if ($discountPercent > 0): ?>
                <span class="absolute top-2.5 left-2.5 bg-terracotta text-white text-[10px] font-bold px-2 py-0.5 rounded shadow-sm">
                    -<?= $discountPercent ?>%
                </span>
            <?php endif; ?>

            <?php if ($isOutOfStock): ?>
                <span class="absolute top-2.5 right-2.5 bg-stone-800/85 text-white text-[10px] font-semibold px-2 py-0.5 rounded">
                    Tạm hết
                </span>
            <?php endif; ?>
        </a>

        <!-- Thông tin sách -->
        <div class="px-3.5 pt-3 pb-2 space-y-1">
            <?php if (!empty($b['category_name'])): ?>
                <div class="text-[10px] uppercase tracking-wider font-semibold text-forest/80 truncate">
                    <?= htmlspecialchars($b['category_name']) ?>
                </div>
            <?php endif; ?>

            <h3 class="text-[13px] sm:text-sm font-semibold text-ink leading-snug line-clamp-2 min-h-[2.45rem] group-hover:text-forest transition">
                <a href="book-detail.php?id=<?= (int)$b['book_id'] ?>">
                    <?= htmlspecialchars($b['title']) ?>
                </a>
            </h3>

            <div class="text-[11px] text-stone-500 truncate">
                <?= htmlspecialchars($b['author']) ?>
            </div>
        </div>
    </div>

    <!-- Giá & nút thêm giỏ nhanh -->
    <div class="px-3.5 pb-3.5 pt-2 mt-1 border-t border-sand/70 space-y-2.5">
        <div class="flex items-baseline justify-between gap-2">
            <div class="flex items-baseline gap-1.5 flex-wrap">
                <span class="text-terracotta font-bold text-sm sm:text-[15px]">
                    <?= formatVND($b['discount_price']) ?>
                </span>
                <?php if ((float)$b['price'] > (float)$b['discount_price']): ?>
                    <span class="text-[11px] text-stone-400 line-through">
                        <?= formatVND($b['price']) ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if (isset($b['sold_count'])): ?>
                <span class="text-[10px] text-stone-400 shrink-0">Đã bán <?= number_format((int)$b['sold_count']) ?></span>
            <?php endif; ?>
        </div>

        <div class="flex items-center gap-1.5">
            <?php if ($isOutOfStock): ?>
                <a href="book-detail.php?id=<?= (int)$b['book_id'] ?>"
                   class="w-full text-center py-1.5 px-2.5 rounded-lg border border-sand bg-linen text-stone-500 text-xs font-medium">
                    Xem chi tiết
                </a>
            <?php else: ?>
                <button type="button"
                        onclick="quickAddToCart(<?= (int)$b['book_id'] ?>, this)"
                        class="flex-1 inline-flex items-center justify-center gap-1.5 py-1.5 px-2.5 rounded-lg border border-forest/25 bg-forest-soft/60 hover:bg-forest text-forest hover:text-white text-xs font-semibold transition">
                    <i class="fa-solid fa-bag-shopping text-[11px]"></i>
                    <span>Thêm vào giỏ</span>
                </button>
                <a href="book-detail.php?id=<?= (int)$b['book_id'] ?>"
                   title="Xem chi tiết sách"
                   class="w-8 h-8 rounded-lg border border-sand hover:border-forest text-stone-500 hover:text-forest inline-flex items-center justify-center transition shrink-0">
                    <i class="fa-regular fa-eye text-xs"></i>
                </a>
            <?php endif; ?>
        </div>
    </div>
</article>
