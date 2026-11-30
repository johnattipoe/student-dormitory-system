<?php
// Ensure bootstrap is loaded (safe at any view nesting depth)
if (!defined('APP_ROOT')) {
    $dir = __DIR__;
    for ($i = 0; $i < 10; $i++) {
        if (file_exists($dir . '/bootstrap.php')) {
            require $dir . '/bootstrap.php';
            break;
        }
        $parent = dirname($dir);
        if ($parent === $dir) break;
        $dir = $parent;
    }
}
$allowedRoles = [ROLE_HOUSE_MASTER, ROLE_HOUSE_MISTRESS];
require APP_ROOT . '/app/middleware/RoleMiddleware/RoleMiddleware.php';

use App\Services\AttendanceService;
use App\Services\FirebaseService;
use App\Services\HouseService;
use App\Services\RoomService;
use App\Services\StudentService;
use App\Services\UserService;

$user = current_user() ?? [];
$userId = (string) ($user['uid'] ?? $user['id'] ?? '');
$assignedHouseId = (string) ($user['houseId'] ?? $user['house_id'] ?? '');
$assignedHouses = [];
if ($assignedHouseId !== '') {
    $assignedHouse = HouseService::find($assignedHouseId);
    if ($assignedHouse !== null) {
        $assignedHouseIdValue = (string) ($assignedHouse['id'] ?? $assignedHouse['houseId'] ?? $assignedHouseId);
        $assignedHouses[$assignedHouseIdValue] = $assignedHouse;
    }
}
if ($assignedHouses === []) {
    foreach (HouseService::all() as $house) {
        $houseId = (string) ($house['id'] ?? $house['houseId'] ?? '');
        if ($houseId !== '' && ($houseId === $assignedHouseId
            || (string) ($house['houseMasterId'] ?? '') === $userId
            || (string) ($house['houseMistressId'] ?? '') === $userId)) {
            $assignedHouses[$houseId] = $house;
        }
    }
}

$studentHouseId = static fn(array $student): string => (string) (
    $student['houseId']
    ?? $student['house_id']
    ?? $student['assignedHouseId']
    ?? $student['assigned_house_id']
    ?? ''
);

$studentRecordId = static fn(array $student): string => (string) (
    $student['id']
    ?? $student['uid']
    ?? $student['studentId']
    ?? ''
);

$studentFormNumber = static function (array $student): string {
    $formValue = trim((string) ($student['form'] ?? ''));
    $form = strtolower($formValue !== '' ? $formValue : trim((string) ($student['level'] ?? '')));
    return preg_match('/(?:^|\D)([123])(?:\D|$)/', $form, $matches) === 1
        ? $matches[1]
        : '';
};

$houseDataFor = static function (string $houseId): array {
    $rooms = RoomService::all($houseId);
    $roomIds = array_values(array_unique(array_filter(array_map(
        static fn(array $room): string => (string) ($room['id'] ?? $room['roomId'] ?? ''),
        $rooms
    ))));
    $roomIdSet = array_fill_keys($roomIds, true);
    $firebase = FirebaseService::getInstance();

    $bedsById = [];
    foreach (array_chunk($roomIds, 30) as $roomIdBatch) {
        foreach ($firebase->getAllCollection(COL_BEDS, [['roomId', 'in', $roomIdBatch]]) as $bed) {
            $bedsById[(string) ($bed['id'] ?? count($bedsById))] = $bed;
        }
    }

    $allocationsById = [];
    foreach ([ [['houseId', '=', $houseId]], [['house_id', '=', $houseId]] ] as $wheres) {
        foreach ($firebase->getAllCollection(COL_ROOM_ALLOCATIONS, $wheres) as $allocation) {
            $allocationsById[(string) ($allocation['id'] ?? count($allocationsById))] = $allocation;
        }
    }
    foreach (array_chunk($roomIds, 30) as $roomIdBatch) {
        foreach ($firebase->getAllCollection(COL_ROOM_ALLOCATIONS, [['roomId', 'in', $roomIdBatch]]) as $allocation) {
            $allocationsById[(string) ($allocation['id'] ?? count($allocationsById))] = $allocation;
        }
    }

    return [
        'roomIdSet' => $roomIdSet,
        'beds' => array_values($bedsById),
        'allocations' => array_values($allocationsById),
    ];
};

