<?php
// =============================================================================
// File: admin/views/users.php
// Vai trò: Giao diện Tab 5 — Danh sách thành viên kèm vai trò & tổng số đơn đã đặt.
// Ánh xạ báo cáo: FR-09.
// =============================================================================
?>
<section class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
    <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách thành viên (<?= count($usersList) ?>)</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-xs text-left border-collapse">
            <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                <tr>
                    <th class="py-3 px-3 font-semibold">Tài khoản</th>
                    <th class="py-3 px-3 font-semibold">Liên hệ</th>
                    <th class="py-3 px-3 font-semibold">Địa chỉ</th>
                    <th class="py-3 px-3 font-semibold text-center">Vai trò</th>
                    <th class="py-3 px-3 font-semibold text-center">Đơn hàng</th>
                    <th class="py-3 px-3 font-semibold">Ngày tạo</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-sand/80">
                <?php foreach ($usersList as $ul): ?>
                    <tr class="hover:bg-paper/70">
                        <td class="py-3 px-3">
                            <div class="font-semibold text-ink"><?= htmlspecialchars($ul['full_name']) ?></div>
                            <div class="font-mono-code text-[11px] text-stone-500">@<?= htmlspecialchars($ul['username']) ?></div>
                        </td>
                        <td class="py-3 px-3">
                            <div><?= htmlspecialchars($ul['email']) ?></div>
                            <div class="text-[11px] text-stone-500"><?= htmlspecialchars($ul['phone'] ?: '—') ?></div>
                        </td>
                        <td class="py-3 px-3 text-stone-600 max-w-xs truncate"><?= htmlspecialchars($ul['address'] ?: '—') ?></td>
                        <td class="py-3 px-3 text-center">
                            <span class="px-2 py-0.5 rounded-full text-[10px] font-semibold <?= $ul['role'] === 'admin' ? 'bg-amber-100 text-amber-900' : 'bg-forest-soft text-forest' ?>">
                                <?= $ul['role'] === 'admin' ? 'Admin' : 'Khách hàng' ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-center font-semibold text-ink"><?= (int)$ul['order_count'] ?></td>
                        <td class="py-3 px-3 text-stone-500 whitespace-nowrap"><?= htmlspecialchars(date('d/m/Y', strtotime($ul['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
