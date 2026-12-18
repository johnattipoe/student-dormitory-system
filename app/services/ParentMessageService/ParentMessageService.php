<?php

namespace App\Services;

class ParentMessageService
{
    public function all(int $limit = 150): array
    {
        try {
            return FirebaseService::getInstance()->getCollection(\COL_PARENT_MESSAGES, [], $limit);
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function forStudentIds(array $studentIds, int $limit = 150): array
    {
        $studentIds = array_values(array_unique(array_filter(array_map(
            static fn($studentId): string => trim((string) $studentId),
            $studentIds
        ))));
        if ($studentIds === []) {
            return [];
        }

        $limit = max(1, min(150, $limit));
        $messagesById = [];
        foreach (array_chunk($studentIds, 30) as $studentIdBatch) {
            $remainingLimit = $limit - count($messagesById);
            if ($remainingLimit <= 0) {
                break;
            }

            foreach (FirebaseService::getInstance()->getCollection(
                \COL_PARENT_MESSAGES,
                [['studentId', 'in', $studentIdBatch]],
                $remainingLimit,
                0,
                false,
                [['createdAt', 'DESC']]
            ) as $message) {
                $id = (string) ($message['id'] ?? '');
                if ($id !== '') {
                    $messagesById[$id] = $message;
                }
            }
        }

        $messages = array_values($messagesById);
        usort($messages, static fn(array $first, array $second): int => strcmp(
            (string) ($second['createdAt'] ?? ''),
            (string) ($first['createdAt'] ?? '')
        ));
        return $messages;
    }

    public function find(string $id): ?array
    {
        if ($id === '') {
            return null;
        }

        try {
            return FirebaseService::getInstance()->getDocument(\COL_PARENT_MESSAGES, $id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function update(string $id, string $subject, string $message): array
    {
        if ($id === '' || trim($subject) === '' || trim($message) === '') {
            return ['success' => false, 'message' => 'Subject and message are required.'];
        }

        try {
            FirebaseService::getInstance()->updateDocument(\COL_PARENT_MESSAGES, $id, [
                'subject' => trim($subject),
                'message' => trim($message),
            ]);
            return ['success' => true, 'message' => 'Parent message updated successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to update parent message.'];
        }
    }

    public function delete(string $id): array
    {
        if ($id === '') {
            return ['success' => false, 'message' => 'Message ID is required.'];
        }

        try {
            FirebaseService::getInstance()->deleteDocument(\COL_PARENT_MESSAGES, $id);
            return ['success' => true, 'message' => 'Parent message deleted successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to delete parent message.'];
        }
    }

    public function send(array $student, string $subject, string $message, array $sender, string $channel = 'mail'): array
    {
        $channel = $channel === 'sms' ? 'sms' : 'mail';
        $studentId = (string) ($student['id'] ?? '');
        $guardianName = trim((string) ($student['guardianName'] ?? ''));
        $guardianPhone = trim((string) ($student['guardianPhone'] ?? ''));
        $guardianEmail = trim((string) ($student['guardianEmail'] ?? ''));

        if ($studentId === '' || $guardianName === '') {
            return ['success' => false, 'message' => 'This student does not have a parent or guardian name.'];
        }

        if (trim($subject) === '' || trim($message) === '') {
            return ['success' => false, 'message' => 'Subject and message are required.'];
        }

        if ($channel === 'mail' && $guardianEmail === '') {
            return ['success' => false, 'message' => 'This parent does not have an email address.'];
        }

        if ($channel === 'sms' && $guardianPhone === '') {
            return ['success' => false, 'message' => 'This parent does not have a phone number.'];
        }

        $smsMaxLength = max(1, (int) (function_exists('app_config') ? (app_config()['sms_max_length'] ?? 160) : 160));
        if ($channel === 'sms' && mb_strlen($message) > $smsMaxLength) {
            return ['success' => false, 'message' => 'SMS messages must be ' . $smsMaxLength . ' characters or fewer.'];
        }

        $data = [
            'studentId' => $studentId,
            'studentName' => trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? '')),
            'admissionNo' => $student['admissionNo'] ?? '',
            'guardianName' => $guardianName,
            'guardianPhone' => $guardianPhone,
            'guardianEmail' => $guardianEmail,
            'subject' => trim($subject),
            'message' => trim($message),
            'sentBy' => $sender['uid'] ?? $sender['id'] ?? '',
            'sentByName' => $sender['name'] ?? $sender['email'] ?? 'Staff',
            'sentByRole' => $sender['role'] ?? '',
            'createdAt' => (new \DateTime())->format(DATE_ATOM),
            'channel' => $channel,
            'deliveryStatus' => $channel === 'sms' ? 'pending' : 'pending',
            'emailStatus' => $channel === 'mail' ? 'pending' : 'not_sent',
            'smsStatus' => $channel === 'sms' ? 'pending' : 'not_sent',
        ];

        $id = FirebaseService::getInstance()->addDocument(\COL_PARENT_MESSAGES, $data);

        if ($channel === 'mail') {
            // Try SendGrid Web API first if it's configured, otherwise fall back to SMTP
            $emailService = null;
            $sendGridAvailable = false;

            try {
                if (class_exists(SendGridEmailService::class)) {
                    $sendGridService = new SendGridEmailService();
                    $emailService = $sendGridService;
                    $sendGridAvailable = true;
                }
            } catch (\Throwable $e) {
                error_log('SendGrid not available: ' . $e->getMessage());
            }

            if (!$sendGridAvailable) {
                $emailService = new EmailService();
            }

            $emailResult = $emailService->sendHtml(
                $guardianEmail,
                $subject,
                '<p>Dear ' . htmlspecialchars($guardianName, ENT_QUOTES, 'UTF-8') . ',</p><p>' . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) . '</p>'
            );
            $data['emailStatus'] = $emailResult['success'] ? 'sent' : 'failed';
            $data['deliveryStatus'] = $data['emailStatus'];
            $data['deliveryNote'] = $emailResult['message'] ?? '';
            FirebaseService::getInstance()->updateDocument(\COL_PARENT_MESSAGES, $id, [
                'emailStatus' => $data['emailStatus'],
                'deliveryStatus' => $data['deliveryStatus'],
                'deliveryNote' => $data['deliveryNote'],
            ]);
        }

        if ($channel === 'sms') {
            $smsResult = ['success' => false, 'message' => 'BMS Africa SMS not configured.'];

            try {
                $smsConfig = require APP_ROOT . '/app/config/sms/sms.php';
                if (!empty($smsConfig['enabled']) && !empty($smsConfig['api_key'])) {
                    $bmsSmsService = new BmsSmsService();
                    $smsResult = $bmsSmsService->send($guardianPhone, $message);
                }
            } catch (\Throwable $e) {
                $smsResult = ['success' => false, 'message' => 'SMS delivery failed: ' . $e->getMessage()];
            }

            $data['smsStatus'] = $smsResult['success'] ? 'sent' : 'failed';
            $data['deliveryStatus'] = $smsResult['success'] ? 'sent' : 'failed';
            $data['deliveryNote'] = $smsResult['message'] ?? '';
            FirebaseService::getInstance()->updateDocument(\COL_PARENT_MESSAGES, $id, [
                'smsStatus' => $data['smsStatus'],
                'deliveryStatus' => $data['deliveryStatus'],
                'deliveryNote' => $data['deliveryNote'],
            ]);
        }

        $deliverySuccess = $channel === 'sms'
            ? $data['smsStatus'] === 'sent'
            : $data['emailStatus'] === 'sent';

        return [
            'success' => true,
            'deliverySuccess' => $deliverySuccess,
            'message' => $channel === 'sms'
                ? ($data['smsStatus'] === 'sent'
                    ? 'SMS message recorded and accepted by the SMS provider for ' . $guardianPhone . '; handset delivery is not confirmed yet.'
                    : 'SMS message recorded, but SMS delivery failed: ' . ($data['deliveryNote'] ?? 'SMS not sent.'))
                : ($data['emailStatus'] === 'sent'
                ? 'Message recorded and successfully emailed to ' . $guardianEmail . '.'
                : 'Message recorded, but email delivery failed: ' . ($data['deliveryNote'] ?? 'Email not sent.')),
            'id' => $id,
        ];
    }
}