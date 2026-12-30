<?php
// =============================================================================
// File: admin/views/orders.php
// Vai trò: Giao diện Tab 1 — Quản lý đơn hàng, xem tiến độ thanh toán QR & cập nhật trạng thái.
// Ánh xạ báo cáo: FR-09, BR-06 (hủy đơn hoàn kho, khóa trạng thái kết thúc).
// =============================================================================
?>
<section class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-5 shadow-xs">
    <div class="flex flex-col md:flex-row md:items-center justify-between gap-3">
        <h2 class="font-serif-editorial text-lg font-bold text-ink">Danh sách đơn hàng &amp; đối soát thanh toán</h2>
        <form method="GET" class="flex flex-wrap items-center gap-2 text-xs">
            <input type="hidden" name="tab" value="orders">
            <input type="text" name="oq" value="<?= htmlspecialchars($orderSearch) ?>" placeholder="Mã đơn, tên, SĐT..."
                   class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none focus:border-forest w-44">
            <select name="status" class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink focus:outline-none">
                <option value="">Tất cả trạng thái</option>
                <?php foreach (['Chờ xác nhận hủy', 'Chờ thanh toán QR', 'Thanh toán thiếu', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao', 'Hoàn tất', 'Đã hủy'] as $st): ?>
                    <option value="<?= $st ?>" <?= $orderFilterStatus === $st ? 'selected' : '' ?>><?= $st ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="bg-forest hover:bg-forest-hover text-white font-semibold px-3.5 py-1.5 rounded-lg transition">Lọc</button>
        </form>
    </div>

    <?php if (!empty($pendingCancelCount) && $pendingCancelCount > 0): ?>
        <div class="bg-purple-50 border border-purple-200 rounded-xl px-4 py-3 flex flex-wrap items-center justify-between gap-3 text-xs text-purple-900">
            <div class="flex items-center gap-2 font-medium">
                <i class="fa-solid fa-hourglass-half text-purple-600"></i>
                <span>Hiện có <strong><?= (int)$pendingCancelCount ?></strong> đơn hàng đang chờ xác nhận hủy (được ưu tiên hiển thị đầu danh sách).</span>
            </div>
            <?php if ($orderFilterStatus !== 'Chờ xác nhận hủy'): ?>
                <a href="admin.php?tab=orders&status=<?= urlencode('Chờ xác nhận hủy') ?>"
                   class="px-3 py-1.5 rounded-lg bg-purple-700 hover:bg-purple-800 text-white font-semibold transition shrink-0">
                    Xem <?= (int)$pendingCancelCount ?> yêu cầu chờ duyệt hủy
                </a>
            <?php else: ?>
                <a href="admin.php?tab=orders"
                   class="px-3 py-1.5 rounded-lg border border-purple-300 bg-white hover:bg-purple-100 text-purple-800 font-semibold transition shrink-0">
                    Xem tất cả đơn
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="overflow-x-auto">
        <table class="w-full text-xs text-left border-collapse">
            <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                <tr>
                    <th class="py-3 px-3 font-semibold">Mã đơn / Thời gian</th>
                    <th class="py-3 px-3 font-semibold">Khách hàng &amp; Chi tiết sách</th>
                    <th class="py-3 px-3 font-semibold">Thanh toán</th>
                    <th class="py-3 px-3 font-semibold">Trạng thái</th>
                    <th class="py-3 px-3 font-semibold">Cập nhật</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-sand/80">
                <?php if (empty($orders)): ?>
                    <tr><td colspan="5" class="py-10 text-center text-stone-500">Chưa có đơn hàng nào phù hợp.</td></tr>
                <?php else: foreach ($orders as $o):
                    $oid        = (int)$o['order_id'];
                    $items      = $orderItemsMap[$oid] ?? [];
                    $meta       = getOrderStatusMeta($o['payment_status']);
                    $isTerminal      = in_array($o['payment_status'], ['Đã hủy', 'Hoàn tất'], true);
                    $isCancelPending = ($o['payment_status'] === 'Chờ xác nhận hủy');
                    $isQrMethod      = in_array($o['payment_method'], ['BANK_QR', 'VIETQR'], true);
                    $oPaid           = (float)($o['paid_amount'] ?? 0);
                    $oOver           = (float)($o['overpaid_amount'] ?? 0);
                    $oRem            = max(0.0, (float)$o['final_amount'] - $oPaid);
                    $hasPaidBefore   = ($oPaid > 0 || ($o['prev_payment_status'] ?? '') === 'Đã thanh toán');
                ?>
                    <tr class="<?= $isCancelPending ? 'bg-purple-50/40 hover:bg-purple-50/70' : 'hover:bg-paper/70' ?> align-top">
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <div class="font-mono-code font-bold text-ink">#<?= htmlspecialchars($o['order_code']) ?></div>
                            <div class="text-[11px] text-stone-400 mt-0.5"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($o['created_at']))) ?></div>
                        </td>
                        <td class="py-3.5 px-3 space-y-1.5 min-w-[240px]">
                            <div>
                                <strong class="text-ink"><?= htmlspecialchars($o['customer_name']) ?></strong>
                                <span class="text-stone-500">· <?= htmlspecialchars($o['customer_phone']) ?></span>
                            </div>
                            <div class="text-[11px] text-stone-500"><?= htmlspecialchars($o['customer_address']) ?></div>
                            <?php if (!empty($items)): ?>
                                <ul class="pt-1 space-y-0.5 text-[11px] text-stone-600 border-t border-sand/60">
                                    <?php foreach ($items as $it): ?>
                                        <li>• <?= htmlspecialchars($it['title'] ?: ('#' . $it['book_id'])) ?> <strong class="text-ink">×<?= (int)$it['quantity'] ?></strong></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </td>
                        <td class="py-3.5 px-3 whitespace-nowrap space-y-1">
                            <div class="font-bold text-terracotta text-sm"><?= formatVND($o['final_amount']) ?></div>
                            <div class="text-[11px] text-stone-500"><?= $isQrMethod ? 'Chuyển khoản QR' : htmlspecialchars($o['payment_method']) ?></div>
                            <?php if ($o['payment_status'] === 'Thanh toán thiếu'): ?>
                                <div class="text-[10px] font-semibold text-orange-700">Đã nhận: <?= formatVND($oPaid) ?> · Thiếu: <?= formatVND($oRem) ?></div>
                            <?php elseif ($oPaid > 0 && $oOver <= 0): ?>
                                <div class="text-[10px] text-emerald-700">Đã nhận: <?= formatVND($oPaid) ?></div>
                            <?php endif; ?>
                            <?php if ($oOver > 0):
                                $rfM = getRefundStatusMeta($o['refund_status'] ?? 'NONE');
                            ?>
                                <div class="text-[10px] font-semibold <?= ($o['refund_status'] ?? '') === 'DA_HOAN_TIEN' ? 'text-emerald-700' : 'text-rose-700' ?>">
                                    Thừa/Hoàn: <?= formatVND($oOver) ?> (<?= htmlspecialchars($rfM['label']) ?>)
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($o['promo_code'])): ?>
                                <div class="text-[10px] text-forest font-mono-code">Mã: <?= htmlspecialchars($o['promo_code']) ?></div>
                            <?php endif; ?>
                            <?php if ($isQrMethod): ?>
                                <a href="<?= htmlspecialchars(buildPaymentQrUrl($o['order_code'])) ?>" target="_blank" rel="noopener"
                                   class="inline-block text-[11px] text-forest hover:underline font-medium">
                                    <i class="fa-solid fa-qrcode mr-0.5"></i> Xem mã QR
                                </a>
                            <?php endif; ?>
                        </td>
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $meta['bg'] ?>">
                                <span class="w-1.5 h-1.5 rounded-full <?= $meta['dot'] ?>"></span>
                                <?= htmlspecialchars($o['payment_status']) ?>
                            </span>
                            <?php if ($isCancelPending): ?>
                                <div class="mt-2 p-2.5 rounded-lg bg-purple-50 border border-purple-200 text-[11px] text-purple-900 space-y-0.5 whitespace-normal max-w-[220px]">
                                    <div><strong>Trước đó:</strong> <?= htmlspecialchars($o['prev_payment_status'] ?: resolveOrderStatusBeforeCancel($o)) ?></div>
                                    <?php if (!empty($o['cancel_requested_at'])): ?>
                                        <div><strong>Gửi lúc:</strong> <?= htmlspecialchars(date('d/m/Y H:i', strtotime($o['cancel_requested_at']))) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($o['cancel_reason'])): ?>
                                        <div><strong>Lý do:</strong> <?= htmlspecialchars($o['cancel_reason']) ?></div>
                                    <?php endif; ?>
                                    <?php if ($hasPaidBefore): ?>
                                        <div class="text-rose-700 font-semibold pt-0.5">⚠ Đã chuyển tiền — duyệt hủy sẽ tự tạo khoản chờ hoàn tiền.</div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="py-3.5 px-3 whitespace-nowrap">
                            <?php if ($isTerminal): ?>
                                <span class="text-[11px] text-stone-400 italic">Đã chốt trạng thái</span>
                            <?php elseif ($isCancelPending): ?>
                                <div class="flex items-center gap-1.5">
                                    <form method="POST"
                                          onsubmit="return confirm('Duyệt hủy đơn #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?> sẽ hoàn lại tồn kho<?= $hasPaidBefore ? ' và đưa tiền khách đã chuyển vào danh sách Chờ hoàn tiền' : '' ?>. Xác nhận?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="approve_cancel">
                                        <input type="hidden" name="order_id" value="<?= $oid ?>">
                                        <button type="submit" class="bg-rose-600 hover:bg-rose-700 text-white font-semibold px-3 py-1.5 rounded-lg transition">
                                            Duyệt hủy
                                        </button>
                                    </form>
                                    <form method="POST"
                                          onsubmit="return confirm('Từ chối yêu cầu hủy đơn #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?> và khôi phục về trạng thái trước đó?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="reject_cancel">
                                        <input type="hidden" name="order_id" value="<?= $oid ?>">
                                        <button type="submit" class="border border-sand bg-white hover:border-forest text-ink font-semibold px-3 py-1.5 rounded-lg transition">
                                            Từ chối
                                        </button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <form method="POST" class="flex items-center gap-1.5"
                                      onsubmit="if(this.payment_status.value==='Đã hủy') return confirm('Hủy đơn #<?= htmlspecialchars($o['order_code'], ENT_QUOTES) ?> sẽ tự động hoàn lại tồn kho. Xác nhận?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="form_type" value="update_order">
                                    <input type="hidden" name="order_id" value="<?= $oid ?>">
                                    <select name="payment_status" class="bg-paper border border-[#D4CBB9] rounded-lg px-2 py-1.5 text-xs text-ink">
                                        <?php foreach (['Chờ thanh toán QR', 'Thanh toán thiếu', 'Đã thanh toán', 'Thanh toán COD', 'Đang giao', 'Hoàn tất', 'Đã hủy'] as $st): ?>
                                            <option value="<?= $st ?>" <?= ($o['payment_status'] === $st || ($st === 'Chờ thanh toán QR' && $o['payment_status'] === 'Chờ quét VietQR')) ? 'selected' : '' ?>><?= $st ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="bg-forest hover:bg-forest-hover text-white font-semibold px-3 py-1.5 rounded-lg transition">Lưu</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>