$studentsForHouse = static function (string $houseId, ?array $houseData = null) use ($assignedHouses, $houseDataFor, $studentHouseId, $studentRecordId): array {
    if ($houseId === '' || !array_key_exists($houseId, $assignedHouses)) {
        return [];
    }

    $houseData = $houseData ?? $houseDataFor($houseId);
    $firebase = FirebaseService::getInstance();
    $studentsById = [];
    $addStudent = static function (array $student) use (&$studentsById, $studentRecordId): void {
        $studentId = $studentRecordId($student);
        if ($studentId !== '') {
            $studentsById[$studentId] = $student;
        }
    };

    foreach (StudentService::allRecords($houseId) as $student) {
        $addStudent($student);
    }
    $assignedStudentIds = [];
    foreach ($houseData['beds'] as $bed) {
        $bedRoomId = (string) ($bed['roomId'] ?? '');
        $bedStudentId = (string) ($bed['studentId'] ?? '');
        if ($bedStudentId !== '' && isset($houseData['roomIdSet'][$bedRoomId])) {
            $assignedStudentIds[$bedStudentId] = true;
        }
    }

    foreach ($houseData['allocations'] as $allocation) {
        $allocationStudentId = (string) ($allocation['studentId'] ?? '');
        $allocationHouseId = (string) ($allocation['houseId'] ?? $allocation['house_id'] ?? '');
        $allocationRoomId = (string) ($allocation['roomId'] ?? '');
        $allocationStatus = strtolower((string) ($allocation['status'] ?? 'active'));

        if ($allocationStudentId === '' || $allocationStatus === 'inactive' || $allocationStatus === 'cancelled') {
            continue;
        }

        if ($allocationHouseId === $houseId || ($allocationRoomId !== '' && isset($houseData['roomIdSet'][$allocationRoomId]))) {
            $assignedStudentIds[$allocationStudentId] = true;
        }
    }

    foreach (array_keys($assignedStudentIds) as $assignedStudentId) {
        if (!isset($studentsById[$assignedStudentId])) {
            $student = StudentService::find($assignedStudentId);
            if ($student !== null) {
                $addStudent($student);
            }
        }
    }

    return array_values(array_filter($studentsById, static function (array $student) use ($houseId, $assignedStudentIds, $studentHouseId, $studentRecordId): bool {
        $id = $studentRecordId($student);
        if ($id !== '' && isset($assignedStudentIds[$id])) {
            return true;
        }
        return $studentHouseId($student) === $houseId;
    }));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selectedHouseId = sanitize($_POST['houseId'] ?? $assignedHouseId);
    if (($_POST['action'] ?? '') === 'mark_bulk_attendance') {
        $selectedFormNumber = sanitize($_POST['form'] ?? '');
        if (!in_array($selectedFormNumber, ['1', '2', '3'], true)) {
            flash('error', 'Please select Form 1, Form 2, or Form 3.');
            redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
        }

        $eligibleStudents = array_values(array_filter(
            $studentsForHouse($selectedHouseId),
            static fn(array $student): bool => $studentFormNumber($student) === $selectedFormNumber
        ));
        $eligibleStudentIds = array_fill_keys(array_filter(array_map($studentRecordId, $eligibleStudents)), true);
        $studentIds = array_values(array_unique(array_filter(array_map(
            static fn($studentId): string => sanitize((string) $studentId),
            (array) ($_POST['studentIds'] ?? [])
        ))));

        if (!array_key_exists($selectedHouseId, $assignedHouses)) {
            flash('error', 'Please select one of your assigned houses.');
            redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
        }

        if (empty($studentIds)) {
            flash('error', 'Please select at least one student.');
            redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
        }

        $invalidStudentIds = array_values(array_filter(
            $studentIds,
            static fn(string $studentId): bool => !isset($eligibleStudentIds[$studentId])
        ));
        if (!empty($invalidStudentIds)) {
            flash('error', 'One or more selected students are not assigned to your house.');
            redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
        }

        $status = sanitize($_POST['status'] ?? 'present');
        $date = sanitize($_POST['date'] ?? date('Y-m-d'));
        $successCount = 0;
        $failureMessages = [];
        foreach ($studentIds as $studentId) {
            $result = AttendanceService::mark(
                $studentId,
                $status,
                $date,
                $selectedHouseId,
                (string) ($user['uid'] ?? $user['id'] ?? 'house-master')
            );
            if (!empty($result['success'])) {
                $successCount++;
            } else {
                $failureMessages[] = (string) ($result['message'] ?? 'Attendance could not be saved.');
            }
        }

        if ($successCount > 0) {
            flash('success', 'Marked attendance for ' . $successCount . ' student(s).');
        }
        if (!empty($failureMessages)) {
            flash('error', 'Attendance could not be marked for ' . count($failureMessages) . ' student(s): ' . $failureMessages[0]);
        }
        redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
    }

    $studentId = sanitize($_POST['studentId'] ?? '');
    $eligibleStudents = $studentsForHouse($selectedHouseId);
    $studentIds = array_map($studentRecordId, $eligibleStudents);

    if (!array_key_exists($selectedHouseId, $assignedHouses)) {
        flash('error', 'Please select one of your assigned houses.');
        redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
    }

    if (!in_array($studentId, $studentIds, true)) {
        flash('error', 'The selected student is not assigned to that house.');
        redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php&houseId=' . urlencode($selectedHouseId)));
    }

    $data = [
        'studentId' => $studentId,
        'status' => sanitize($_POST['status'] ?? 'present'),
        'date' => sanitize($_POST['date'] ?? date('Y-m-d')),
        'houseId' => $selectedHouseId,
        'markedBy' => $user['uid'] ?? $user['id'] ?? 'house-master',
    ];

    $result = AttendanceService::mark($data);
    flash($result['success'] ? 'success' : 'error', $result['message'] ?? 'Attendance saved.');
    redirect(base_url('index.php?route=/views/house-master/attendance/index/index.php'));
}

