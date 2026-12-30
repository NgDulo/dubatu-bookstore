<?php
// =============================================================================
// File: webhook_payment.php
// Vai trò: Endpoint nhận biến động số dư tự động (Self-Hosted Notification/Email
//          Forwarder, Casso hoặc SePay) để đối soát dòng tiền ngay khi tiền vào.
// Bảo mật: Xác thực khóa bí mật bằng hash_equals() (chống Timing Attack), bỏ qua tiền ra.
// Ánh xạ báo cáo: FR-10, BR-07, NFR-01, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/BankSync.php';

header("Content-Type: application/json; charset=UTF-8");

// Bước 1: Chỉ chấp nhận phương thức POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Chỉ hỗ trợ phương thức POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Bước 2: Xác thực khóa bí mật bằng hash_equals() (chống Timing Attack).
// Hỗ trợ 3 kiểu header: X-Webhook-Secret, secure-token (Casso), Authorization: Apikey (SePay).
$authHeader   = getHttpHeader('Authorization');
$secureToken  = getHttpHeader('secure-token');
$customSecret = getHttpHeader('X-Webhook-Secret');

$providedSecret = '';
if ($customSecret !== '') {
    $providedSecret = $customSecret;
} elseif ($secureToken !== '') {
    $providedSecret = $secureToken;
} elseif ($authHeader !== '') {
    $providedSecret = preg_replace('/^(Apikey|Bearer)\s+/i', '', $authHeader);
}

if ($providedSecret === '' || !hash_equals(WEBHOOK_SECRET, $providedSecret)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sai hoặc thiếu khóa xác thực Webhook.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawBody = file_get_contents("php://input");
$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Dữ liệu JSON không hợp lệ.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Bước 3: Chuẩn hóa dữ liệu JSON về cùng 1 mảng $transactions từ 3 nguồn:
// (1) Self-Hosted Notification / Email Forwarder (raw_message)
// (2) Casso (mảng data[])
// (3) SePay / Bank Open API / JSON đơn lẻ
$transactions = [];

if (!empty($payload['raw_message']) && is_string($payload['raw_message'])) {
    $parsed = BankSync::parseRawBankNotification($payload['raw_message']);
    if ($parsed !== null) {
        if (!empty($payload['gateway_tx_id'])) {
            $parsed['gateway_tx_id'] = trim((string)$payload['gateway_tx_id']);
        }
        $transactions[] = $parsed;
    }
} elseif (isset($payload['data']) && is_array($payload['data'])) {
    foreach ($payload['data'] as $item) {
        if (!is_array($item)) continue;
        $amount = (float)($item['amount'] ?? 0);
        if ($amount <= 0) continue; // Bỏ qua giao dịch tiền ra
        $transactions[] = [
            'gateway_tx_id'    => 'CASSO-' . (string)($item['id'] ?? $item['tid'] ?? ''),
            'gateway_name'     => 'CASSO',
            'transfer_amount'  => $amount,
            'transfer_content' => (string)($item['description'] ?? ''),
            'bank_account'     => (string)($item['bank_sub_acc_id'] ?? PAYMENT_ACCOUNT_NO),
            'transfer_time'    => (string)($item['when'] ?? date('Y-m-d H:i:s')),
            'raw_payload'      => json_encode($item, JSON_UNESCAPED_UNICODE),
        ];
    }
} else {
    $transferType = strtolower((string)($payload['transferType'] ?? 'in'));
    if ($transferType !== 'in') {
        echo json_encode(['success' => true, 'ignored' => true, 'message' => 'Bỏ qua giao dịch tiền ra (out).'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $txIdRaw = $payload['referenceCode'] ?? $payload['id'] ?? $payload['gateway_tx_id'] ?? '';
    $transactions[] = [
        'gateway_tx_id'    => trim((string)$txIdRaw),
        'gateway_name'     => strtoupper(trim((string)($payload['gateway_name'] ?? $payload['gateway'] ?? 'SELF_HOSTED'))),
        'transfer_amount'  => (float)($payload['transferAmount'] ?? $payload['transfer_amount'] ?? $payload['amount'] ?? 0),
        'transfer_content' => (string)($payload['content'] ?? $payload['transfer_content'] ?? $payload['description'] ?? ''),
        'bank_account'     => (string)($payload['accountNumber'] ?? $payload['bank_account'] ?? PAYMENT_ACCOUNT_NO),
        'transfer_time'    => (string)($payload['transactionDate'] ?? $payload['transfer_time'] ?? date('Y-m-d H:i:s')),
        'raw_payload'      => $rawBody,
    ];
}

if (empty($transactions)) {
    echo json_encode(['success' => true, 'processed' => 0, 'message' => 'Không có giao dịch tiền vào nào cần xử lý.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Bước 4: Đưa từng giao dịch tiền vào bộ đối soát lũy đẳng & trả HTTP 200
$results = [];
foreach ($transactions as $tx) {
    $res = reconcileIncomingTransfer($conn, $tx);
    $results[] = $res;
}

$first = $results[0];
if (count($results) === 1 && empty($first['ok'])) {
    http_response_code($first['code'] ?? 400);
    echo json_encode(['success' => false, 'message' => $first['message']], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(200);
echo json_encode([
    'success'   => true,
    'processed' => count($results),
    'results'   => $results,
], JSON_UNESCAPED_UNICODE);
exit;
