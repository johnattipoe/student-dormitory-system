<?php

namespace App\Tests\Unit;

use App\Services\FirebaseService;
use App\Services\StudentService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

if (!defined('COL_STUDENTS')) {
    define('COL_STUDENTS', 'students');
}
if (!defined('COL_ROOMS')) {
    define('COL_ROOMS', 'rooms');
}
if (!defined('COL_BEDS')) {
    define('COL_BEDS', 'beds');
}
if (!defined('COL_ROOM_ALLOCATIONS')) {
    define('COL_ROOM_ALLOCATIONS', 'room_allocations');
}

require_once __DIR__ . '/../../services/FirebaseService/FirebaseService.php';
require_once __DIR__ . '/../../services/StudentService/StudentService.php';

class StudentServiceTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testAllLoadsEveryStudentWhenNoLimitIsRequested(): void
    {
        $students = array_map(
            static fn(int $id): array => ['id' => 'student-' . $id],
            range(1, 175)
        );
        $firebase = $this->getMockBuilder(FirebaseService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllCollection'])
            ->getMock();
        $firebase->expects(self::once())
            ->method('getAllCollection')
            ->with('students', [])
            ->willReturn($students);

        $instance = new \ReflectionProperty(FirebaseService::class, 'instance');
        $instance->setAccessible(true);
        $previousInstance = $instance->getValue();
        $instance->setValue(null, $firebase);

        try {
            $result = StudentService::all();
        } finally {
            $instance->setValue(null, $previousInstance);
        }

        self::assertCount(175, $result);
    }

    #[RunInSeparateProcess]
    public function testAllByHouseIncludesLegacyHouseFieldsWithoutDuplicates(): void
    {
        $firebase = $this->getMockBuilder(FirebaseService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllCollection'])
            ->getMock();
        $firebase->expects(self::exactly(4))
            ->method('getAllCollection')
            ->willReturnCallback(static function (string $collection, array $wheres): array {
                self::assertSame('students', $collection);
                self::assertSame('house-1', $wheres[0][2]);

                return match ($wheres[0][0]) {
                    'houseId' => [['id' => 'student-1', 'houseId' => 'house-1']],
                    'house_id' => [['id' => 'student-2', 'house_id' => 'house-1']],
                    'assignedHouseId' => [['id' => 'student-1', 'assignedHouseId' => 'house-1']],
                    'assigned_house_id' => [],
                };
            });

        $instance = new \ReflectionProperty(FirebaseService::class, 'instance');
        $instance->setAccessible(true);
        $previousInstance = $instance->getValue();
        $instance->setValue(null, $firebase);

        try {
            $result = StudentService::all('house-1');
        } finally {
            $instance->setValue(null, $previousInstance);
        }

        self::assertSame(['student-1', 'student-2'], array_column($result, 'id'));
        self::assertSame('house-1', $result[1]['houseId']);
    }

    #[RunInSeparateProcess]
    public function testForHouseQueriesOnlyStudentsAssignedToTheHouse(): void
    {
        $firebase = $this->getMockBuilder(FirebaseService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAllCollection', 'getDocument'])
            ->getMock();
        $firebase->expects(self::exactly(12))
            ->method('getAllCollection')
            ->willReturnCallback(static function (string $collection, array $wheres): array {
                $field = $wheres[0][0] ?? '';
                $operator = $wheres[0][1] ?? '';

                if ($collection === 'students' && $field === 'houseId') {
                    return [['id' => 'student-direct', 'firstName' => 'Ben', 'houseId' => 'house-1']];
                }
                if ($collection === 'rooms' && $field === 'houseId') {
                    return [['id' => 'room-1', 'houseId' => 'house-1']];
                }
                if ($collection === 'students' && $field === 'roomId' && $operator === 'in') {
                    return [['id' => 'student-room', 'firstName' => 'Amy', 'roomId' => 'room-1']];
                }
                if ($collection === 'beds' && $field === 'roomId' && $operator === 'in') {
                    return [['id' => 'bed-1', 'roomId' => 'room-1', 'studentId' => 'student-bed']];
                }
                if ($collection === 'students' && $field === '__name__' && $operator === 'in') {
                    return [['id' => 'student-bed', 'firstName' => 'Zoe']];
                }

                return [];
            });
        $firebase->expects(self::never())->method('getDocument');

        $instance = new \ReflectionProperty(FirebaseService::class, 'instance');
        $instance->setAccessible(true);
        $previousInstance = $instance->getValue();
        $instance->setValue(null, $firebase);

        try {
            $students = StudentService::forHouse('house-1');
        } finally {
            $instance->setValue(null, $previousInstance);
        }

        self::assertSame(['student-room', 'student-direct', 'student-bed'], array_column($students, 'id'));
        self::assertSame('house-1', $students[0]['houseId']);
        self::assertSame('house-1', $students[2]['houseId']);
    }

    #[RunInSeparateProcess]
    public function testFindForUserUsesSingleEmailFilteredLookupWhenIdIsUnavailable(): void
    {
        $firebase = $this->getMockBuilder(FirebaseService::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDocument', 'getCollection'])
            ->getMock();
        $firebase->expects(self::once())
            ->method('getDocument')
            ->with('students', 'auth-user-1')
            ->willReturn(null);
        $firebase->expects(self::once())
            ->method('getCollection')
            ->with('students', [['email', '=', 'student@example.com']], 1, 0, false)
            ->willReturn([['id' => 'student-document-1', 'email' => 'student@example.com']]);

        $instance = new \ReflectionProperty(FirebaseService::class, 'instance');
        $instance->setAccessible(true);
        $previousInstance = $instance->getValue();
        $instance->setValue(null, $firebase);

        try {
            $student = StudentService::findForUser([
                'uid' => 'auth-user-1',
                'email' => 'student@example.com',
            ]);
        } finally {
            $instance->setValue(null, $previousInstance);
        }

        self::assertSame('student-document-1', $student['id'] ?? null);
    }
}