$pageTitle = 'House Attendance';
$date = sanitize($_GET['date'] ?? date('Y-m-d'));
$selectedFormNumber = sanitize($_GET['form'] ?? '');
if (!in_array($selectedFormNumber, ['1', '2', '3'], true)) {
    $selectedFormNumber = '';
}
$bulkStatus = sanitize($_GET['status'] ?? 'present');
if (!in_array($bulkStatus, ['present', 'absent', 'late', 'excused'], true)) {
    $bulkStatus = 'present';
}
$selectedHouseId = sanitize($_GET['houseId'] ?? $assignedHouseId);
if (!array_key_exists($selectedHouseId, $assignedHouses)) {
    $selectedHouseId = array_key_first($assignedHouses) ?? '';
}

$houseData = $selectedHouseId !== ''
    ? $houseDataFor($selectedHouseId)
    : ['roomIdSet' => [], 'beds' => [], 'allocations' => []];
$students = $studentsForHouse($selectedHouseId, $houseData);
$bulkStudents = $selectedFormNumber === ''
    ? []
    : array_values(array_filter(
        $students,
        static fn(array $student): bool => $studentFormNumber($student) === $selectedFormNumber
    ));
$beds = $houseData['beds'];
$bedMap = [];
foreach ($beds as $bed) {
    $bedMap[(string) ($bed['studentId'] ?? '')] = (string) ($bed['bedNumber'] ?? '—');
}
$attendance = AttendanceService::forDate($date, $selectedHouseId !== '' ? $selectedHouseId : null);
$printableAttendanceStatuses = ['present', 'absent', 'late'];
$printableAttendanceCount = count(array_filter(
    $attendance,
    static fn(array $record): bool => in_array(
        strtolower((string) ($record['status'] ?? 'present')),
        $printableAttendanceStatuses,
        true
    )
));
$markedByNames = [];
$userService = new UserService();
foreach ($attendance as $record) {
    $markedBy = trim((string) ($record['markedBy'] ?? ''));
    if ($markedBy === '' || isset($markedByNames[$markedBy])) {
        continue;
    }

    $user = $userService->find($markedBy);
    if ($user === null) {
        continue;
    }

    $userName = trim((string) ($user['name'] ?? ''));
    if ($userName === '') {
        $userName = trim(($user['firstName'] ?? '') . ' ' . ($user['lastName'] ?? ''));
    }
    if ($userName !== '') {
        $markedByNames[$markedBy] = $userName;
    }
}

