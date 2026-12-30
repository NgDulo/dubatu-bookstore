<?php
// =============================================================================
// File: admin/layout_header.php
// Vai trò: Khung giao diện ĐỘC LẬP của Cổng quản trị (Sidebar trái + Topbar + 5 KPI).
// Lưu ý: KHÔNG dùng header.php/footer.php của cửa hàng khách hàng.
// =============================================================================

$adminUser = currentUser();
$tabMeta = [
    'orders'    => ['title' => 'Quản lý đơn hàng',         'subtitle' => 'Theo dõi trạng thái giao hàng, đối soát QR và hoàn tồn kho khi hủy đơn (BR-06).'],
    'reconcile' => ['title' => 'Đối soát dòng tiền & Hoàn tiền', 'subtitle' => 'Tự động khớp tiền vào qua Push Webhook / Pull Sync / Sao kê và quản lý hoàn tiền thừa (BR-07).'],
    'books'     => ['title' => 'Quản lý kho sách',         'subtitle' => 'Thêm mới, chỉnh sửa thông tin ấn bản, cập nhật giá bán và tồn kho.'],
    'promos'    => ['title' => 'Quản lý mã giảm giá',      'subtitle' => 'Tạo, bật/tắt hoặc xóa voucher khuyến mãi và quy tắc đơn đầu tiên (BR-02, BR-03).'],
    'users'     => ['title' => 'Quản lý thành viên',       'subtitle' => 'Danh sách tài khoản độc giả và quản trị viên kèm thống kê số đơn hàng.'],
];
$curMeta = $tabMeta[$activeTab] ?? $tabMeta['orders'];

$navItems = [
    'orders'    => [
        'label' => 'Đơn hàng',
        'icon'  => 'fa-box-open',
        'badge' => $pendingCancelCount > 0 ? $pendingCancelCount : ($pendingQrCount > 0 ? $pendingQrCount : $totalOrders),
        'badgeClass' => $pendingCancelCount > 0
            ? 'bg-purple-500 text-white'
            : ($pendingQrCount > 0 ? 'bg-amber-400 text-[#122B20]' : 'bg-white/15 text-[#E8E2D6]'),
    ],
    'reconcile' => [
        'label' => 'Đối soát & Hoàn tiền',
        'icon'  => 'fa-money-bill-transfer',
        'badge' => $pendingRefundCnt > 0 ? $pendingRefundCnt : $totalTxCount,
        'badgeClass' => $pendingRefundCnt > 0 ? 'bg-rose-500 text-white' : 'bg-white/15 text-[#E8E2D6]',
    ],
    'books'     => [
        'label' => 'Kho sách',
        'icon'  => 'fa-book',
        'badge' => $totalBooks,
        'badgeClass' => 'bg-white/15 text-[#E8E2D6]',
    ],
    'promos'    => [
        'label' => 'Mã giảm giá',
        'icon'  => 'fa-ticket',
        'badge' => null,
        'badgeClass' => '',
    ],
    'users'     => [
        'label' => 'Thành viên',
        'icon'  => 'fa-users',
        'badge' => $totalUsers,
        'badgeClass' => 'bg-white/15 text-[#E8E2D6]',
    ],
];
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($curMeta['title']) ?> | DUBATU Admin Portal</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        paper: '#F6F4EF',
                        linen: '#EFEBE2',
                        sand: '#E2DBD0',
                        ink: '#1F1D1A',
                        forest: { DEFAULT: '#1B4332', hover: '#143326', soft: '#EDF4F0' },
                        terracotta: { DEFAULT: '#B83B2A', hover: '#962E20', soft: '#FDF1EE' }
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
    <link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700&family=JetBrains+Mono:wght@500;600&family=Lora:wght@600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=20261230">
