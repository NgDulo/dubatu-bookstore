<?php
// File: lib/BankSync.php
// Bộ xử lý kiểm tra tiền về tự động không phụ thuộc bên thứ 3:
// 1. Phân tích thông báo biến động số dư (App Notification / Email ngân hàng tự chuyển tiếp)
// 2. Nhập & đối soát hàng loạt sao kê CSV / JSON từ ngân hàng
// 3. Đồng bộ tự động (Pull Sync) từ Bank Open API chính chủ (BANK_SYNC_API_URL)

class BankSync
{
    /**
     * Bóc tách số tiền tiền vào (+XXX VND) từ tin nhắn/email thông báo biến động số dư ngân hàng.
     * Bỏ qua giao dịch trừ tiền (-XXX VND).
     */
    public static function parseRawBankNotification(string $rawText): ?array
    {
        $text = trim($rawText);
        if ($text === '') {
            return null;
        }
        // Bỏ qua thông báo trừ tiền (VD: "-50,000VND", "GD: -120.000")
        if (preg_match('/(?<!\w)-\s*[\d.,]+\s*(VND|VNĐ|Đ|D)\b/iu', $text) && !preg_match('/\+\s*[\d.,]+\s*(VND|VNĐ|Đ|D)\b/iu', $text)) {
            return null;
        }
        // Bắt số tiền cộng vào dạng "+129,600VND" hoặc "+129.600 VND" hoặc "+ 129600"
        $amount = 0.0;
        if (preg_match('/\+\s*([\d.,]+)\s*(?:VND|VNĐ|Đ|D)?\b/iu', $text, $m)) {
            $digits = preg_replace('/[^\d]/', '', $m[1]);
            $amount = (float)$digits;
        }
        if ($amount <= 0) {
            return null;
        }
        $txId = 'NOTIFY-' . strtoupper(substr(hash('sha256', $text), 0, 16));
        return [
            'gateway_tx_id'    => $txId,
            'gateway_name'     => 'SELF_NOTIFY',
            'transfer_amount'  => $amount,
            'transfer_content' => $text,
            'bank_account'     => defined('PAYMENT_ACCOUNT_NO') ? PAYMENT_ACCOUNT_NO : '',
            'transfer_time'    => date('Y-m-d H:i:s'),
            'raw_payload'      => $text,
        ];
    }

    /**
     * Chuẩn hóa danh sách giao dịch từ JSON hoặc CSV sao kê ngân hàng.
     * Định dạng CSV: gateway_tx_id,transfer_time,transfer_amount,transfer_content
     */
    public static function parseStatementData(string $rawInput, string $sourceName = 'BANK_STATEMENT'): array
    {
        $trimmed = trim($rawInput);
        if ($trimmed === '') {
            return [];
        }

        // Thử parse JSON trước
        if ($trimmed[0] === '[' || $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $rows = [];
                if (isset($decoded['data']) && is_array($decoded['data'])) {
                    $rows = $decoded['data'];
                } elseif (isset($decoded['transactions']) && is_array($decoded['transactions'])) {
                    $rows = $decoded['transactions'];
                } elseif (empty($decoded) || array_keys($decoded) === range(0, count($decoded) - 1)) {
                    $rows = $decoded;
                } else {
                    $rows = [$decoded];
                }
                return self::normalizeTransactionList($rows, $sourceName);
            }
        }

