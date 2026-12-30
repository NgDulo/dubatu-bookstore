<?php
// =============================================================================
// File: admin/views/reconcile.php
// Vai trò: Giao diện Tab 2 — Đối soát dòng tiền tự động (Push/Pull/Sao kê),
//          kiểm thử Đủ/Thiếu/Thừa, quản lý hoàn tiền thừa & sổ cái payment_transactions.
// Ánh xạ báo cáo: FR-10, BR-07.
// =============================================================================

$scheme          = isHttpsRequest() ? 'https' : 'http';
$hostHdr         = $_SERVER['HTTP_HOST'] ?? 'localhost';
$baseDir         = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$webhookEndpoint = $scheme . '://' . $hostHdr . ($baseDir ? $baseDir : '') . '/webhook_payment.php';
?>
<section class="space-y-5">
    <!-- 5 chỉ số kiểm soát dòng tiền & hoàn tiền thừa -->
    <div class="grid grid-cols-2 lg:grid-cols-5 gap-3.5">
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500">Tổng dòng tiền vào</div>
            <div class="font-serif-editorial text-xl font-bold text-forest mt-1"><?= formatVND($totalCashIn) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500">GD khớp tự động</div>
            <div class="font-serif-editorial text-xl font-bold text-emerald-700 mt-1"><?= number_format($matchedTxCount) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500">Đơn thanh toán thiếu</div>
            <div class="font-serif-editorial text-xl font-bold <?= $partialOrderCount > 0 ? 'text-orange-600' : 'text-ink' ?> mt-1"><?= number_format($partialOrderCount) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4">
            <div class="text-[11px] text-stone-500">Chờ hoàn tiền thừa/hủy (<?= $pendingRefundCnt ?>)</div>
            <div class="font-serif-editorial text-xl font-bold <?= $pendingRefundSum > 0 ? 'text-rose-700' : 'text-ink' ?> mt-1"><?= formatVND($pendingRefundSum) ?></div>
        </div>
        <div class="bg-white border border-sand rounded-xl p-4 col-span-2 lg:col-span-1">
            <div class="text-[11px] text-stone-500">Bất thường / Chờ tiền</div>
            <div class="font-serif-editorial text-xl font-bold text-amber-700 mt-1"><?= number_format($anomalyTxCount) ?> / <?= number_format($pendingQrCount) ?></div>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
        <!-- Cột trái: Cấu hình đồng bộ tự động & Nhập sao kê -->
        <div class="lg:col-span-6 bg-white border border-sand rounded-2xl p-5 space-y-3 text-xs shadow-xs">
            <h2 class="font-serif-editorial text-base font-bold text-ink flex items-center gap-2">
                <i class="fa-solid fa-plug text-forest"></i>
                <span>Kiểm tra tự động tiền về (Push Webhook &amp; Pull Sync)</span>
            </h2>
            <p class="text-stone-600 leading-relaxed">
                Hệ thống tự sinh mã QR chuẩn EMVCo/NAPAS ngay trên máy chủ (<strong>không gửi STK sang bên thứ 3</strong>) và hỗ trợ kiểm tra tiền vào tự động qua <strong>3 kênh</strong>: (1) <strong>Self-Hosted Forwarder</strong> chuyển tiếp thông báo/email ngân hàng chính chủ, (2) <strong>Bank Open API Pull Sync</strong> (<code>bank_sync.php</code>) hoặc nhập sao kê CSV/JSON, và (3) tương thích <strong>SePay / Casso</strong>.
            </p>
            <div class="space-y-2 bg-paper border border-sand rounded-xl p-3.5">
                <div>
                    <span class="text-stone-500 block mb-1">Endpoint Push tự động (POST JSON hoặc raw_message):</span>
                    <div class="flex items-center gap-2">
                        <code class="font-mono-code text-[11px] text-forest break-all flex-1"><?= htmlspecialchars($webhookEndpoint) ?></code>
                        <button type="button" onclick="copyTextValue('<?= htmlspecialchars($webhookEndpoint, ENT_QUOTES) ?>', 'Webhook URL')" class="text-stone-500 hover:text-forest shrink-0">
                            <i class="fa-regular fa-copy"></i>
                        </button>
                    </div>
                </div>
                <div class="pt-2 border-t border-sand/80">
                    <span class="text-stone-500 block mb-1">Header xác thực (Self-Hosted / SePay / Casso):</span>
                    <code class="font-mono-code text-[11px] text-ink">X-Webhook-Secret: <?= htmlspecialchars(WEBHOOK_SECRET) ?></code>
                </div>
            </div>

            <form method="POST" class="pt-2 border-t border-sand space-y-2.5">
                <?= csrfField() ?>
                <input type="hidden" name="form_type" value="import_statement">
                <label class="block text-stone-700 font-semibold">Đối soát hàng loạt từ Sao kê CSV/JSON hoặc Tin nhắn biến động ngân hàng:</label>
                <textarea name="statement_text" rows="3"
                          placeholder="VD tin nhắn: SD TK <?= htmlspecialchars(PAYMENT_ACCOUNT_NO, ENT_QUOTES) ?> +129,600VND ND: THANH TOAN DBT638699&#10;Hoặc CSV: TX001,2026-12-30 18:30:00,100000,THANH TOAN DBT638699"
                          class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code text-[11px]"></textarea>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="bg-ink hover:bg-stone-800 text-white font-semibold px-4 py-2 rounded-lg transition">
                        <i class="fa-solid fa-file-import mr-1"></i> Đối soát sao kê / tin nhắn
                    </button>
                    <?php if (BANK_SYNC_API_URL !== ''): ?>
                        <button type="submit" onclick="this.form.form_type.value='pull_bank_sync'"
                                class="border border-forest text-forest hover:bg-forest-soft font-semibold px-3.5 py-2 rounded-lg transition">
                            <i class="fa-solid fa-arrows-rotate mr-1"></i> Pull Sync Bank Open API
                        </button>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- Cột phải: Kiểm thử nhanh 3 kịch bản (Đủ / Thiếu / Thừa) -->
        <div class="lg:col-span-6 bg-white border border-sand rounded-2xl p-5 space-y-3 text-xs shadow-xs">
            <h2 class="font-serif-editorial text-base font-bold text-ink flex items-center gap-2">
                <i class="fa-solid fa-flask text-terracotta"></i>
                <span>Kiểm thử đối soát tự động (Đủ tiền · Chuyển thiếu · Chuyển bù · Chuyển thừa)</span>
            </h2>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <input type="hidden" name="form_type" value="simulate_webhook">
                <?php if (!empty($pendingQrOrders)): ?>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Chọn nhanh đơn đang chờ / thanh toán thiếu:</label>
                        <select id="simOrderSelect" onchange="fillSimOrder(this, 'exact')" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                            <option value="">-- Chọn đơn để tự điền số tiền còn cần thu &amp; nội dung --</option>
                            <?php foreach ($pendingQrOrders as $po):
                                $rem = max(0, (int)round((float)$po['final_amount'] - (float)($po['paid_amount'] ?? 0)));
                            ?>
                                <option value="<?= htmlspecialchars($po['order_code']) ?>" data-remaining="<?= $rem ?>" data-final="<?= (int)round($po['final_amount']) ?>">
                                    #<?= htmlspecialchars($po['order_code']) ?> — <?= htmlspecialchars($po['customer_name']) ?> (<?= $po['payment_status'] === 'Thanh toán thiếu' ? ('Thiếu ' . formatVND($rem) . ' / ' . formatVND($po['final_amount'])) : formatVND($po['final_amount']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="flex flex-wrap gap-1.5 mt-2">
                            <button type="button" onclick="fillSimPreset('exact')" class="px-2.5 py-1 rounded-md bg-emerald-50 border border-emerald-200 text-emerald-800 font-semibold hover:bg-emerald-100">Đủ 100%</button>
                            <button type="button" onclick="fillSimPreset('under')" class="px-2.5 py-1 rounded-md bg-orange-50 border border-orange-200 text-orange-800 font-semibold hover:bg-orange-100">Chuyển thiếu (50%)</button>
                            <button type="button" onclick="fillSimPreset('over')" class="px-2.5 py-1 rounded-md bg-sky-50 border border-sky-200 text-sky-800 font-semibold hover:bg-sky-100">Chuyển thừa (+20.000đ)</button>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Mã GD ngân hàng (duy nhất)</label>
                        <input type="text" name="gateway_tx_id" id="simTxId" placeholder="Để trống tự sinh mã TX..." class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                    </div>
                    <div>
                        <label class="block text-stone-700 font-semibold mb-1">Số tiền chuyển vào (VNĐ) *</label>
                        <input type="number" name="transfer_amount" id="simAmount" required min="1000" placeholder="VD: 150000" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink">
                    </div>
                </div>
                <div>
                    <label class="block text-stone-700 font-semibold mb-1">Nội dung chuyển khoản *</label>
                    <input type="text" name="transfer_content" id="simContent" required placeholder="VD: THANH TOAN DBT482915" class="w-full bg-paper border border-[#D4CBB9] rounded-lg px-3 py-2 text-ink font-mono-code">
                </div>
                <button type="submit" class="w-full bg-forest hover:bg-forest-hover text-white font-semibold py-2.5 rounded-lg transition">
                    Gửi giao dịch vào bộ đối soát tự động
                </button>
            </form>
        </div>
    </div>

    <!-- Bảng quản lý hoàn tiền thừa / tiền đã chuyển của đơn hủy -->
    <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
        <div>
            <h2 class="font-serif-editorial text-lg font-bold text-ink">Quản lý hoàn tiền thừa &amp; tiền đơn đã hủy (<?= count($refundOrders) ?>)</h2>
            <p class="text-xs text-stone-500">Khi khách chuyển thừa (hoặc hủy đơn đã chuyển thiếu 1 phần), hệ thống tự động đưa vào danh sách theo dõi hoàn trả minh bạch.</p>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                    <tr>
                        <th class="py-2.5 px-3 font-semibold">Mã đơn / Khách hàng</th>
                        <th class="py-2.5 px-3 font-semibold">Giá trị đơn</th>
                        <th class="py-2.5 px-3 font-semibold">Đã nhận lũy kế</th>
                        <th class="py-2.5 px-3 font-semibold">Cần hoàn lại</th>
                        <th class="py-2.5 px-3 font-semibold">Trạng thái hoàn</th>
                        <th class="py-2.5 px-3 font-semibold">Thao tác xác nhận hoàn tiền</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sand/80">
                    <?php if (empty($refundOrders)): ?>
                        <tr><td colspan="6" class="py-6 text-center text-stone-500">Hiện chưa có đơn hàng nào chuyển thừa hoặc cần hoàn tiền.</td></tr>
                    <?php else: foreach ($refundOrders as $ro):
                        $rfm = getRefundStatusMeta($ro['refund_status'] ?? 'NONE');
                    ?>
                        <tr class="hover:bg-paper/70 align-middle">
                            <td class="py-3 px-3">
                                <div class="font-mono-code font-bold text-ink">#<?= htmlspecialchars($ro['order_code']) ?> <span class="text-[10px] font-sans font-normal text-stone-500">(<?= htmlspecialchars($ro['payment_status']) ?>)</span></div>
                                <div class="text-[11px] text-stone-500"><?= htmlspecialchars($ro['customer_name']) ?> · <?= htmlspecialchars($ro['customer_phone']) ?></div>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap"><?= formatVND($ro['final_amount']) ?></td>
                            <td class="py-3 px-3 whitespace-nowrap font-semibold text-forest"><?= formatVND($ro['paid_amount']) ?></td>
                            <td class="py-3 px-3 whitespace-nowrap font-bold text-rose-700 text-sm"><?= formatVND($ro['overpaid_amount']) ?></td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $rfm['bg'] ?>">
                                    <?= htmlspecialchars($rfm['label']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-3">
                                <?php if (($ro['refund_status'] ?? '') === 'CHO_HOAN_TIEN'): ?>
                                    <form method="POST" class="flex items-center gap-1.5">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="confirm_refund">
                                        <input type="hidden" name="order_id" value="<?= (int)$ro['order_id'] ?>">
                                        <input type="text" name="refund_note" placeholder="Mã GD hoàn / ghi chú..." class="w-44 bg-paper border border-[#D4CBB9] rounded px-2 py-1 text-[11px]">
                                        <button type="submit" class="bg-forest hover:bg-forest-hover text-white px-3 py-1 rounded font-semibold text-[11px] shrink-0">Xác nhận đã hoàn</button>
                                    </form>
                                <?php else: ?>
                                    <div class="text-[11px] text-emerald-700 font-medium"><?= htmlspecialchars($ro['refund_note'] ?: 'Đã hoàn tất hoàn tiền') ?></div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Sổ cái giao dịch dòng tiền (payment_transactions) -->
    <div class="bg-white border border-sand rounded-2xl p-5 sm:p-6 space-y-4 shadow-xs">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 class="font-serif-editorial text-lg font-bold text-ink">Nhật ký biến động tài khoản &amp; kết quả đối soát</h2>
            <form method="GET" class="flex items-center gap-2 text-xs">
                <input type="hidden" name="tab" value="reconcile">
                <select name="tx_status" class="bg-paper border border-[#D4CBB9] rounded-lg px-3 py-1.5 text-ink">
                    <option value="">Tất cả kết quả</option>
                    <option value="KHOP_THANH_TOAN" <?= $txFilterStatus === 'KHOP_THANH_TOAN' ? 'selected' : '' ?>>Khớp đủ tiền</option>
                    <option value="DU_TIEN" <?= $txFilterStatus === 'DU_TIEN' ? 'selected' : '' ?>>Chuyển thừa (Chờ hoàn)</option>
                    <option value="THIEU_TIEN" <?= $txFilterStatus === 'THIEU_TIEN' ? 'selected' : '' ?>>Chuyển thiếu (Chờ bù)</option>
                    <option value="KHONG_KHOP_MA" <?= $txFilterStatus === 'KHONG_KHOP_MA' ? 'selected' : '' ?>>Không khớp mã đơn</option>
                    <option value="DA_THANH_TOAN_TRUOC" <?= $txFilterStatus === 'DA_THANH_TOAN_TRUOC' ? 'selected' : '' ?>>Chuyển thêm đơn đã TT</option>
                    <option value="CHUYEN_SAU_HUY" <?= $txFilterStatus === 'CHUYEN_SAU_HUY' ? 'selected' : '' ?>>Chuyển vào đơn đã hủy</option>
                    <option value="CHUYEN_KHI_CHO_HUY" <?= $txFilterStatus === 'CHUYEN_KHI_CHO_HUY' ? 'selected' : '' ?>>Chuyển khi chờ duyệt hủy</option>
                </select>
                <button type="submit" class="bg-forest text-white font-semibold px-3.5 py-1.5 rounded-lg">Lọc</button>
            </form>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-xs text-left border-collapse">
                <thead class="bg-linen/80 text-stone-600 border-y border-sand">
                    <tr>
                        <th class="py-3 px-3 font-semibold">Mã GD / Nguồn</th>
                        <th class="py-3 px-3 font-semibold">Số tiền vào</th>
                        <th class="py-3 px-3 font-semibold">Nội dung CK &amp; Ghi chú đối soát</th>
                        <th class="py-3 px-3 font-semibold">Mã đơn</th>
                        <th class="py-3 px-3 font-semibold">Trạng thái</th>
                        <th class="py-3 px-3 font-semibold">Xử lý</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-sand/80">
                    <?php if (empty($paymentTxs)): ?>
                        <tr><td colspan="6" class="py-10 text-center text-stone-500">Chưa có giao dịch chuyển khoản nào được ghi nhận.</td></tr>
                    <?php else: foreach ($paymentTxs as $pt):
                        $rm          = getReconcileStatusMeta($pt['match_status']);
                        $needsManual = ($pt['match_status'] === 'KHONG_KHOP_MA');
                    ?>
                        <tr class="hover:bg-paper/70 align-top">
                            <td class="py-3 px-3 whitespace-nowrap">
                                <div class="font-mono-code font-semibold text-ink"><?= htmlspecialchars($pt['gateway_tx_id']) ?></div>
                                <div class="text-[11px] text-stone-400"><?= htmlspecialchars($pt['gateway_name']) ?> · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($pt['transfer_time']))) ?></div>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap font-bold text-forest text-sm">
                                +<?= formatVND($pt['transfer_amount']) ?>
                            </td>
                            <td class="py-3 px-3 min-w-[240px] space-y-1">
                                <div class="font-mono-code text-ink"><?= htmlspecialchars($pt['transfer_content']) ?></div>
                                <div class="text-[11px] text-stone-500"><?= htmlspecialchars($pt['note']) ?></div>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap font-mono-code font-semibold text-ink">
                                <?= $pt['extracted_order_code'] ? ('#' . htmlspecialchars($pt['extracted_order_code'])) : '—' ?>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <span class="px-2.5 py-1 rounded-full border text-[11px] font-semibold <?= $rm['bg'] ?>">
                                    <?= htmlspecialchars($rm['label']) ?>
                                </span>
                            </td>
                            <td class="py-3 px-3 whitespace-nowrap">
                                <?php if ($needsManual): ?>
                                    <form method="POST" class="flex items-center gap-1.5">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="form_type" value="manual_reconcile_tx">
                                        <input type="hidden" name="tx_id" value="<?= (int)$pt['tx_id'] ?>">
                                        <input type="text" name="target_order_code" value="<?= htmlspecialchars($pt['extracted_order_code'] ?? '') ?>" placeholder="DBTxxxxxx" required class="w-24 bg-paper border border-[#D4CBB9] rounded px-2 py-1 font-mono-code text-[11px] uppercase">
                                        <button type="submit" class="bg-forest text-white px-2.5 py-1 rounded font-semibold text-[11px]">Khớp đơn</button>
                                    </form>
                                <?php elseif ($pt['match_status'] === 'THIEU_TIEN'): ?>
                                    <span class="text-[11px] text-orange-700 font-medium">Chờ khách bù / hủy</span>
                                <?php else: ?>
                                    <span class="text-[11px] text-stone-400">Đã ghi nhận</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</section>

<script>
    function fillSimOrder(sel, mode) {
        const opt = sel.options[sel.selectedIndex];
        if (!opt || !opt.value) return;
        const rem = parseInt(opt.dataset.remaining || opt.dataset.final || '0', 10);
        let amt = rem;
        if (mode === 'under') amt = Math.max(1000, Math.round(rem / 2 / 1000) * 1000);
        else if (mode === 'over') amt = rem + 20000;
        document.getElementById('simAmount').value = amt || '';
        document.getElementById('simContent').value = 'THANH TOAN ' + opt.value;
    }
    function fillSimPreset(mode) {
        const sel = document.getElementById('simOrderSelect');
        if (!sel || !sel.value) {
            showAdminToast('Vui lòng chọn một đơn hàng ở danh sách trên trước.', true);
            return;
        }
        fillSimOrder(sel, mode);
    }
</script>