</head>
<body class="min-h-screen bg-paper text-ink selection:bg-forest/15 selection:text-forest">

    <!-- Lớp nền mờ khi mở Sidebar trên Mobile -->
    <div id="adminSidebarOverlay" onclick="toggleAdminSidebar(false)"
         class="hidden fixed inset-0 z-40 bg-black/50 lg:hidden"></div>

    <div class="min-h-screen flex">
        <!-- SIDEBAR CỐ ĐỊNH BÊN TRÁI (CHỈ DÀNH CHO ADMIN PORTAL) -->
        <aside id="adminSidebar"
               class="fixed inset-y-0 left-0 z-50 w-64 bg-[#122B20] text-[#E8E2D6] flex flex-col transform -translate-x-full lg:translate-x-0 lg:sticky lg:top-0 lg:h-screen transition-transform duration-200 ease-out shrink-0 border-r border-black/20">

            <!-- Logo & Nhãn phân hệ -->
            <div class="px-5 py-5 border-b border-white/10 flex items-center justify-between gap-2">
                <a href="admin.php" class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-xl bg-[#E8C58E] text-[#122B20] flex items-center justify-center shadow-sm">
                        <i class="fa-solid fa-shield-halved text-base"></i>
                    </div>
                    <div class="leading-tight">
                        <div class="font-serif-editorial text-lg font-bold text-white tracking-tight">DUBATU</div>
                        <div class="text-[10px] font-mono-code uppercase tracking-[0.16em] text-[#E8C58E]">Admin Portal</div>
                    </div>
                </a>
                <button type="button" onclick="toggleAdminSidebar(false)"
                        class="lg:hidden w-8 h-8 rounded-lg hover:bg-white/10 text-[#C7D3CC] flex items-center justify-center">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>

            <!-- Menu 5 phân khu quản trị -->
            <nav class="flex-1 overflow-y-auto px-3 py-4 space-y-1 text-xs">
                <div class="px-3 pb-2 text-[10px] uppercase tracking-[0.14em] text-[#8FA398] font-semibold">
                    Bảng điều khiển
                </div>
                <?php foreach ($navItems as $tk => $nv):
                    $isActive = ($activeTab === $tk);
                ?>
                    <a href="admin.php?tab=<?= $tk ?>"
                       class="flex items-center justify-between gap-2 px-3 py-2.5 rounded-xl font-medium transition <?= $isActive ? 'bg-white/15 text-white shadow-xs' : 'text-[#C7D3CC] hover:bg-white/8 hover:text-white' ?>">
                        <span class="flex items-center gap-2.5 min-w-0">
                            <i class="fa-solid <?= $nv['icon'] ?> w-4 text-center <?= $isActive ? 'text-[#E8C58E]' : 'text-[#8FA398]' ?>"></i>
                            <span class="truncate"><?= $nv['label'] ?></span>
                        </span>
                        <?php if ($nv['badge'] !== null): ?>
                            <span class="px-1.5 py-0.5 rounded-full text-[10px] font-bold shrink-0 <?= $nv['badgeClass'] ?>">
                                <?= (int)$nv['badge'] ?>
                            </span>
                        <?php endif; ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <!-- Thông tin tài khoản & Liên kết thoát -->
            <div class="p-4 border-t border-white/10 space-y-3 bg-black/15 text-xs">
                <div class="flex items-center gap-2.5">
                    <div class="w-9 h-9 rounded-full bg-[#E8C58E]/20 border border-[#E8C58E]/40 text-[#E8C58E] font-bold flex items-center justify-center shrink-0">
                        <?= mb_strtoupper(mb_substr($adminUser['full_name'] ?? 'A', 0, 1, 'UTF-8'), 'UTF-8') ?>
                    </div>
                    <div class="min-w-0">
                        <div class="font-semibold text-white truncate"><?= htmlspecialchars($adminUser['full_name'] ?? 'Quản trị viên') ?></div>
                        <div class="text-[11px] font-mono-code text-[#8FA398] truncate">@<?= htmlspecialchars($adminUser['username'] ?? 'admin') ?></div>
                    </div>
                </div>
                <div class="grid grid-cols-2 gap-2">
                    <a href="index.php" target="_blank" rel="noopener"
                       class="px-2.5 py-2 rounded-lg bg-white/10 hover:bg-white/20 text-[#EAE4D7] font-medium text-center transition inline-flex items-center justify-center gap-1">
                        <span>Cửa hàng</span>
                        <i class="fa-solid fa-arrow-up-right-from-square text-[9px]"></i>
                    </a>
                    <a href="admin_logout.php"
                       class="px-2.5 py-2 rounded-lg bg-rose-500/20 hover:bg-rose-500/35 text-rose-200 font-semibold text-center transition inline-flex items-center justify-center gap-1">
                        <i class="fa-solid fa-right-from-bracket text-[10px]"></i>
                        <span>Đăng xuất</span>
                    </a>
                </div>
            </div>
        </aside>

        <!-- KHU VỰC NỘI DUNG CHÍNH -->
        <div class="flex-1 flex flex-col min-w-0">
            <!-- Topbar nội bộ Admin -->
            <header class="bg-white/95 backdrop-blur-md border-b border-sand sticky top-0 z-30">
                <div class="px-4 sm:px-7 py-3.5 flex items-center justify-between gap-4">
                    <div class="flex items-center gap-3 min-w-0">
                        <button type="button" onclick="toggleAdminSidebar(true)" aria-label="Mở menu quản trị"
                                class="lg:hidden w-9 h-9 rounded-lg border border-sand text-ink hover:bg-linen flex items-center justify-center shrink-0">
                            <i class="fa-solid fa-bars text-sm"></i>
                        </button>
                        <div class="min-w-0">
                            <h1 class="font-serif-editorial text-lg sm:text-xl font-bold text-ink truncate">
                                <?= htmlspecialchars($curMeta['title']) ?>
                            </h1>
                            <p class="hidden sm:block text-[11px] text-stone-500 truncate mt-0.5">
                                <?= htmlspecialchars($curMeta['subtitle']) ?>
                            </p>
                        </div>
                    </div>
                    <div class="hidden sm:flex items-center gap-2 shrink-0 text-xs">
                        <a href="index.php" target="_blank" rel="noopener"
                           class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-sand bg-paper hover:border-forest text-stone-700 hover:text-forest font-medium transition">
                            <span>Xem cửa hàng</span>
                            <i class="fa-solid fa-arrow-up-right-from-square text-[10px]"></i>
                        </a>
                        <a href="admin_logout.php"
                           class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg border border-rose-200 bg-rose-50 hover:bg-rose-100 text-rose-700 font-semibold transition">
                            <i class="fa-solid fa-right-from-bracket text-[10px]"></i>
                            <span>Đăng xuất</span>
                        </a>
                    </div>
                </div>
            </header>

            <main class="flex-1 px-4 sm:px-7 py-6 space-y-6 w-full max-w-[1440px]">
                <!-- Thông báo kết quả thao tác POST -->
                <?php if ($msg): ?>
                    <div class="bg-forest-soft border border-[#C6DDD0] text-forest px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
                        <i class="fa-solid fa-circle-check shrink-0"></i>
                        <span><?= htmlspecialchars($msg) ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($err): ?>
                    <div class="bg-rose-50 border border-rose-200 text-rose-800 px-4 py-3 rounded-xl text-xs font-medium flex items-center gap-2">
                        <i class="fa-solid fa-circle-exclamation shrink-0"></i>
                        <span><?= htmlspecialchars($err) ?></span>
                    </div>
                <?php endif; ?>

                <!-- 5 thẻ KPI tổng quan toàn hệ thống -->
                <section class="grid grid-cols-2 lg:grid-cols-5 gap-3.5">
                    <div class="bg-white border border-sand rounded-xl p-4">
                        <div class="text-[11px] text-stone-500 font-medium">Tổng đầu sách</div>
                        <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalBooks) ?></div>
                        <?php if ($lowStockBooks > 0): ?>
                            <div class="text-[11px] text-amber-700 mt-1"><?= $lowStockBooks ?> cuốn sắp hết kho</div>
                        <?php endif; ?>
                    </div>
                    <div class="bg-white border border-sand rounded-xl p-4">
                        <div class="text-[11px] text-stone-500 font-medium">Tổng đơn hàng</div>
                        <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalOrders) ?></div>
                        <?php if ($pendingCancelCount > 0): ?>
                            <a href="admin.php?tab=orders&status=<?= urlencode('Chờ xác nhận hủy') ?>"
                               class="block text-[11px] font-semibold text-purple-700 hover:underline mt-1">
                                <?= $pendingCancelCount ?> yêu cầu chờ duyệt hủy
                            </a>
                        <?php endif; ?>
                    </div>
                    <div class="bg-white border border-sand rounded-xl p-4">
                        <div class="text-[11px] text-stone-500 font-medium">Chờ thanh toán QR</div>
                        <div class="font-serif-editorial text-2xl font-bold text-amber-700 mt-1"><?= number_format($pendingQrCount) ?></div>
                    </div>
                    <div class="bg-white border border-sand rounded-xl p-4">
                        <div class="text-[11px] text-stone-500 font-medium">Thành viên</div>
                        <div class="font-serif-editorial text-2xl font-bold text-ink mt-1"><?= number_format($totalUsers) ?></div>
                    </div>
                    <div class="bg-white border border-sand rounded-xl p-4 col-span-2 lg:col-span-1">
                        <div class="text-[11px] text-stone-500 font-medium">Doanh thu xác nhận</div>
                        <div class="font-serif-editorial text-xl font-bold text-terracotta mt-1"><?= formatVND($revenue) ?></div>
                    </div>
                </section>
