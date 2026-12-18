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

        return [
            'success' => true,
            'id' => $outboxId,
            'already_queued' => !$created,
            'message' => $created
                ? 'SMS notification queued for delivery.'
                : 'SMS notification is already queued or processed.',
        ];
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

        $job = $pending[0];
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
}
