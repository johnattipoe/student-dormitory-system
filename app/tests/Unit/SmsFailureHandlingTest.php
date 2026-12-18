<?php

namespace App\Tests\Unit;

use App\Services\BmsSmsService;
use App\Services\FirebaseService;
use App\Services\ParentMessageService;
use App\Services\SmsOutboxService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 3));
}
if (!defined('COL_PARENT_MESSAGES')) {
    define('COL_PARENT_MESSAGES', 'parent_messages');
}

require_once APP_ROOT . '/app/services/FirebaseService/FirebaseService.php';
require_once APP_ROOT . '/app/services/BmsSmsService/BmsSmsService.php';
require_once APP_ROOT . '/app/services/ParentMessageService/ParentMessageService.php';
require_once APP_ROOT . '/app/services/SmsOutboxService/SmsOutboxService.php';

class SmsFailureHandlingTest extends TestCase
{
    public function testExtractFailureDetailSurfacesProviderErrorAndRedactsKey(): void
    {
        $service = (new \ReflectionClass(BmsSmsService::class))->newInstanceWithoutConstructor();
        $apiKeyProp = new \ReflectionProperty(BmsSmsService::class, 'apiKey');
        $apiKeyProp->setAccessible(true);
        $apiKeyProp->setValue($service, 'secret-key-123');

        $method = new \ReflectionMethod(BmsSmsService::class, 'extractFailureDetail');
        $method->setAccessible(true);

        self::assertSame(
            'Sender ID not approved (HTTP 403).',
            $method->invoke($service, ['error' => 'Sender ID not approved'], '{"error":"Sender ID not approved"}', 403)
        );

        $htmlDetail = $method->invoke($service, null, '<html><body>Forbidden for secret-key-123</body></html>', 403);
        self::assertStringContainsString('HTTP 403', $htmlDetail);
        self::assertStringContainsString('[REDACTED]', $htmlDetail);
        self::assertStringNotContainsString('secret-key-123', $htmlDetail);
    }

    #[RunInSeparateProcess]
    public function testParentMessageSmsReportsDeliveryFailureSeparately(): void
    {
        $_ENV['BMS_ENABLED'] = 'false';
        $_SERVER['BMS_ENABLED'] = 'false';

        $firebase = $this->getMockBuilder(FirebaseService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addDocument', 'updateDocument'])
            ->getMock();
        $firebase->expects(self::once())
            ->method('addDocument')
            ->willReturn('pm-1');
        $firebase->expects(self::once())
            ->method('updateDocument')
            ->with(COL_PARENT_MESSAGES, 'pm-1', self::callback(static fn(array $updates): bool =>
                ($updates['smsStatus'] ?? '') === 'failed'
                && ($updates['deliveryStatus'] ?? '') === 'failed'
            ));

        $instance = new \ReflectionProperty(FirebaseService::class, 'instance');
        $instance->setAccessible(true);
        $previous = $instance->getValue();
        $instance->setValue(null, $firebase);

        try {
            $result = (new ParentMessageService())->send(
                [
                    'id' => 'student-1',
                    'firstName' => 'Ama',
                    'lastName' => 'Mensah',
                    'guardianName' => 'Kofi Mensah',
                    'guardianPhone' => '0240000000',
                ],
                'Test Subject',
                'Hello parent',
                ['id' => 'admin-1', 'name' => 'Admin'],
                'sms'
            );
        } finally {
            $instance->setValue(null, $previous);
        }

        self::assertTrue($result['success']);
        self::assertFalse($result['deliverySuccess']);
        self::assertStringContainsString('SMS delivery failed', $result['message']);
    }

    public function testFormatOutcomeFlashCoversAcceptedQueuedAndFailedStates(): void
    {
        $accepted = SmsOutboxService::formatOutcomeFlash(
            ['success' => true, 'dispatched' => true, 'queued' => true],
            'Vacation created successfully',
            'exeat record'
        );
        self::assertSame('info', $accepted['type']);
        self::assertStringContainsString('accepted by BMS Africa', $accepted['message']);

        $queued = SmsOutboxService::formatOutcomeFlash(
            ['success' => true, 'dispatched' => false, 'queued' => true],
            'Vacation created successfully',
            'exeat record'
        );
        self::assertSame('info', $queued['type']);
        self::assertStringContainsString('queued', $queued['message']);

        $failed = SmsOutboxService::formatOutcomeFlash(
            ['success' => false, 'dispatched' => true, 'queued' => true, 'message' => 'HTTP 403'],
            'Vacation created successfully',
            'exeat record'
        );
        self::assertSame('warning', $failed['type']);
        self::assertStringContainsString('HTTP 403', $failed['message']);
        self::assertStringContainsString('Do not submit again', $failed['message']);
    }
}
