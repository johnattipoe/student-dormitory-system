<?php

define('SKIP_REMOTE_SETTINGS', true);
require dirname(__DIR__) . '/bootstrap.php';

$isAppEngineCron = strtolower((string) ($_SERVER['HTTP_X_APPENGINE_CRON'] ?? '')) === 'true';
$smsConfig = require APP_ROOT . '/app/config/sms/sms.php';
$configuredToken = trim((string) ($smsConfig['cron_token'] ?? ''));
$bearerHeader = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$providedToken = (string) ($_SERVER['HTTP_X_CRON_TOKEN'] ?? '');
if ($providedToken === '' && stripos($bearerHeader, 'Bearer ') === 0) {
    $providedToken = trim(substr($bearerHeader, 7));
}
$hasValidToken = $configuredToken !== '' && $providedToken !== '' && hash_equals($configuredToken, $providedToken);

if (!$isAppEngineCron && !$hasValidToken) {
    http_response_code(403);
    exit('Forbidden');
}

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
