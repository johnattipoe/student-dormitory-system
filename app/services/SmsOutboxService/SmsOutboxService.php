<?php

namespace App\Services;

class SmsOutboxService
{
    private const COLLECTION = 'sms_outbox';

    private FirebaseService $firebase;

    public function __construct()
    {
        $this->firebase = FirebaseService::getInstance();
    }

    public function enqueue(string $idempotencyKey, string $recipient, string $message, string $exeatId, string $event): array
    {
        $idempotencyKey = trim($idempotencyKey);
        $recipient = trim($recipient);
        $message = trim($message);

        if ($idempotencyKey === '' || $exeatId === '' || $recipient === '' || $message === '') {
            return ['success' => false, 'message' => 'SMS notification details are incomplete.'];
        }

        if (!BmsSmsService::isAvailable()) {
            return ['success' => false, 'message' => 'BMS Africa SMS is disabled or not configured.'];
        }

        $maxLength = max(1, (int) (function_exists('app_config') ? (app_config()['sms_max_length'] ?? 160) : 160));
        if (mb_strlen($message) > $maxLength) {
            return ['success' => false, 'message' => 'SMS message must be ' . $maxLength . ' characters or fewer.'];
        }

        $outboxId = hash('sha256', $idempotencyKey);
        $created = $this->firebase->createDocumentIfAbsent(self::COLLECTION, $outboxId, [
            'status' => 'pending',
            'attempts' => 0,
            'recipient' => $recipient,
            'message' => $message,
            'exeatId' => $exeatId,
            'event' => $event,
            'lastError' => '',
            'campaignId' => '',
        ]);

        $phoneSuffix = substr(preg_replace('/\D+/', '', $recipient), -4);
        $this->logEvent(sprintf(
            '[OUTBOX-ENQUEUE] exeat=%s event=%s phone_ending=%s status=%s',
            $exeatId,
            $event,
            $phoneSuffix !== '' ? $phoneSuffix : 'NONE',
            $created ? 'queued' : 'duplicate_skipped'
        ));

        return [
            'success' => true,
            'id' => $outboxId,
            'already_queued' => !$created,
            'message' => $created
                ? 'SMS notification queued for delivery.'
                : 'SMS notification is already queued or processed.',
        ];
    }

    public static function shouldDispatchInline(): bool
    {
        $config = require APP_ROOT . '/app/config/sms/sms.php';

        return ($config['outbox_mode'] ?? 'inline') !== 'worker';
    }

    public function enqueueAndDispatch(string $idempotencyKey, string $recipient, string $message, string $exeatId, string $event): array
    {
        $queueResult = $this->enqueue($idempotencyKey, $recipient, $message, $exeatId, $event);
        if (empty($queueResult['success'])) {
            return $queueResult + ['queued' => false, 'dispatched' => false, 'status' => 'not_queued'];
        }

        if (!self::shouldDispatchInline()) {
            return $queueResult + ['queued' => true, 'dispatched' => false, 'status' => 'pending'];
        }

        if (!empty($queueResult['already_queued'])) {
            return $queueResult + ['queued' => true, 'dispatched' => false, 'status' => 'already_queued'];
        }

        $dispatchResult = $this->processJobById((string) ($queueResult['id'] ?? ''));

        return [
            'success' => !empty($dispatchResult['success']),
            'queued' => true,
            'dispatched' => !empty($dispatchResult['processed']),
            'already_queued' => false,
            'status' => (string) ($dispatchResult['status'] ?? 'pending'),
            'id' => (string) ($queueResult['id'] ?? ''),
            'message' => (string) ($dispatchResult['message'] ?? $queueResult['message']),
        ];
    }

    /**
     * Format a consistent user-facing flash payload for enqueueAndDispatch() results.
     *
     * @return array{type:string,message:string}
     */
    public static function formatOutcomeFlash(array $dispatchResult, string $baseSuccessMessage, string $recordNoun = 'record'): array
    {
        $base = rtrim(trim($baseSuccessMessage), '.');
        if (!empty($dispatchResult['success'])) {
            if (!empty($dispatchResult['dispatched'])) {
                return [
                    'type' => 'info',
                    'message' => $base . '. Parent SMS request was accepted by BMS Africa; handset delivery is not confirmed.',
                ];
            }

            return [
                'type' => 'info',
                'message' => $base . '. Parent SMS notification is queued; delivery is not confirmed yet.',
            ];
        }

        $detail = trim((string) ($dispatchResult['message'] ?? 'Unknown SMS error.'));
        $verb = !empty($dispatchResult['queued']) ? 'confirmed' : 'queued';

        return [
            'type' => 'warning',
            'message' => $base . ', but the parent SMS could not be ' . $verb . ': ' . $detail . ' Do not submit again; the ' . $recordNoun . ' already exists.',
        ];
    }

    public function pendingJobs(int $limit = 10): array
    {
        return $this->firebase->getCollection(
            self::COLLECTION,
            [['status', '=', 'pending']],
            max(1, min(50, $limit)),
            0,
            true
        );
    }

    public function processPendingBatch(int $maxItems = 5): array
    {
        $maxItems = max(1, min(20, $maxItems));
        $processed = 0;
        $accepted = 0;
        $failed = 0;
        $lastMessage = '';

        for ($i = 0; $i < $maxItems; $i++) {
            $result = $this->processNext();
            if (empty($result['processed'])) {
                break;
            }
            $processed++;
            if (!empty($result['success'])) {
                $accepted++;
            } else {
                $failed++;
                $lastMessage = (string) ($result['message'] ?? '');
            }
        }

        return [
            'success' => $failed === 0,
            'processed' => $processed,
            'accepted' => $accepted,
            'failed' => $failed,
            'message' => $lastMessage,
        ];
    }