$summary = AttendanceService::summary($date, $selectedHouseId !== '' ? $selectedHouseId : null);
$navItems = [
    ['icon' => 'bi-speedometer2', 'label' => 'Dashboard', 'href' => url('views/house-master/dashboard/index.php')],
    ['icon' => 'bi-mortarboard', 'label' => 'Students', 'href' => url('views/house-master/students/index/index.php')],
    ['icon' => 'bi-calendar-check', 'label' => 'Attendance', 'href' => url('views/house-master/attendance/index/index.php'), 'active' => true],
    ['icon' => 'bi-door-closed', 'label' => 'Rooms', 'href' => url('views/house-master/rooms/index/index.php')],
    ['icon' => 'bi-people', 'label' => 'Visitors', 'href' => url('views/house-master/visitors/index/index.php')],
    ['icon' => 'bi-flag', 'label' => 'Incidents', 'href' => url('views/house-master/incidents/index/index.php')],
    ['icon' => 'bi-file-earmark-text', 'label' => 'Reports', 'href' => url('views/house-master/reports/index/index.php')],
    ['icon' => 'bi-bell', 'label' => 'Notifications', 'href' => url('views/house-master/notifications/index/index.php')],
];

require APP_ROOT . '/app/views/components/header/header.php';
require APP_ROOT . '/app/views/components/sidebar/sidebar.php';
?>
<div class="main-content">
    <?php require APP_ROOT . '/app/views/components/navbar/navbar.php'; ?>
    <div class="no-print"><?php require APP_ROOT . '/app/views/components/alerts/alerts.php'; ?></div>
    <div class="content-wrapper">

        <!-- Page Hero -->
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 no-print">
            <div>
                <h4 class="mb-1 fw-bold text-dark">
                    <i class="bi bi-calendar-check-fill text-success me-2"></i>House Attendance Roll Call
                </h4>
                <p class="text-muted mb-0">Track daily night roll calls and resident accountability for your assigned house</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if (count($assignedHouses) > 1): ?>
                    <form method="GET" action="<?= e(base_url('index.php')) ?>" class="d-flex align-items-center">
                        <input type="hidden" name="route" value="/views/house-master/attendance/index/index.php">
                        <input type="hidden" name="date" value="<?= e($date) ?>">
                        <label for="attendanceHouseFilter" class="visually-hidden">Dormitory House</label>
                        <select id="attendanceHouseFilter" name="houseId" class="form-select form-select-sm" onchange="this.form.submit()">
                            <?php foreach ($assignedHouses as $houseId => $house): ?>
                                <option value="<?= e($houseId) ?>" <?= $selectedHouseId === $houseId ? 'selected' : '' ?>><?= e($house['name'] ?? $houseId) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                <?php endif; ?>
                <button type="button" class="btn btn-success btn-sm" data-bs-toggle="modal" data-bs-target="#houseQuickAttendanceModal">
                    <i class="bi bi-pencil-square me-1"></i> Individual Roll Call
                </button>
                <button type="button" class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#houseBulkAttendanceModal">
                    <i class="bi bi-check2-square me-1"></i> Bulk Roll Call
                </button>
                <a href="<?= url('views/house-master/attendance/history/history.php') ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-clock-history me-1"></i> History
                </a>
                <button type="button" class="btn btn-outline-success btn-sm" id="houseAttendanceExportButton"
                    data-export-url="<?= e(url('views/house-master/reports/export/export.php') . '&type=attendance&date=' . urlencode($date)) ?>"
                    data-filename="house-attendance-<?= e($date) ?>.csv">
                    <i class="bi bi-filetype-csv me-1"></i> Export CSV
                </button>
                <button type="button" class="btn btn-outline-primary btn-sm" id="houseAttendancePrintButton" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i> Print Attendance
                </button>
            </div>
        </div>
        <div id="houseAttendanceExportError" class="alert alert-danger d-none no-print" role="alert"></div>
        <div class="attendance-print-heading">
            <h2 class="mb-1">House Attendance</h2>
            <p class="mb-0"><?= e($assignedHouses[$selectedHouseId]['name'] ?? 'Assigned house') ?> &middot; <?= e($date) ?></p>
        </div>

        <!-- KPI Stats Cards -->
        <div class="row g-3 mb-4 no-print">
            <div class="col-sm-6 col-lg-4">
                <div class="card stat-card h-100 p-3 border-start border-4 border-success shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Present Tonight</span>
                            <h3 class="fw-bold my-1 text-success"><?= e((string) ($summary['present'] ?? 0)) ?></h3>
                            <span class="small text-muted">Confirmed in dorm</span>
                        </div>
                        <div class="rounded-3 bg-success bg-opacity-10 p-2 text-success"><i class="bi bi-person-check fs-4"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-4">
                <div class="card stat-card h-100 p-3 border-start border-4 border-danger shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Absent</span>
                            <h3 class="fw-bold my-1 text-danger"><?= e((string) ($summary['absent'] ?? 0)) ?></h3>
                            <span class="small text-muted">Unaccounted residents</span>
                        </div>
                        <div class="rounded-3 bg-danger bg-opacity-10 p-2 text-danger"><i class="bi bi-person-x fs-4"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-4">
                <div class="card stat-card h-100 p-3 border-start border-4 border-warning shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Late / Excused</span>
                            <h3 class="fw-bold my-1 text-warning"><?= e((string) (($summary['late'] ?? 0) + ($summary['excused'] ?? 0))) ?></h3>
                            <span class="small text-muted"><?= e((string) ($summary['late'] ?? 0)) ?> late &bull; <?= e((string) ($summary['excused'] ?? 0)) ?> excused</span>
                        </div>
                        <div class="rounded-3 bg-warning bg-opacity-10 p-2 text-warning"><i class="bi bi-clock-history fs-4"></i></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Attendance Table -->
        <div class="card stat-card shadow-sm border-0" id="houseAttendanceTableCard">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold"><i class="bi bi-clock-history me-2 text-success"></i>Roll Call Records for <?= e($date) ?></h6>
                <span class="small text-muted no-print"><?= count($attendance) ?> record(s)</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0" data-no-copy-export="true" data-no-table-search="true">
                        <thead class="table-light">
                            <tr>
                                <th>Roll Call Date</th>
                                <th>Resident Student</th>
                                <th>Bed Space</th>
                                <th>Attendance Status</th>
                                <th>Marked By</th>
                                <th class="text-end attendance-actions-column">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($attendance)): ?>
                                <tr class="attendance-empty-screen-row">
                                    <td colspan="6" class="text-center text-muted py-4">No attendance records submitted for this date.</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($attendance as $record): ?>
                                    <?php
                                    $student = null;
                                    foreach ($students as $s) {
                                        if ($studentRecordId($s) === (string) ($record['studentId'] ?? '')) {
                                            $student = $s;
                                            break;
                                        }
                                    }
                                    $st = strtolower((string)($record['status'] ?? 'present'));
                                    $badge = match($st) {
                                        'present' => 'bg-success',
                                        'absent' => 'bg-danger',
                                        'late' => 'bg-warning text-dark',
                                        'excused' => 'bg-info',
                                        default => 'bg-secondary',
                                    };
                                    $rId = (string)($record['id'] ?? '');
                                    ?>
                                    <tr class="<?= in_array($st, $printableAttendanceStatuses, true) ? 'attendance-printable' : 'attendance-not-printable' ?>">
                                        <td><?= e($record['date'] ?? '-') ?></td>
                                        <td>
                                            <strong class="text-dark d-block"><?= e(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? '')) ?: e($record['studentId'] ?? '-') ?></strong>
                                            <small class="text-muted font-monospace">Adm: <?= e($student['admissionNo'] ?? '—') ?></small>
                                        </td>
                                        <td><span class="badge bg-light text-dark border">Bed <?= e($bedMap[(string) ($record['studentId'] ?? '')] ?? '—') ?></span></td>
                                        <td><span class="badge <?= $badge ?>"><?= ucfirst(e($st)) ?></span></td>
                                        <td><small class="text-muted"><i class="bi bi-person me-1"></i><?= e($markedByNames[(string) ($record['markedBy'] ?? '')] ?? ($record['markedBy'] ?? '—')) ?></small></td>
                                        <td class="text-end text-nowrap attendance-actions-cell">
                                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#houseAttendanceViewModal-<?= e($rId) ?>" title="View"><i class="bi bi-eye"></i></button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#houseAttendanceEditModal-<?= e($rId) ?>" title="Edit"><i class="bi bi-pencil"></i></button>
                                            <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#houseAttendanceDeleteModal-<?= e($rId) ?>" title="Delete"><i class="bi bi-trash"></i></button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <?php if ($printableAttendanceCount === 0): ?>
                                <tr class="attendance-print-only-row">
                                    <td colspan="6" class="text-center text-muted py-4">No present, absent, or late attendance records for this date.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

    </div>
