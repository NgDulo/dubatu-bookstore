<?php
// =============================================================================
// File: admin/views/promos.php
// Vai trò: Giao diện Tab 4 — Quản lý mã giảm giá (CRUD + bật/tắt is_active).
// Ánh xạ báo cáo: FR-09, BR-02 (công thức chiết khấu), BR-03 (đơn đầu tiên).
// =============================================================================
?>
<section class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
    <!-- Danh sách voucher hiện có -->
    <div class="lg:col-span-7 bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
        <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách mã giảm giá (<?= count($promos) ?>)</h2>
        <div class="space-y-3">
            <?php if (empty($promos)): ?>
                <p class="text-xs text-stone-500 py-6 text-center">Chưa có mã khuyến mãi nào.</p>
            <?php else: foreach ($promos as $p):
                $isActive = !empty($p['is_active']);
            ?>
                <div class="border border-sand rounded-xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs <?= $isActive ? 'bg-paper' : 'bg-stone-50 opacity-70' ?>">
                    <div class="space-y-1">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="font-mono-code font-bold px-2.5 py-0.5 rounded <?= $isActive ? 'bg-forest text-white' : 'bg-stone-300 text-stone-700' ?>">
                                <?= htmlspecialchars($p['promo_code']) ?>
                            </span>
                            <span class="font-bold text-terracotta">-<?= (int)$p['discount_percent'] ?>% (tối đa <?= formatVND($p['max_discount']) ?>)</span>
                            <?php if (!empty($p['first_order_only'])): ?>
                                <span class="px-2 py-0.5 rounded-full bg-amber-100 text-amber-900 text-[10px] font-semibold">Đơn đầu tiên</span>
                            <?php endif; ?>
                        </div>
                        <div class="font-semibold text-ink"><?= htmlspecialchars($p['title']) ?></div>
                        <div class="text-[11px] text-stone-500">
                            Đơn tối thiểu: <strong><?= formatVND($p['min_order_value']) ?></strong> · HSD: <strong><?= htmlspecialchars($p['end_date']) ?></strong>
                        </div>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <form method="POST">
                            <?= csrfField() ?>
                            <input type="hidden" name="form_type" value="toggle_promo">
                            <input type="hidden" name="promo_id" value="<?= (int)$p['promo_id'] ?>">
                            <button type="submit"
                                    class="px-3 py-1.5 rounded-lg border font-semibold transition <?= $isActive ? 'border-amber-300 text-amber-800 hover:bg-amber-50' : 'border-forest text-forest hover:bg-forest-soft' ?>">
                                <?= $isActive ? 'Tạm tắt' : 'Bật lại' ?>
                            </button>
                        </form>
                        <form method="POST" onsubmit="return confirm('Xóa mã giảm giá <?= htmlspecialchars($p['promo_code'], ENT_QUOTES) ?>?');">
                            <?= csrfField() ?>
                            <input type="hidden" name="form_type" value="delete_promo">
                            <input type="hidden" name="promo_id" value="<?= (int)$p['promo_id'] ?>">
                            <button type="submit" class="px-2.5 py-1.5 rounded-lg border border-rose-200 text-rose-700 hover:bg-rose-50 font-semibold">
                                Xóa
                            </button>
                        </form>
                    </div>
                </div>
            <?php endforeach; endif; ?>
        </div>
    </div>

    <!-- Form tạo mã mới -->
    <div class="lg:col-span-5 bg-white border border-sand rounded-2xl p-6 space-y-4 shadow-xs">
        <h2 class="font-serif-editorial text-lg font-bold text-ink">Tạo mã giảm giá mới</h2>
        <form method="POST" class="space-y-3 text-xs">
            <?= csrfField() ?>
            <input type="hidden" name="form_type" value="add_promo">
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Mã giảm giá *</label>
                    <input type="text" name="promo_code" required placeholder="VD: DOCSACH25" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink uppercase font-mono-code">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Hạn sử dụng *</label>
                    <input type="date" name="end_date" value="2026-12-31" required class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
            </div>
            <div>
                <label class="block text-stone-700 font-semibold mb-1">Tiêu đề chương trình *</label>
                <input type="text" name="title" required placeholder="VD: Ưu đãi Hội Sách Mùa Thu" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
            </div>
            <div class="grid grid-cols-3 gap-3">
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">% giảm *</label>
                    <input type="number" name="discount_percent" required min="1" max="100" placeholder="15" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Giảm tối đa *</label>
                    <input type="number" name="max_discount" required min="0" placeholder="50000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Đơn tối thiểu *</label>
                    <input type="number" name="min_order_value" required min="0" placeholder="150000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                </div>
            </div>
            <div>
                <label class="block text-stone-700 font-semibold mb-1">Điều kiện áp dụng *</label>
                <textarea name="description" rows="2" required placeholder="Mô tả điều kiện sử dụng voucher..." class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink"></textarea>
            </div>
            <label class="flex items-center gap-2 text-stone-700 font-medium cursor-pointer">
                <input type="checkbox" name="first_order_only" value="1" class="accent-[#1B4332]">
                <span>Chỉ áp dụng cho đơn hàng đầu tiên (BR-03)</span>
            </label>
            <button type="submit" class="w-full bg-terracotta hover:bg-terracotta-hover text-white font-semibold py-2.5 rounded-lg transition">
                Tạo mã giảm giá
            </button>
        </form>
    </div>
</section>
