<?php
// File: webhook_payment.php — Endpoint nhận Webhook biến động số dư ngân hàng (SePay / Casso) để đối soát dòng tiền tự động
require_once __DIR__ . '/config/db.php';

header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Chỉ hỗ trợ phương thức POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

function getWebhookHeader($name) {
    $target = strtolower($name);
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strtolower($k) === $target) return trim($v);
        }
    }
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$key]) ? trim($_SERVER[$key]) : '';
}

// Xác thực khóa bí mật Webhook từ SePay ("Authorization: Apikey <key>"), Casso ("secure-token"), hoặc "X-Webhook-Secret"
$authHeader   = getWebhookHeader('Authorization');
$secureToken  = getWebhookHeader('secure-token');
$customSecret = getWebhookHeader('X-Webhook-Secret');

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

// Chuẩn hóa danh sách giao dịch từ nhiều định dạng Webhook (SePay đơn lẻ hoặc Casso dạng mảng data[])
$transactions = [];
if (isset($payload['data']) && is_array($payload['data'])) {
    // Định dạng Casso: { "error": 0, "data": [ { "id": ..., "description": ..., "amount": ..., "when": ..., "bank_sub_acc_id": ... } ] }
    foreach ($payload['data'] as $item) {
        if (!is_array($item)) continue;
        $amount = (float)($item['amount'] ?? 0);
        if ($amount <= 0) continue; // Bỏ qua giao dịch tiền ra
        $transactions[] = [
            'gateway_tx_id'    => 'CASSO-' . (string)($item['id'] ?? $item['tid'] ?? ''),
            'gateway_name'     => 'CASSO',
            'transfer_amount'  => $amount,
            'transfer_content' => (string)($item['description'] ?? ''),
            'bank_account'     => (string)($item['bank_sub_acc_id'] ?? VIETQR_ACCOUNT_NO),
            'transfer_time'    => (string)($item['when'] ?? date('Y-m-d H:i:s')),
            'raw_payload'      => json_encode($item, JSON_UNESCAPED_UNICODE),
        ];
    }
} else {
    // Định dạng SePay hoặc JSON chuẩn: { "id", "gateway", "transactionDate", "accountNumber", "content", "transferType", "transferAmount" }
    $transferType = strtolower((string)($payload['transferType'] ?? 'in'));
    if ($transferType !== 'in') {
        echo json_encode(['success' => true, 'ignored' => true, 'message' => 'Bỏ qua giao dịch tiền ra (out).'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $txIdRaw = $payload['referenceCode'] ?? $payload['id'] ?? $payload['gateway_tx_id'] ?? '';
    $transactions[] = [
        'gateway_tx_id'    => trim((string)$txIdRaw),
        'gateway_name'     => strtoupper(trim((string)($payload['gateway_name'] ?? $payload['gateway'] ?? 'SEPAY'))),
        'transfer_amount'  => (float)($payload['transferAmount'] ?? $payload['transfer_amount'] ?? $payload['amount'] ?? 0),
        'transfer_content' => (string)($payload['content'] ?? $payload['transfer_content'] ?? $payload['description'] ?? ''),
        'bank_account'     => (string)($payload['accountNumber'] ?? $payload['bank_account'] ?? VIETQR_ACCOUNT_NO),
        'transfer_time'    => (string)($payload['transactionDate'] ?? $payload['transfer_time'] ?? date('Y-m-d H:i:s')),
        'raw_payload'      => $rawBody,
    ];
}

if (empty($transactions)) {
    echo json_encode(['success' => true, 'processed' => 0, 'message' => 'Không có giao dịch tiền vào nào cần xử lý.'], JSON_UNESCAPED_UNICODE);
    exit;
}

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
?>