</div>
<div class="modal fade" id="houseQuickAttendanceModal" tabindex="-1" aria-hidden="true" data-open-on-load="<?= !empty($_GET['openQuickAttendance']) ? 'true' : 'false' ?>">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST" action="<?= url('views/house-master/attendance/index/index.php') ?>" data-disable-loading="true">
                <input type="hidden" name="houseId" value="<?= e($selectedHouseId) ?>">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-pencil-square me-2 text-success"></i>Individual Roll Call</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Dormitory House</label>
                            <input type="text" class="form-control" value="<?= e($assignedHouses[$selectedHouseId]['name'] ?? 'Assigned house') ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Resident Student</label>
                            <select name="studentId" class="form-select" required <?= empty($students) ? 'disabled' : '' ?>>
                                <option value=""><?= empty($students) ? 'No students in this house' : 'Select student' ?></option>
                                <?php foreach ($students as $student): ?>
                                    <?php
                                    $optionStudentId = $studentRecordId($student);
                                    $studentName = trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''));
                                    $studentLabel = trim($studentName . ' (' . ($student['admissionNo'] ?? $student['studentId'] ?? $optionStudentId) . ')');
                                    ?>
                                    <?php if ($optionStudentId !== ''): ?>
                                        <option value="<?= e($optionStudentId) ?>"><?= e($studentLabel) ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Roll Call Date</label>
                            <input type="date" name="date" class="form-control" value="<?= e($date) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Status</label>
                            <select name="status" class="form-select">
                                <option value="present">Present</option>
                                <option value="absent">Absent</option>
                                <option value="excused">Excused</option>
                                <option value="late">Late</option>
                            </select>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" <?= empty($students) ? 'disabled' : '' ?>><i class="bi bi-check-lg me-1"></i>Save Attendance</button>
                </div>
            </form>
        </div>
    </div>
