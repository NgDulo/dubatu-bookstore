<?php
// =============================================================================
// File: header.php
// Vai trò: Khung đầu trang DÀNH RIÊNG cho cửa hàng khách hàng (Storefront).
// Bao gồm: Topbar tiện ích, thanh tìm kiếm, menu danh mục 2 cấp động, giỏ hàng,
//          khung Toast thông báo nổi & các hàm JS dùng chung (quickAddToCart).
// Ánh xạ báo cáo: FR-01 (Menu danh mục 2 cấp), NFR-05 (Responsive mobile/desktop).
// =============================================================================
require_once __DIR__ . '/config/db.php';

$cartCount = getCartTotalQty();
$catBundle = getCategoriesWithCounts($conn);
$navTree   = $catBundle['tree'];
$totalCatalogBooks = (int)$conn->query("SELECT COUNT(*) FROM books")->fetchColumn();
$user      = currentUser();
$currentPage = basename($_SERVER['PHP_SELF']);
$activeSlug  = $_GET['slug'] ?? '';
$pageTitle   = isset($pageTitle) ? ($pageTitle . ' | Nhà Sách DUBATU') : 'Nhà Sách DUBATU — Sách Chọn Lọc & Văn Phòng Phẩm';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        paper: '#FBF9F5',
                        linen: '#F4EFE6',
                        sand: '#E6DFD3',
                        ink: '#1F1D1A',
                        forest: {
                            DEFAULT: '#1B4332',
                            hover: '#143326',
                            soft: '#EDF4F0'
                        },
                        terracotta: {
                            DEFAULT: '#B83B2A',
                            hover: '#962E20',
                            soft: '#FDF1EE'
                        }
                    },
                    fontFamily: {
                        sans: ['"Be Vietnam Pro"', 'system-ui', 'sans-serif'],
                        serif: ['"Lora"', 'Georgia', 'serif'],
                        mono: ['"JetBrains Mono"', 'ui-monospace', 'monospace']
                    }
                }
            }
        }
    </script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:ital,wght@0,400;0,500;0,600;0,700;1,400&family=JetBrains+Mono:wght@500;600&family=Lora:ital,wght@0,500;0,600;0,700;1,500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=20261210">
