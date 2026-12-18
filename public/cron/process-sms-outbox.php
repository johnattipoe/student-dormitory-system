<?php

if (strtolower((string) ($_SERVER['HTTP_X_APPENGINE_CRON'] ?? '')) !== 'true') {
    http_response_code(403);
    exit('Forbidden');
}

define('SKIP_REMOTE_SETTINGS', true);
require dirname(__DIR__) . '/bootstrap.php';

set_time_limit(55);
header('Content-Type: application/json; charset=utf-8');

try {
    $result = (new \App\Services\SmsOutboxService())->processNext();
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (\Throwable $e) {
    error_log('SMS outbox worker failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'SMS outbox processing failed.']);
}