</div>
<form id="houseAttendanceFormFilterForm" method="GET" action="<?= e(base_url('index.php')) ?>">
    <input type="hidden" name="route" value="/views/house-master/attendance/index/index.php">
    <input type="hidden" name="houseId" value="<?= e($selectedHouseId) ?>">
    <input type="hidden" name="openBulkAttendance" value="1">
</form>
<div class="modal fade" id="houseBulkAttendanceModal" tabindex="-1" aria-hidden="true" data-open-on-load="<?= !empty($_GET['openBulkAttendance']) || $selectedFormNumber !== '' ? 'true' : 'false' ?>">
    <div class="modal-dialog modal-dialog-centered modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="<?= url('views/house-master/attendance/index/index.php') ?>" class="house-attendance-bulk-form" data-disable-loading="true">
                <input type="hidden" name="action" value="mark_bulk_attendance">
                <input type="hidden" name="houseId" value="<?= e($selectedHouseId) ?>">
                <input type="hidden" name="date" value="<?= e($date) ?>">
                <input type="hidden" name="status" value="<?= e($bulkStatus) ?>">
                <input type="hidden" name="form" value="<?= e($selectedFormNumber) ?>">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-check2-square me-2 text-success"></i>Bulk Roll Call</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Dormitory House</label>
                            <input type="text" class="form-control" value="<?= e($assignedHouses[$selectedHouseId]['name'] ?? 'Assigned house') ?>" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Attendance Date</label>
                            <input type="date" name="date" form="houseAttendanceFormFilterForm" class="form-control" value="<?= e($date) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Mark Status As</label>
                            <select name="status" form="houseAttendanceFormFilterForm" class="form-select" required>
                                <option value="present" <?= $bulkStatus === 'present' ? 'selected' : '' ?>>Present</option>
                                <option value="absent" <?= $bulkStatus === 'absent' ? 'selected' : '' ?>>Absent</option>
                                <option value="late" <?= $bulkStatus === 'late' ? 'selected' : '' ?>>Late</option>
                                <option value="excused" <?= $bulkStatus === 'excused' ? 'selected' : '' ?>>Excused / Exeat</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="houseAttendanceFormFilter" class="form-label fw-semibold">Form</label>
                            <select name="form" id="houseAttendanceFormFilter" form="houseAttendanceFormFilterForm" class="form-select" onchange="this.form.submit()" required>
                                <option value="">Select a form to show students</option>
                                <option value="1" <?= $selectedFormNumber === '1' ? 'selected' : '' ?>>Form 1</option>
                                <option value="2" <?= $selectedFormNumber === '2' ? 'selected' : '' ?>>Form 2</option>
                                <option value="3" <?= $selectedFormNumber === '3' ? 'selected' : '' ?>>Form 3</option>
                            </select>
                        </div>
                    </div>
                    <div class="table-responsive border rounded" style="max-height: 55vh; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th class="text-center" style="width: 48px;"><input type="checkbox" id="selectAllHouseAttendanceStudents" class="form-check-input" aria-label="Select all students"></th>
                                    <th>Student</th>
                                    <th>Admission No.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($students)): ?>
                                    <tr><td colspan="3" class="text-center text-muted py-4">No students are assigned to this house.</td></tr>
                                <?php elseif ($selectedFormNumber === ''): ?>
                                    <tr><td colspan="3" class="text-center text-muted py-4">Select a form above to display its students.</td></tr>
                                <?php elseif (empty($bulkStudents)): ?>
                                    <tr><td colspan="3" class="text-center text-muted py-4">No students found for Form <?= e($selectedFormNumber) ?>.</td></tr>
                                <?php else: ?>
                                    <?php foreach ($bulkStudents as $student): ?>
                                        <?php $bulkStudentId = $studentRecordId($student); ?>
                                        <?php if ($bulkStudentId === '') continue; ?>
                                        <tr>
                                            <td class="text-center"><input type="checkbox" name="studentIds[]" value="<?= e($bulkStudentId) ?>" class="form-check-input house-attendance-student-checkbox" aria-label="Select <?= e(trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''))) ?>"></td>
                                            <td><?= e(trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''))) ?></td>
                                            <td><?= e($student['admissionNo'] ?? '—') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($selectedFormNumber !== '' && !empty($bulkStudents)): ?>
                        <p class="small text-muted mt-2 mb-0"><?= count($bulkStudents) ?> student(s) in Form <?= e($selectedFormNumber) ?>.</p>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" <?= empty($students) ? 'disabled' : '' ?>><i class="bi bi-check2-circle me-1"></i>Save Attendance Records</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php foreach ($attendance as $record): ?>
    <?php $modalAttendanceId = (string) ($record['id'] ?? ''); $modalAttendanceStudent = $studentRecordId($students[array_search((string) ($record['studentId'] ?? ''), array_map($studentRecordId, $students))] ?? []); $modalAttendanceStudentRecord = null; foreach ($students as $candidateStudent) { if ($studentRecordId($candidateStudent) === (string) ($record['studentId'] ?? '')) { $modalAttendanceStudentRecord = $candidateStudent; break; } } $modalAttendanceStatus = (string) ($record['status'] ?? 'present'); ?>
    <div class="modal fade" id="houseAttendanceViewModal-<?= e($modalAttendanceId) ?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">Attendance Details</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><dl class="row mb-0"><dt class="col-sm-5">Student</dt><dd class="col-sm-7"><?= e(trim(($modalAttendanceStudentRecord['firstName'] ?? '') . ' ' . ($modalAttendanceStudentRecord['lastName'] ?? '')) ?: ($record['studentId'] ?? '—')) ?></dd><dt class="col-sm-5">Date</dt><dd class="col-sm-7"><?= e($record['date'] ?? '—') ?></dd><dt class="col-sm-5">Status</dt><dd class="col-sm-7"><?= e(ucfirst($modalAttendanceStatus)) ?></dd><dt class="col-sm-5">Marked By</dt><dd class="col-sm-7"><?= e($markedByNames[(string) ($record['markedBy'] ?? '')] ?? ($record['markedBy'] ?? '—')) ?></dd></dl></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div></div></div></div>
    <div class="modal fade" id="houseAttendanceEditModal-<?= e($modalAttendanceId) ?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="POST" action="<?= url('views/house-master/attendance/edit/edit.php?id=' . urlencode($modalAttendanceId)) ?>"><div class="modal-header"><h5 class="modal-title">Edit Attendance</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><input type="hidden" name="id" value="<?= e($modalAttendanceId) ?>"><label class="form-label">Date</label><input type="date" name="date" class="form-control mb-3" value="<?= e($record['date'] ?? date('Y-m-d')) ?>"><label class="form-label">Status</label><select name="status" class="form-select"><option value="present" <?= $modalAttendanceStatus === 'present' ? 'selected' : '' ?>>Present</option><option value="absent" <?= $modalAttendanceStatus === 'absent' ? 'selected' : '' ?>>Absent</option><option value="late" <?= $modalAttendanceStatus === 'late' ? 'selected' : '' ?>>Late</option><option value="excused" <?= $modalAttendanceStatus === 'excused' ? 'selected' : '' ?>>Excused</option></select></div><div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save changes</button></div></form></div></div></div>
    <div class="modal fade" id="houseAttendanceDeleteModal-<?= e($modalAttendanceId) ?>" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-header border-0"><h5 class="modal-title text-danger">Delete Attendance</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><p class="mb-0">Delete the attendance record for <strong><?= e(trim(($modalAttendanceStudentRecord['firstName'] ?? '') . ' ' . ($modalAttendanceStudentRecord['lastName'] ?? '')) ?: ($record['studentId'] ?? 'Student')) ?></strong>?</p></div><div class="modal-footer border-0"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><form method="POST" action="<?= url('views/house-master/attendance/delete/delete.php?id=' . urlencode($modalAttendanceId)) ?>"><input type="hidden" name="id" value="<?= e($modalAttendanceId) ?>"><button type="submit" class="btn btn-danger">Delete</button></form></div></div></div></div>