        // Parse CSV (mỗi dòng: ma_gd,thoi_gian,so_tien,noi_dung)
        $lines = preg_split('/\r\n|\r|\n/', $trimmed);
        $txs = [];
        foreach ($lines as $idx => $line) {
            $line = trim($line);
            if ($line === '') continue;
            $cols = str_getcsv($line);
            if (count($cols) < 3) continue;

            // Bỏ qua dòng tiêu đề CSV nếu cột số tiền không phải số
            $firstColLower = strtolower(trim($cols[0]));
            if ($idx === 0 && (str_contains($firstColLower, 'tx') || str_contains($firstColLower, 'ma_gd') || str_contains($firstColLower, 'id'))) {
                continue;
            }

            if (count($cols) >= 4) {
                $txId    = trim($cols[0]);
                $txTime  = trim($cols[1]);
                $amtRaw  = preg_replace('/[^\d\-]/', '', $cols[2]);
                $content = trim(implode(',', array_slice($cols, 3)));
            } else {
                $txId    = trim($cols[0]);
                $txTime  = date('Y-m-d H:i:s');
                $amtRaw  = preg_replace('/[^\d\-]/', '', $cols[1]);
                $content = trim($cols[2]);
            }

            $amount = (float)$amtRaw;
            if ($txId === '' || $amount <= 0) {
                continue; // Chỉ nhận tiền vào (dương)
            }
            $txs[] = [
                'gateway_tx_id'    => $txId,
                'gateway_name'     => $sourceName,
                'transfer_amount'  => $amount,
                'transfer_content' => $content,
                'bank_account'     => defined('PAYMENT_ACCOUNT_NO') ? PAYMENT_ACCOUNT_NO : '',
                'transfer_time'    => $txTime ?: date('Y-m-d H:i:s'),
                'raw_payload'      => $line,
            ];
        }
        return $txs;
    }

    public static function normalizeTransactionList(array $items, string $defaultSource = 'BANK_API'): array
    {
        $result = [];
        foreach ($items as $item) {
            if (!is_array($item)) continue;
            $type = strtolower((string)($item['transferType'] ?? $item['type'] ?? 'in'));
            if ($type === 'out' || $type === 'debit') continue;

            $amount = (float)($item['transfer_amount'] ?? $item['transferAmount'] ?? $item['amount'] ?? $item['creditAmount'] ?? 0);
            if ($amount <= 0) continue;

            $txId = trim((string)($item['gateway_tx_id'] ?? $item['referenceCode'] ?? $item['refNo'] ?? $item['id'] ?? $item['tid'] ?? ''));
            $content = trim((string)($item['transfer_content'] ?? $item['content'] ?? $item['description'] ?? $item['addDescription'] ?? ''));
            if ($txId === '' && $content !== '') {
                $txId = $defaultSource . '-' . strtoupper(substr(hash('sha256', $amount . '|' . $content . '|' . ($item['transfer_time'] ?? '')), 0, 14));
            }
            if ($txId === '') continue;

            $result[] = [
                'gateway_tx_id'    => $txId,
                'gateway_name'     => strtoupper(trim((string)($item['gateway_name'] ?? $item['gateway'] ?? $defaultSource))),
                'transfer_amount'  => $amount,
                'transfer_content' => $content,
                'bank_account'     => trim((string)($item['bank_account'] ?? $item['accountNumber'] ?? $item['bank_sub_acc_id'] ?? (defined('PAYMENT_ACCOUNT_NO') ? PAYMENT_ACCOUNT_NO : ''))),
                'transfer_time'    => trim((string)($item['transfer_time'] ?? $item['transactionDate'] ?? $item['when'] ?? date('Y-m-d H:i:s'))),
                'raw_payload'      => json_encode($item, JSON_UNESCAPED_UNICODE),
            ];
        }
        return $result;
    }

    /**
     * Đồng bộ tự động (Pull Sync) từ Bank Open API chính chủ qua cURL / stream context.
     */
    public static function pullFromBankApi(PDO $conn, string $apiUrl, string $apiToken = ''): array
    {
        if (trim($apiUrl) === '') {
            return ['ok' => false, 'message' => 'Chưa cấu hình biến môi trường BANK_SYNC_API_URL.'];
        }

        $headers = [
            "Accept: application/json",
            "User-Agent: DUBATU-BankSync/1.0",
        ];
        if ($apiToken !== '') {
            $headers[] = "Authorization: Bearer " . $apiToken;
        }

        $ctx = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'header'  => implode("\r\n", $headers) . "\r\n",
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents($apiUrl, false, $ctx);
        if ($raw === false) {
            return ['ok' => false, 'message' => 'Không kết nối được tới endpoint Bank Open API đã cấu hình.'];
        }

        $txs = self::parseStatementData($raw, 'BANK_OPEN_API');
        return self::reconcileBatch($conn, $txs);
    }

    /**
     * Chạy đối soát hàng loạt danh sách giao dịch và trả về báo cáo thống kê chi tiết.
     */
    public static function reconcileBatch(PDO $conn, array $txs): array
    {
        $summary = [
            'ok'          => true,
            'total'       => count($txs),
            'matched'     => 0,
            'partial'     => 0,
            'overpaid'    => 0,
            'unmatched'   => 0,
            'duplicate'   => 0,
            'other'       => 0,
            'results'     => [],
        ];

        foreach ($txs as $tx) {
            $res = reconcileIncomingTransfer($conn, $tx);
            $summary['results'][] = $res;
            $st = $res['match_status'] ?? '';
            if ($st === 'KHOP_THANH_TOAN') $summary['matched']++;
            elseif ($st === 'THIEU_TIEN') $summary['partial']++;
            elseif ($st === 'DU_TIEN') $summary['overpaid']++;
            elseif ($st === 'KHONG_KHOP_MA') $summary['unmatched']++;
            elseif ($st === 'TRUNG_GIAO_DICH') $summary['duplicate']++;
            else $summary['other']++;
        }
        return $summary;
    }
}
