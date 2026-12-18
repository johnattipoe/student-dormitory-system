<?php

define('SKIP_REMOTE_SETTINGS', true);
require __DIR__ . '/../public/bootstrap.php';

set_time_limit(55);

try {
    $result = (new \App\Services\SmsOutboxService())->processNext();
    echo ($result['message'] ?? 'SMS outbox processed.') . PHP_EOL;
    exit(!empty($result['success']) ? 0 : 1);
} catch (\Throwable $e) {
    error_log('SMS outbox worker failed: ' . $e->getMessage());
    fwrite(STDERR, 'SMS outbox processing failed.' . PHP_EOL);
    exit(1);
}