    public function processJobById(string $jobId): array
    {
        $jobId = trim($jobId);
        if ($jobId === '') {
            return ['success' => false, 'processed' => false, 'status' => 'invalid', 'message' => 'Missing SMS outbox ID.'];
        }

        $job = $this->firebase->getDocument(self::COLLECTION, $jobId);
        if (!$job) {
            return ['success' => false, 'processed' => false, 'status' => 'missing', 'message' => 'Queued SMS notification was not found.'];
        }

        if (($job['status'] ?? '') !== 'pending') {
            return [
                'success' => ($job['status'] ?? '') === 'accepted',
                'processed' => false,
                'status' => (string) ($job['status'] ?? ''),
                'message' => (string) ($job['lastError'] ?? 'SMS notification was already processed.'),
            ];
        }

        return $this->executeJob($job);
    }

    public function processNext(): array
    {
        $pending = $this->firebase->getCollection(
            self::COLLECTION,
            [['status', '=', 'pending']],
            1,
            0,
            false
        );
        if ($pending === []) {
            return ['success' => true, 'processed' => false, 'message' => 'No SMS notifications are pending.'];
        }

        return $this->executeJob($pending[0]);
    }

    private function executeJob(array $job): array
    {
        $jobId = (string) ($job['id'] ?? '');
        if ($jobId === '') {
            throw new \RuntimeException('Pending SMS notification has no document ID.');
        }

        $lockToken = bin2hex(random_bytes(16));
        if (!$this->firebase->claimDocumentLease(self::COLLECTION, $jobId, $lockToken, 1800)) {
            return ['success' => true, 'processed' => false, 'message' => 'SMS notification is already being processed.'];
        }

        try {
            $result = (new BmsSmsService())->send(
                (string) ($job['recipient'] ?? ''),
                (string) ($job['message'] ?? '')
            );
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => 'SMS delivery failed: ' . $e->getMessage()];
        }

        $uploadedBytes = (float) ($result['uploaded_bytes'] ?? 0);
        $status = !empty($result['success'])
            ? 'accepted'
            : ($uploadedBytes > 0 ? 'unknown' : 'failed');
        $providerResponse = $result['provider_response'] ?? null;
        $providerCode = is_array($providerResponse) && is_scalar($providerResponse['code'] ?? null)
            ? (string) $providerResponse['code']
            : '';
        $campaignId = (string) ($result['campaign_id'] ?? '');
        $lastError = !empty($result['success']) ? '' : (string) ($result['message'] ?? 'SMS delivery failed.');

        $released = $this->firebase->releaseDocumentLease(self::COLLECTION, $jobId, $lockToken, [
            'status' => $status,
            'attempts' => (int) ($job['attempts'] ?? 0) + 1,
            'lastError' => $lastError,
            'httpCode' => (int) ($result['http_code'] ?? 0),
            'providerCode' => $providerCode,
            'campaignId' => $campaignId,
            'processedAt' => date(DATE_ATOM),
        ]);
        if (!$released) {
            throw new \RuntimeException('Unable to finalize the SMS notification lease.');
        }

        $exeatId = (string) ($job['exeatId'] ?? '');
        $phoneSuffix = substr(preg_replace('/\D+/', '', (string) ($job['recipient'] ?? '')), -4);
        $this->logEvent(sprintf(
            '[OUTBOX-PROCESS] job=%s exeat=%s event=%s phone_ending=%s status=%s http=%d provider_code=%s campaign=%s error=%s',
            $jobId,
            $exeatId !== '' ? $exeatId : 'NONE',
            (string) ($job['event'] ?? ''),
            $phoneSuffix !== '' ? $phoneSuffix : 'NONE',
            $status,
            (int) ($result['http_code'] ?? 0),
            $providerCode !== '' ? $providerCode : 'NONE',
            $campaignId !== '' ? $campaignId : 'NONE',
            $lastError !== '' ? $lastError : 'NONE'
        ));

        if ($exeatId !== '') {
            try {
                $this->firebase->updateDocument('exeats', $exeatId, [
                    'smsNotificationStatus' => $status,
                    'smsNotificationNote' => $lastError,
                    'smsCampaignId' => $campaignId,
                    'smsNotificationUpdatedAt' => date(DATE_ATOM),
                ]);
            } catch (\Throwable $e) {
                error_log('Unable to update exeat SMS status for record ' . $exeatId . ': ' . $e->getMessage());
            }
        }

        return [
            'success' => !empty($result['success']),
            'processed' => true,
            'status' => $status,
            'message' => $lastError !== '' ? $lastError : 'SMS request accepted by BMS Africa.',
        ];
    }

    private function logEvent(string $message): void
    {
        if (!defined('APP_ROOT')) {
            return;
        }

        $logDir = APP_ROOT . '/storage/logs';
        if (!is_dir($logDir)) {
            return;
        }

        $logFile = $logDir . '/sms-exeat-' . date('Y-m-d') . '.log';
        @file_put_contents($logFile, '[' . date('H:i:s') . '] ' . $message . "\n", FILE_APPEND);
    }
}