<?php endforeach; ?>
<style>
.house-attendance-bulk-form {
    display: flex;
    flex: 1 1 auto;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
}

.house-attendance-bulk-form .modal-body {
    min-height: 0;
    overflow-y: auto;
}

.attendance-print-heading {
    display: none;
}

.attendance-print-only-row {
    display: none;
}

@media print {
    @page {
        margin: 15mm;
    }

    #mainSidebar,
    .topbar,
    .no-print,
    .attendance-actions-column,
    .attendance-actions-cell,
    .modal,
    .modal-backdrop {
        display: none !important;
    }

    .main-content,
    .content-wrapper {
        width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    .attendance-print-heading {
        display: block !important;
        margin-bottom: 1rem;
    }

    #houseAttendanceTableCard {
        border: 0 !important;
        box-shadow: none !important;
    }

    #houseAttendanceTableCard .table-responsive {
        overflow: visible !important;
    }

    #houseAttendanceTableCard .attendance-not-printable {
        display: none !important;
    }

    #houseAttendanceTableCard .attendance-empty-screen-row {
        display: none !important;
    }

    #houseAttendanceTableCard .attendance-print-only-row {
        display: table-row !important;
    }
}
</style>
<script>
document.querySelectorAll('#houseQuickAttendanceModal, #houseBulkAttendanceModal').forEach(function (modal) {
    modal.dataset.disableLoading = 'true';
    document.body.appendChild(modal);
});

