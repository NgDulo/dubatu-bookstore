<?php
// =============================================================================
// File: bank_sync.php
// Vai trò: Cron Job / HTTP POST Endpoint thực hiện Pull Sync sao kê từ Bank Open API
//          chính chủ (yêu cầu X-Webhook-Secret khi gọi qua HTTP).
// Ánh xạ báo cáo: FR-10, BR-07, NFR-02.
// =============================================================================
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/lib/BankSync.php';

$isCli = (PHP_SAPI === 'cli');

if (!$isCli) {
    header("Content-Type: application/json; charset=UTF-8");
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Chỉ hỗ trợ CLI hoặc HTTP POST.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $secret = $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? '';
    if ($secret === '' || !hash_equals(WEBHOOK_SECRET, trim($secret))) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'message' => 'Thiếu hoặc sai X-Webhook-Secret.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$result = BankSync::pullFromBankApi($conn, BANK_SYNC_API_URL, BANK_SYNC_API_TOKEN);

if ($isCli) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(!empty($result['ok']) ? 0 : 1);
}

http_response_code(!empty($result['ok']) ? 200 : 400);
echo json_encode($result, JSON_UNESCAPED_UNICODE);
exit;