</head>
<body class="min-h-screen flex flex-col bg-paper text-ink selection:bg-forest/15 selection:text-forest">

    <!-- Thanh tiện ích trên cùng (gọn, tĩnh, chuẩn nhà sách) -->
    <div class="bg-forest text-[#EAE4D7] text-[11px] sm:text-xs border-b border-black/10">
        <div class="max-w-7xl mx-auto px-4 py-2 flex items-center justify-between gap-4">
            <div class="flex items-center gap-4 truncate">
                <span class="inline-flex items-center gap-1.5">
                    <i class="fa-solid fa-tag text-[#E8C58E] text-[10px]"></i>
                    <span>Đơn đầu tiên nhập <strong class="text-white font-mono-code">WELCOME20</strong> giảm 20%</span>
                </span>
                <span class="hidden md:inline text-white/30">|</span>
                <span class="hidden md:inline-flex items-center gap-1.5 text-[#D8D0C2]">
                    <i class="fa-solid fa-qrcode text-[#E8C58E] text-[10px]"></i>
                    <span>Thanh toán QR 24/7 &amp; Giao hàng toàn quốc</span>
                </span>
            </div>
            <div class="hidden sm:flex items-center gap-4 shrink-0 text-[#D8D0C2]">
                <a href="orders.php" class="hover:text-white transition">Tra cứu đơn hàng</a>
                <a href="index.php#voucherSection" class="hover:text-white transition">Mã giảm giá</a>
                <span class="text-white/30">|</span>
                <span class="inline-flex items-center gap-1.5 text-white font-medium">
                    <i class="fa-solid fa-phone text-[10px] text-[#E8C58E]"></i> 1900 6868
                </span>
            </div>
        </div>
    </div>

    <!-- Header chính -->
    <header class="bg-white/95 backdrop-blur-md sticky top-0 z-40 border-b border-sand shadow-[0_1px_2px_rgba(31,29,26,0.04)]">
        <div class="max-w-7xl mx-auto px-4 py-3.5 flex items-center justify-between gap-3 sm:gap-6">

            <!-- Nút menu mobile + Logo DUBATU -->
            <div class="flex items-center gap-3 shrink-0">
                <button type="button" onclick="toggleMobileMenu()" aria-label="Mở danh mục"
                        class="lg:hidden w-9 h-9 rounded-lg border border-sand text-ink hover:bg-linen flex items-center justify-center transition">
                    <i class="fa-solid fa-bars text-sm"></i>
                </button>

                <a href="index.php" class="flex items-center gap-2.5 group">
                    <div class="w-10 h-10 rounded-lg bg-forest text-paper flex items-center justify-center shadow-sm group-hover:bg-forest-hover transition">
                        <i class="fa-solid fa-book-open text-base"></i>
                    </div>
                    <div class="leading-tight">
                        <div class="text-xl sm:text-2xl font-bold font-serif-editorial tracking-tight text-ink">
                            DUBATU
                        </div>
                        <div class="text-[10px] uppercase tracking-[0.16em] text-stone-500 font-medium -mt-0.5">
                            Nhà sách trực tuyến
                        </div>
                    </div>
                </a>
            </div>

            <!-- Thanh tìm kiếm (Desktop & Tablet) -->
            <form action="category.php" method="GET" class="hidden md:flex flex-1 max-w-xl relative">
                <input name="q" type="text" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
                       placeholder="Tìm tên sách, tác giả, nhà xuất bản hoặc mã ISBN..."
                       class="w-full bg-paper border border-[#DDD5C7] hover:border-[#C7BCA9] focus:border-forest focus:bg-white focus:ring-2 focus:ring-forest/10 rounded-lg py-2.5 pl-4 pr-12 text-sm text-ink placeholder-stone-400 focus:outline-none transition">
                <button type="submit" aria-label="Tìm kiếm"
                        class="absolute right-1.5 top-1.5 bottom-1.5 px-3.5 bg-forest hover:bg-forest-hover text-white rounded-md flex items-center justify-center transition">
                    <i class="fa-solid fa-magnifying-glass text-xs"></i>
                </button>
            </form>

            <!-- Tiện ích tài khoản & giỏ hàng -->
            <div class="flex items-center gap-2 sm:gap-3 shrink-0">
                <a href="orders.php" title="Tra cứu đơn hàng"
                   class="hidden xl:flex items-center gap-2 px-3 py-2 rounded-lg text-stone-600 hover:text-forest hover:bg-linen transition text-xs font-medium">
                    <i class="fa-regular fa-rectangle-list text-base text-stone-500"></i>
                    <span>Đơn hàng</span>
                </a>

                <?php if ($user): ?>
                    <div class="relative nav-dropdown">
                        <button type="button"
                                class="flex items-center gap-2 px-3 py-2 rounded-lg border border-sand bg-paper hover:bg-linen text-xs font-medium text-ink transition">
                            <span class="w-6 h-6 rounded-full <?= isAdmin() ? 'bg-amber-100 text-amber-800' : 'bg-forest-soft text-forest' ?> flex items-center justify-center text-[11px] font-bold">
                                <?= mb_strtoupper(mb_substr($user['full_name'], 0, 1, 'UTF-8'), 'UTF-8') ?>
                            </span>
                            <span class="hidden sm:inline max-w-[105px] truncate"><?= htmlspecialchars($user['full_name']) ?></span>
                            <i class="fa-solid fa-chevron-down text-[10px] text-stone-400"></i>
                        </button>

                        <div class="nav-dropdown-panel absolute right-0 top-full pt-1.5 w-52 z-50">
                            <div class="bg-white border border-sand rounded-xl shadow-lg py-1.5 text-xs">
                                <div class="px-3.5 py-2 border-b border-sand/80">
                                    <div class="font-semibold text-ink truncate"><?= htmlspecialchars($user['full_name']) ?></div>
                                    <div class="text-[11px] text-stone-500 truncate"><?= htmlspecialchars($user['email']) ?></div>
                                </div>
                                <?php if (isAdmin()): ?>
                                    <a href="admin.php" target="_blank" rel="noopener"
                                       class="flex items-center justify-between gap-2 px-3.5 py-2 text-amber-800 font-semibold hover:bg-amber-50 transition">
                                        <span class="flex items-center gap-2.5"><i class="fa-solid fa-sliders w-4 text-center"></i> Mở Cổng quản trị</span>
                                        <i class="fa-solid fa-arrow-up-right-from-square text-[10px] opacity-70"></i>
                                    </a>
                                <?php endif; ?>
                                <a href="profile.php" class="flex items-center gap-2.5 px-3.5 py-2 text-stone-700 hover:bg-linen hover:text-forest transition">
                                    <i class="fa-regular fa-user w-4 text-center"></i> Thông tin tài khoản
                                </a>
                                <a href="orders.php" class="flex items-center gap-2.5 px-3.5 py-2 text-stone-700 hover:bg-linen hover:text-forest transition">
                                    <i class="fa-solid fa-box-archive w-4 text-center"></i> Lịch sử đơn hàng
                                </a>
                                <div class="my-1 border-t border-sand/80"></div>
                                <a href="logout.php" class="flex items-center gap-2.5 px-3.5 py-2 text-terracotta hover:bg-terracotta-soft transition font-medium">
                                    <i class="fa-solid fa-arrow-right-from-bracket w-4 text-center"></i> Đăng xuất
                                </a>
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <a href="login.php"
                       class="flex items-center gap-1.5 px-3 py-2 rounded-lg border border-sand text-stone-700 hover:border-forest hover:text-forest text-xs font-medium transition">
                        <i class="fa-regular fa-user text-sm"></i>
                        <span class="hidden sm:inline">Đăng nhập</span>
                    </a>
                <?php endif; ?>

                <a href="cart.php"
                   class="relative flex items-center gap-2 px-3.5 py-2 rounded-lg bg-forest hover:bg-forest-hover text-white text-xs font-semibold transition shadow-sm">
                    <i class="fa-solid fa-bag-shopping text-sm"></i>
                    <span class="hidden sm:inline">Giỏ hàng</span>
                    <span id="headerCartCount"
                          class="min-w-[20px] h-5 px-1.5 rounded-full bg-terracotta text-white text-[11px] font-bold inline-flex items-center justify-center">
                        <?= $cartCount ?>
                    </span>
                </a>
            </div>
        </div>

        <!-- Thanh tìm kiếm trên Mobile -->
        <div class="md:hidden px-4 pb-3">
            <form action="category.php" method="GET" class="relative">
                <input name="q" type="text" value="<?= htmlspecialchars($_GET['q'] ?? '') ?>"
                       placeholder="Tìm sách, tác giả, mã ISBN..."
                       class="w-full bg-paper border border-[#DDD5C7] focus:border-forest rounded-lg py-2 pl-3.5 pr-11 text-xs text-ink placeholder-stone-400 focus:outline-none">
                <button type="submit" aria-label="Tìm kiếm"
                        class="absolute right-1 top-1 bottom-1 px-3 bg-forest text-white rounded-md text-xs">
                    <i class="fa-solid fa-magnifying-glass"></i>
                </button>
            </form>
        </div>

        <!-- Menu danh mục ngang (Desktop) -->
        <nav class="hidden lg:block bg-linen/70 border-t border-sand/90">
            <div class="max-w-7xl mx-auto px-4 flex items-center justify-between text-[13px]">
                <div class="flex items-center gap-1">
                    <a href="category.php"
                       class="px-3 py-2.5 font-medium transition border-b-2 <?= ($currentPage === 'category.php' && $activeSlug === '') ? 'border-forest text-forest' : 'border-transparent text-stone-700 hover:text-forest' ?>">
                        Tất cả sách <span class="text-[11px] text-stone-400 ml-0.5">(<?= $totalCatalogBooks ?>)</span>
                    </a>

                    <?php foreach ($navTree as $parent):
                        $hasChildren = !empty($parent['children']);
                        $isParentActive = ($activeSlug === $parent['slug']);
                        if (!$isParentActive && $hasChildren) {
                            foreach ($parent['children'] as $ch) {
                                if ($ch['slug'] === $activeSlug) {
                                    $isParentActive = true;
                                    break;
                                }
                            }
                        }
                    ?>
                        <div class="relative <?= $hasChildren ? 'nav-dropdown' : '' ?>">
                            <a href="category.php?slug=<?= urlencode($parent['slug']) ?>"
                               class="inline-flex items-center gap-1.5 px-3 py-2.5 font-medium transition border-b-2 <?= $isParentActive ? 'border-forest text-forest' : 'border-transparent text-stone-700 hover:text-forest' ?>">
                                <span><?= htmlspecialchars($parent['name']) ?></span>
                                <?php if ($hasChildren): ?>
                                    <i class="fa-solid fa-chevron-down text-[9px] text-stone-400"></i>
                                <?php endif; ?>
                            </a>

                            <?php if ($hasChildren): ?>
                                <div class="nav-dropdown-panel absolute left-0 top-full pt-1 w-60 z-50">
                                    <div class="bg-white border border-sand rounded-xl shadow-lg py-1.5 text-xs">
                                        <a href="category.php?slug=<?= urlencode($parent['slug']) ?>"
                                           class="flex items-center justify-between px-4 py-2 font-semibold text-forest hover:bg-forest-soft transition">
                                            <span>Xem tất cả <?= htmlspecialchars($parent['name']) ?></span>
                                            <span class="text-[11px] text-stone-500"><?= $parent['total_count'] ?></span>
                                        </a>
                                        <div class="my-1 border-t border-sand/80"></div>
                                        <?php foreach ($parent['children'] as $child): ?>
                                            <a href="category.php?slug=<?= urlencode($child['slug']) ?>"
                                               class="flex items-center justify-between px-4 py-2 <?= $activeSlug === $child['slug'] ? 'bg-linen text-forest font-semibold' : 'text-stone-700 hover:bg-linen hover:text-forest' ?> transition">
                                                <span><?= htmlspecialchars($child['name']) ?></span>
                                                <span class="text-[11px] text-stone-400"><?= $child['direct_count'] ?></span>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="flex items-center gap-4 text-xs">
                    <a href="index.php#voucherSection" class="inline-flex items-center gap-1.5 text-terracotta hover:text-terracotta-hover font-semibold transition">
                        <i class="fa-solid fa-ticket text-[11px]"></i> Kho Voucher
                    </a>
                </div>
            </div>
        </nav>

        <!-- Menu ngăn kéo cho Mobile -->
        <div id="mobileMenu" class="hidden lg:hidden bg-white border-t border-sand px-4 py-4 space-y-2 text-sm shadow-lg">
            <a href="category.php" class="flex items-center justify-between py-2 px-3 rounded-lg hover:bg-linen font-semibold text-forest">
                <span>Tất cả sách</span>
                <span class="text-xs text-stone-500"><?= $totalCatalogBooks ?></span>
            </a>
            <?php foreach ($navTree as $parent): ?>
                <div class="space-y-1">
                    <a href="category.php?slug=<?= urlencode($parent['slug']) ?>" class="flex items-center justify-between py-1.5 px-3 rounded-lg hover:bg-linen font-medium text-ink">
                        <span><?= htmlspecialchars($parent['name']) ?></span>
                        <span class="text-xs text-stone-400"><?= $parent['total_count'] ?></span>
                    </a>
                    <?php if (!empty($parent['children'])): ?>
                        <div class="pl-5 space-y-0.5">
                            <?php foreach ($parent['children'] as $child): ?>
                                <a href="category.php?slug=<?= urlencode($child['slug']) ?>" class="flex items-center justify-between py-1 px-3 text-xs text-stone-600 hover:text-forest">
                                    <span>— <?= htmlspecialchars($child['name']) ?></span>
                                    <span class="text-stone-400"><?= $child['direct_count'] ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <div class="pt-2 border-t border-sand flex flex-wrap gap-2 text-xs">
                <a href="index.php#voucherSection" class="px-3 py-1.5 rounded-lg bg-terracotta-soft text-terracotta font-semibold">Kho Voucher</a>
                <a href="orders.php" class="px-3 py-1.5 rounded-lg bg-linen text-stone-700 font-medium">Tra cứu đơn hàng</a>
                <?php if ($user): ?>
                    <a href="profile.php" class="px-3 py-1.5 rounded-lg bg-linen text-stone-700 font-medium">Tài khoản</a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <!-- Khung hiển thị thông báo nổi (Toast) -->
    <div id="dubatuToastContainer" class="fixed bottom-5 right-5 z-50 flex flex-col gap-2 max-w-sm pointer-events-none"></div>

    <script>
        window.DUBATU_CSRF = <?= json_encode(csrfToken()) ?>;

        function toggleMobileMenu() {
            const el = document.getElementById('mobileMenu');
            if (el) el.classList.toggle('hidden');
        }

        function showDubatuToast(message, isError = false) {
            const container = document.getElementById('dubatuToastContainer');
            if (!container) return;
            const toast = document.createElement('div');
            toast.className = 'dubatu-toast pointer-events-auto flex items-center gap-3 px-4 py-3 rounded-xl shadow-lg border text-xs font-medium ' +
                (isError
                    ? 'bg-rose-950 text-rose-50 border-rose-800'
                    : 'bg-ink text-paper border-stone-700');
            toast.innerHTML =
                '<i class="fa-solid ' + (isError ? 'fa-circle-exclamation text-rose-300' : 'fa-circle-check text-emerald-400') + ' text-sm shrink-0"></i>' +
                '<span class="leading-snug flex-1"></span>' +
                (!isError ? '<a href="cart.php" class="text-[#E8C58E] hover:underline font-semibold shrink-0 ml-1">Xem giỏ</a>' : '');
            toast.querySelector('span').textContent = message;
            container.appendChild(toast);
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transition = 'opacity 0.25s ease';
                setTimeout(() => toast.remove(), 260);
            }, 3200);
        }

        async function quickAddToCart(bookId, btnEl) {
            if (btnEl) {
                btnEl.disabled = true;
                btnEl.dataset.prevHtml = btnEl.innerHTML;
                btnEl.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i>';
            }
            try {
                const fd = new FormData();
                fd.append('book_id', bookId);
                fd.append('quantity', 1);
                fd.append('_csrf', window.DUBATU_CSRF);
                const res = await fetch('cart_add.php', { method: 'POST', body: fd });
                const data = await res.json();
                if (data.ok) {
                    const badge = document.getElementById('headerCartCount');
                    if (badge) badge.textContent = data.cart_count;
                    showDubatuToast(data.message, false);
                } else {
                    showDubatuToast(data.message || 'Không thể thêm vào giỏ hàng.', true);
                }
            } catch (err) {
                showDubatuToast('Lỗi kết nối máy chủ. Vui lòng thử lại.', true);
            } finally {
                if (btnEl) {
                    btnEl.disabled = false;
                    btnEl.innerHTML = btnEl.dataset.prevHtml || '<i class="fa-solid fa-plus"></i> Thêm';
                }
            }
        }

        function copyTextValue(text, label) {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    showDubatuToast('Đã sao chép ' + (label || text));
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
                showDubatuToast('Đã sao chép ' + (label || text));
            }
        }
    </script>