document.querySelectorAll('.modal[data-open-on-load="true"]').forEach(function (modalElement) {
    bootstrap.Modal.getOrCreateInstance(modalElement).show();
});

document.getElementById('selectAllHouseAttendanceStudents').addEventListener('change', function () {
    document.querySelectorAll('.house-attendance-student-checkbox').forEach(function (checkbox) {
        checkbox.checked = this.checked && !checkbox.closest('tr').classList.contains('d-none');
    }, this);
});

document.getElementById('houseAttendanceExportButton').addEventListener('click', async function () {
    const button = this;
    const errorMessage = document.getElementById('houseAttendanceExportError');
    SDS.showButtonLoading(button);
    errorMessage.classList.add('d-none');
    errorMessage.textContent = '';
    try {
        const response = await fetch(button.dataset.exportUrl, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (!response.ok || !(response.headers.get('content-type') || '').includes('text/csv')) {
            throw new Error('The attendance export could not be downloaded. Please try again.');
        }
        const downloadUrl = URL.createObjectURL(await response.blob());
        const downloadLink = document.createElement('a');
        downloadLink.href = downloadUrl;
        downloadLink.download = button.dataset.filename;
        document.body.appendChild(downloadLink);
        downloadLink.click();
        downloadLink.remove();
        window.setTimeout(function () { URL.revokeObjectURL(downloadUrl); }, 1000);
    } catch (error) {
        errorMessage.textContent = error instanceof Error ? error.message : 'The attendance export could not be downloaded. Please try again.';
        errorMessage.classList.remove('d-none');
    } finally {
        SDS.hideButtonLoading(button);
    }
});
</script>
<?php require APP_ROOT . '/app/views/components/footer/footer.php'; ?>
