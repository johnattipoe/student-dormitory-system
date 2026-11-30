<?php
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

$allowedRoles = [ROLE_ADMIN, ROLE_HOUSE_MASTER, ROLE_HOUSE_MISTRESS, ROLE_STUDENT];
require APP_ROOT . '/app/middleware/RoleMiddleware/RoleMiddleware.php';

use App\Services\ExeatService;
use App\Services\HouseService;
use App\Services\StudentService;
use App\Services\BmsSmsService;

$role = current_role() ?? '';
$user = current_user() ?? [];
$userId = current_user_id();
$houseId = current_house_id();
if ($role === ROLE_SENIOR_HOUSEPARENT) {
    flash('error', 'Senior Houseparents cannot create exeat requests.');
    redirect(url('views/exeat/index.php'));
}
$isStudent = $role === ROLE_STUDENT;
$staffRoles = [ROLE_ADMIN, ROLE_HOUSE_MASTER, ROLE_HOUSE_MISTRESS];
$canCreateForStudent = in_array($role, $staffRoles, true);
$service = new ExeatService();
$studentProfile = $isStudent ? $service->studentForUser($user) : null;
$houseStudents = [];
$houseMap = [];
$studentDataMap = [];

if ($canCreateForStudent) {
    try {
        $houseStudents = ($role !== ROLE_ADMIN && $houseId)
            ? StudentService::allRecords($houseId)
            : StudentService::allRecords();
    } catch (Throwable $e) {
        $houseStudents = [];
    }

    try {
        foreach (HouseService::all() as $house) {
            $hId = (string) ($house['id'] ?? '');
            if ($hId !== '') {
                $houseMap[$hId] = (string) ($house['name'] ?? $hId);
            }
        }
    } catch (Throwable $e) {
        $houseMap = [];
    }

    foreach ($houseStudents as $student) {
        $studentId = (string) ($student['id'] ?? '');
        if ($studentId === '') {
            continue;
        }

        $studentDataMap[$studentId] = [
            'name' => trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? '')),
            'guardianPhone' => (string) ($student['guardianPhone'] ?? ''),
            'admissionNo' => (string) ($student['admissionNo'] ?? ''),
        ];
    }
}

$selectedType = sanitize($_POST['exeatType'] ?? $_GET['type'] ?? 'internal');
if (!in_array($selectedType, ['internal', 'external', 'vacation'], true)) {
    $selectedType = 'internal';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        flash('error', 'The form expired. Please refresh the page and try again.');
        redirect(url('views/exeat/create/create.php'));
    }

    $requestStudent = $studentProfile;

    if ($canCreateForStudent) {
        $selectedStudentId = sanitize($_POST['studentId'] ?? '');
        try {
            $requestStudent = $selectedStudentId !== ''
                ? StudentService::find($selectedStudentId)
                : null;
            if ($requestStudent && $role !== ROLE_ADMIN && $houseId
                && (string) ($requestStudent['houseId'] ?? '') !== (string) $houseId) {
                $requestStudent = null;
            }
        } catch (Throwable $e) {
            $requestStudent = null;
        }
    }

    if (!$requestStudent) {
        flash('error', $canCreateForStudent ? 'Please select a valid student.' : 'Student profile was not found for this account.');
        redirect(url('views/exeat/create/create.php'));
    }

    $exeatType = sanitize($_POST['exeatType'] ?? 'internal');

    $result = $service->create([
        'studentId' => (string) ($requestStudent['id'] ?? ''),
        'studentName' => trim(($requestStudent['firstName'] ?? '') . ' ' . ($requestStudent['lastName'] ?? '')),
        'houseId' => $requestStudent['houseId'] ?? null,
        'roomId' => $requestStudent['roomId'] ?? null,
        'guardianPhone' => sanitize($_POST['guardianPhone'] ?? $requestStudent['guardianPhone'] ?? ''),
        'exeatType' => $exeatType,
        'startDate' => sanitize($_POST['startDate'] ?? $_POST['date'] ?? ''),
        'endDate' => sanitize($_POST['endDate'] ?? $_POST['date'] ?? ''),
        'startTime' => sanitize($_POST['startTime'] ?? ''),
        'closeTime' => sanitize($_POST['closeTime'] ?? ''),
        'destination' => sanitize($_POST['destination'] ?? ''),
        'reason' => sanitize($_POST['reason'] ?? ''),
        'requestedBy' => $userId,
        'createdByRole' => $role,
    ]);

    if (!$result['success']) {
        flash('error', $result['message']);
    } elseif ($exeatType !== 'vacation') {
        flash('success', $result['message']);
    }
    $deferExternalSms = $result['success']
        && strtolower((string) $exeatType) === 'external'
        && in_array($role, [ROLE_HOUSE_MASTER, ROLE_HOUSE_MISTRESS], true);
    if ($deferExternalSms) {
        flash('info', 'External exeat submitted for Senior Houseparent approval. The parent/guardian will be notified when it is marked departed.');
    }

    if ($result['success'] && !$deferExternalSms) {
        // Send SMS notification to parent/guardian
        $guardianPhone = sanitize($_POST['guardianPhone'] ?? $requestStudent['guardianPhone'] ?? '');
        $appConfig = app_config();
        $smsEnabled = (string) ($appConfig['advanced']['sms_notifications'] ?? '0');
        
        // Log to file
        $logFile = APP_ROOT . '/storage/logs/sms-exeat-' . date('Y-m-d') . '.log';
        $logMsg = "[" . date('H:i:s') . "] [CREATE] SMS enabled: {$smsEnabled}, Guardian phone: " . (!empty($guardianPhone) ? substr($guardianPhone, -4, 4) : 'EMPTY') . "\n";
        @file_put_contents($logFile, $logMsg, FILE_APPEND);
        
        if ($guardianPhone !== '' && $smsEnabled === '1') {
            try {
                $smsService = new BmsSmsService();
                $studentName = trim(($requestStudent['firstName'] ?? '') . ' ' . ($requestStudent['lastName'] ?? ''));
                $exeatType = sanitize($_POST['exeatType'] ?? 'external');
                $startDate = sanitize($_POST['startDate'] ?? $_POST['date'] ?? '');
                $endDate = sanitize($_POST['endDate'] ?? $startDate);
                $destination = sanitize($_POST['destination'] ?? '');
                $reason = sanitize($_POST['reason'] ?? '');
                
                // Determine sender role label
                $roleSender = match($role) {
                    ROLE_ADMIN => 'Dormitory Administration',
                    ROLE_HOUSE_MASTER => 'House Master',
                    ROLE_HOUSE_MISTRESS => 'House Mistress',
                    ROLE_SENIOR_HOUSEPARENT => 'Senior Houseparent',
                    default => 'Dormitory Staff',
                };
                
                if ($exeatType === 'internal') {
                    $reasonStr = !empty($reason) ? " for {$reason}" : '';
                    $smsMessage = "Your ward {$studentName} has been approved for internal exeat on {$startDate}{$reasonStr} by the {$roleSender}.";
                } elseif ($exeatType === 'vacation') {
                    $smsMessage = $canCreateForStudent
                        ? "Your ward {$studentName} has been approved for vacation from {$startDate} to {$endDate} by the {$roleSender}."
                        : "Your ward {$studentName} has submitted a vacation request from {$startDate} to {$endDate} for review.";
                } else {
                    $destStr = !empty($destination) ? " to {$destination}" : '';
                    $reasonStr = !empty($reason) ? " for {$reason}" : '';
                    $smsMessage = "Your ward {$studentName} has been approved for external exeat from {$startDate} to {$endDate}{$destStr}{$reasonStr} by the {$roleSender}.";
                }
                
                $phoneSuffix = substr(preg_replace('/\D+/', '', $guardianPhone), -4);
                $logMsg = "[" . date('H:i:s') . "] [CREATE] Sending SMS to phone ending {$phoneSuffix}, length: " . mb_strlen($smsMessage) . "\n";
                @file_put_contents($logFile, $logMsg, FILE_APPEND);
                
                $smsResult = $smsService->send($guardianPhone, $smsMessage);
                
                if ($smsResult['success']) {
                    $campaignId = (string) ($smsResult['campaign_id'] ?? '');
                    $logMsg = "[" . date('H:i:s') . "] [CREATE] SMS ACCEPTED BY PROVIDER; campaign ID: " . ($campaignId !== '' ? $campaignId : 'not returned') . "; delivery not confirmed\n";
                    @file_put_contents($logFile, $logMsg, FILE_APPEND);
                    $confirmationMessage = $exeatType === 'vacation'
                        ? ($canCreateForStudent
                            ? 'Vacation created successfully. The SMS provider accepted the notification request, but delivery to the parent/guardian is not confirmed.'
                            : 'Vacation request submitted successfully. The SMS provider accepted the notification request, but delivery to the parent/guardian is not confirmed.')
                        : 'Exeat created successfully. The SMS provider accepted the notification request, but delivery to the parent/guardian is not confirmed.';
                    if ($campaignId !== '') {
                        $confirmationMessage .= ' SMS campaign ID: ' . $campaignId . '; check its delivery report with BMS Africa.';
                    }
                    flash('info', $confirmationMessage);
                } else {
                    $logMsg = "[" . date('H:i:s') . "] [CREATE] SMS RESULT UNKNOWN/FAILED: " . ($smsResult['message'] ?? 'Unknown error') . "\n";
                    @file_put_contents($logFile, $logMsg, FILE_APPEND);
                    flash('warning', ($exeatType === 'vacation'
                        ? ($canCreateForStudent ? 'Vacation created successfully' : 'Vacation request submitted successfully')
                        : 'Exeat created successfully') . ', but SMS delivery could not be confirmed: ' . ($smsResult['message'] ?? 'Unknown error') . ' Do not submit again just to retry the SMS; that may create a duplicate vacation record.');
                }
            } catch (Throwable $e) {
                $logMsg = "[" . date('H:i:s') . "] [CREATE] ✗ ERROR: " . $e->getMessage() . "\n";
                @file_put_contents($logFile, $logMsg, FILE_APPEND);
                flash('warning', ($exeatType === 'vacation'
                    ? ($canCreateForStudent ? 'Vacation created successfully' : 'Vacation request submitted successfully')
                    : 'Exeat created successfully') . ', but SMS delivery could not be confirmed: ' . $e->getMessage() . ' Do not submit again just to retry the SMS; that may create a duplicate vacation record.');
            }
        } elseif ($guardianPhone === '' && $smsEnabled === '1') {
            $logMsg = "[" . date('H:i:s') . "] [CREATE] ⚠ No guardian phone for student " . ($requestStudent['id'] ?? 'UNKNOWN') . "\n";
            @file_put_contents($logFile, $logMsg, FILE_APPEND);
            flash('info', $exeatType === 'vacation'
                ? 'Vacation created successfully, but no parent/guardian phone number is on file, so no SMS was sent.'
                : 'Exeat created successfully. No guardian phone number was found to send SMS notification.');
        } elseif ($guardianPhone !== '' && $smsEnabled !== '1') {
            $logMsg = "[" . date('H:i:s') . "] [CREATE] ⚠ SMS notifications disabled in app settings\n";
            @file_put_contents($logFile, $logMsg, FILE_APPEND);
            if ($exeatType === 'vacation') {
                flash('info', 'Vacation created successfully, but SMS notifications are disabled in app settings, so no message was sent to the parent/guardian.');
            }
        } elseif ($exeatType === 'vacation') {
            flash('info', 'Vacation created successfully, but no SMS was sent because notifications are disabled and no parent/guardian phone number is available.');
        }
        
        redirect(url('views/exeat/index.php'));
    }
}

$dashboardHref = match ($role) {
    ROLE_ADMIN => 'views/admin/dashboard.php',
    ROLE_STUDENT => 'views/student/dashboard/index.php',
    ROLE_SENIOR_HOUSEPARENT => 'views/senior-houseparent/dashboard/index.php',
    default => 'views/house-master/dashboard/index.php',
};
$pageTitle = $selectedType === 'vacation'
    ? ($canCreateForStudent ? 'Create Vacation' : 'Request Vacation')
    : ($canCreateForStudent ? 'Create Exeat' : 'Request Exeat');
$navItems = [
    ['icon' => 'bi-speedometer2', 'label' => 'Dashboard', 'href' => url($dashboardHref)],
    ['icon' => 'bi-calendar2-week', 'label' => 'Exeat', 'href' => url('views/exeat/index.php'), 'active' => true],
];

require APP_ROOT . '/app/views/components/header/header.php';
require APP_ROOT . '/app/views/components/sidebar/sidebar.php';
?>
<style>
.exeat-page-hero {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1rem;
    margin-bottom: 1.25rem;
    padding: 1.35rem 1.4rem;
    border: 1px solid rgba(37, 99, 235, 0.14);
    border-radius: 20px;
    background: linear-gradient(135deg, #eff6ff 0%, #eef2ff 45%, #ecfeff 100%);
    box-shadow: 0 12px 28px rgba(37, 99, 235, 0.08);
}
.exeat-page-hero .title-wrap {
    display: flex;
    align-items: center;
    gap: 0.9rem;
}
.exeat-page-hero .title-icon {
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    border-radius: 16px;
    color: #fff;
    background: linear-gradient(135deg, #2563eb, #7c3aed 60%, #06b6d4);
    box-shadow: 0 14px 30px rgba(37, 99, 235, 0.22);
    font-size: 1.4rem;
}
.exeat-page-hero h4 {
    margin: 0;
    color: #172554;
    font-weight: 900;
    letter-spacing: -0.02em;
}
.exeat-page-hero p {
    margin: .2rem 0 0;
    color: #64748b;
    font-size: 0.95rem;
}
.exeat-page-hero .btn {
    min-height: 38px;
    border-radius: 10px;
    font-weight: 700;
}
.exeat-create-form .nav-pills .nav-link {
    border-radius: 10px;
    font-size: 0.9rem;
    padding: 0.7rem 1rem;
}
.exeat-create-form .nav-pills .nav-link.active {
    box-shadow: 0 2px 8px rgba(13, 110, 253, 0.18);
}
.exeat-create-form .form-control,
.exeat-create-form .form-select,
.exeat-create-form .input-group-text {
    min-height: 42px;
}
.exeat-create-form .card-body {
    padding: 1.25rem 1.5rem;
}
.exeat-create-form .alert {
    margin-bottom: 1rem;
}
.exeat-create-form .btn {
    min-height: 38px;
}
</style>
<div class="main-content">
    <?php require APP_ROOT . '/app/views/components/navbar/navbar.php'; ?>
    <div class="content-wrapper">
        <?php require APP_ROOT . '/app/views/components/alerts/alerts.php'; ?>

        <div class="exeat-page-hero">
            <div class="title-wrap">
                <span class="title-icon"><i class="bi bi-calendar2-plus"></i></span>
                <div>
                    <h4 id="exeatPageTitle"><?= e($pageTitle) ?></h4>
                    <p><?= $canCreateForStudent ? 'Issue an internal pass, external exeat, or vacation request for students' : 'Submit your dormitory exeat request' ?></p>
                </div>
            </div>
            <a href="<?= url('views/exeat/index.php') ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i>Back to Exeat List
            </a>
        </div>

        <div class="card stat-card shadow-sm border-0 exeat-create-form" style="width: 100%; max-width: none;">
            <div class="card-header bg-white py-3">
                <ul class="nav nav-pills card-header-pills" id="exeatTypeTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $selectedType === 'internal' ? 'active' : '' ?>" id="internal-tab" data-bs-toggle="pill" data-bs-target="#internal-form" type="button" role="tab" aria-selected="<?= $selectedType === 'internal' ? 'true' : 'false' ?>" onclick="setType('internal')">
                            <i class="bi bi-clock-history me-1"></i>Internal Exeat (Start &amp; Close Time)
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $selectedType === 'external' ? 'active' : '' ?>" id="external-tab" data-bs-toggle="pill" data-bs-target="#external-form" type="button" role="tab" aria-selected="<?= $selectedType === 'external' ? 'true' : 'false' ?>" onclick="setType('external')">
                            <i class="bi bi-calendar2-range me-1"></i>External Exeat (Start &amp; End Date)
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link <?= $selectedType === 'vacation' ? 'active' : '' ?>" id="vacation-tab" data-bs-toggle="pill" data-bs-target="#vacation-form" type="button" role="tab" aria-selected="<?= $selectedType === 'vacation' ? 'true' : 'false' ?>" onclick="setType('vacation')">
                            <i class="bi bi-sun me-1"></i>Vacation
                        </button>
                    </li>
                </ul>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="<?= url('views/exeat/create/create.php') ?>" class="exeat-create-form-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="exeatType" id="selectedExeatType" value="<?= e($selectedType) ?>">

                    <?php if ($canCreateForStudent): ?>
                        <div id="studentSelectorSection" class="mb-4">
                            <label class="form-label fw-semibold">Select Student <span class="text-danger">*</span></label>
                            <div class="student-search-wrap">
                                <i class="bi bi-search search-icon"></i>
                                <input type="text" id="studentSearchInput" class="form-control student-search-input" list="studentOptions" placeholder="Search student by name or admission number..." aria-label="Search student" autocomplete="off" required <?= empty($houseStudents) ? 'disabled' : '' ?>>
                                <datalist id="studentOptions">
                                    <?php foreach ($houseStudents as $student): ?>
                                        <?php
                                        $optionStudentId = (string) ($student['id'] ?? '');
                                        $studentName = trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''));
                                        $sHouseId = (string) ($student['houseId'] ?? '');
                                        $sHouseName = $sHouseId !== '' ? ($houseMap[$sHouseId] ?? $sHouseId) : '';
                                        ?>
                                        <?php if ($optionStudentId !== ''): ?>
                                            <option value="<?= e(($studentName !== '' ? $studentName : 'Unnamed student') . ' (' . ($student['admissionNo'] ?? $student['studentId'] ?? $optionStudentId) . ')' . ($sHouseName ? ' - ' . $sHouseName : '')) ?>" data-student-id="<?= e($optionStudentId) ?>"></option>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </datalist>
                                <input type="hidden" name="studentId" id="studentId" required>
                            </div>
                        </div>

                        <div id="studentContactBox" class="alert alert-light border mb-4 d-none">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <div class="small text-muted text-uppercase fw-semibold">Selected student</div>
                                    <div class="fw-bold" id="studentContactName">—</div>
                                </div>
                                <div class="text-end">
                                    <div class="small text-muted text-uppercase fw-semibold">Parent / Guardian</div>
                                    <div id="studentContactPhone" class="fw-semibold">—</div>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Internal Exeat Section -->
                    <div id="internalFields" class="<?= $selectedType !== 'internal' ? 'd-none' : '' ?>">
                        <div class="alert alert-info small mb-3">
                            <i class="bi bi-info-circle-fill me-1"></i>
                            <strong>Internal Exeat:</strong> Single-day pass with specific time to start and time to close/return.
                        </div>

                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Date <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="bi bi-calendar-event"></i></span>
                                    <input type="date" name="date" class="form-control" value="<?= e(date('Y-m-d')) ?>" min="<?= e(date('Y-m-d')) ?>">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Time to Start <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="bi bi-alarm"></i></span>
                                    <input type="time" name="startTime" class="form-control" value="08:00">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Time to Close / Return <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="bi bi-clock-fill text-danger"></i></span>
                                    <input type="time" name="closeTime" class="form-control" value="17:00">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- External Exeat Section -->
                    <div id="externalFields" class="<?= $selectedType === 'internal' ? 'd-none' : '' ?>">
                        <div class="alert alert-primary small mb-3">
                            <i class="bi bi-info-circle-fill me-1"></i>
                            <span id="externalDescription" class="<?= $selectedType === 'vacation' ? 'd-none' : '' ?>"><strong>External Exeat:</strong> Multi-day off-campus pass with start date and end date.</span>
                            <span id="vacationDescription" class="<?= $selectedType === 'vacation' ? '' : 'd-none' ?>"><strong>Vacation:</strong> Multi-day vacation request with start date and expected return date.</span>
                        </div>

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Start Date <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="bi bi-calendar-check"></i></span>
                                    <input type="date" name="startDate" class="form-control" value="<?= e(date('Y-m-d')) ?>" min="<?= e(date('Y-m-d')) ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">End Date <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <span class="input-group-text bg-white"><i class="bi bi-calendar-x"></i></span>
                                    <input type="date" name="endDate" class="form-control" value="<?= e(date('Y-m-d', strtotime('+1 day'))) ?>" min="<?= e(date('Y-m-d')) ?>">
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Common Fields -->
                    <div class="row g-3 mt-1">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Destination Address / Location</label>
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="bi bi-geo-alt"></i></span>
                                <input name="destination" class="form-control" placeholder="Where will the student be going?">
                            </div>
                        </div>

                        <div id="guardianPhoneSection" class="col-12 <?= $selectedType === 'internal' ? 'd-none' : '' ?>">
                            <label class="form-label fw-semibold">Parent / Guardian Phone Number <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-white"><i class="bi bi-telephone"></i></span>
                                <input type="tel" name="guardianPhone" id="guardianPhone" class="form-control" value="<?= e($requestStudent['guardianPhone'] ?? '') ?>" placeholder="e.g. +233 24 000 0000" <?= $selectedType === 'internal' ? '' : 'required' ?>>
                            </div>
                            <small id="guardianPhoneHint" class="text-muted">This will be filled from the selected student's registered parent contact when available.</small>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold">Reason <span class="text-danger">*</span></label>
                            <textarea name="reason" id="reasonField" class="form-control" rows="4" required placeholder="Provide clear explanation for the exeat request..." <?= $selectedType === 'vacation' ? 'readonly' : '' ?>><?= $selectedType === 'vacation' ? 'Vacation' : '' ?></textarea>
                            <small id="reasonHint" class="text-muted"><?= $selectedType === 'vacation' ? 'Vacation reason is fixed.' : 'Provide a clear explanation for the exeat request.' ?></small>
                        </div>
                    </div>

                    <div class="mt-4 pt-3 border-top d-flex justify-content-end gap-2">
                        <a href="<?= url('views/exeat/index.php') ?>" class="btn btn-outline-secondary">Cancel</a>
                        <button type="submit" class="btn btn-primary" id="submitBtn" <?= ($canCreateForStudent && empty($houseStudents)) ? 'disabled' : '' ?>>
                            <i class="bi bi-send me-1"></i><span id="submitButtonLabel"><?= $pageTitle ?></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
const studentData = <?php echo json_encode($studentDataMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
const canCreateForStudent = <?= $canCreateForStudent ? 'true' : 'false' ?>;

function setType(type) {
    document.getElementById('selectedExeatType').value = type;
    ['internal', 'external', 'vacation'].forEach(function (typeName) {
        const tab = document.getElementById(typeName + '-tab');
        if (tab) {
            const active = typeName === type;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        }
    });
    const internalFields = document.getElementById('internalFields');
    const externalFields = document.getElementById('externalFields');
    const studentSelectorSection = document.getElementById('studentSelectorSection');
    const guardianPhoneSection = document.getElementById('guardianPhoneSection');
    const externalDescription = document.getElementById('externalDescription');
    const vacationDescription = document.getElementById('vacationDescription');
    const reasonInput = document.getElementById('reasonField');
    const reasonHint = document.getElementById('reasonHint');
    const pageTitle = document.getElementById('exeatPageTitle');
    const submitButtonLabel = document.getElementById('submitButtonLabel');
    const guardianPhoneInput = document.getElementById('guardianPhone');

    if (reasonInput && type === 'vacation') {
        if (!reasonInput.readOnly) {
            reasonInput.dataset.previousReason = reasonInput.value;
        }
        reasonInput.value = 'Vacation';
        reasonInput.readOnly = true;
    } else if (reasonInput && reasonInput.readOnly) {
        reasonInput.value = reasonInput.dataset.previousReason || '';
        delete reasonInput.dataset.previousReason;
        reasonInput.readOnly = false;
    }
    if (guardianPhoneInput) guardianPhoneInput.required = type !== 'internal';
    updateStudentDetails();
    
    if (type === 'internal') {
        internalFields.classList.remove('d-none');
        externalFields.classList.add('d-none');
        if (studentSelectorSection) studentSelectorSection.classList.remove('d-none');
        if (guardianPhoneSection) guardianPhoneSection.classList.add('d-none');
    } else {
        internalFields.classList.add('d-none');
        externalFields.classList.remove('d-none');
        if (studentSelectorSection) studentSelectorSection.classList.remove('d-none');
        if (guardianPhoneSection) guardianPhoneSection.classList.remove('d-none');
    }

    if (externalDescription) externalDescription.classList.toggle('d-none', type !== 'external');
    if (vacationDescription) vacationDescription.classList.toggle('d-none', type !== 'vacation');
    if (reasonHint) {
        reasonHint.textContent = type === 'vacation'
            ? 'Vacation reason is fixed.'
            : 'Provide a clear explanation for the exeat request.';
    }
    const title = type === 'vacation'
        ? (canCreateForStudent ? 'Create Vacation' : 'Request Vacation')
        : (canCreateForStudent ? 'Create Exeat' : 'Request Exeat');
    if (pageTitle) pageTitle.textContent = title;
    if (submitButtonLabel) submitButtonLabel.textContent = title;
}

function updateStudentDetails() {
    const studentIdInput = document.getElementById('studentId');
    const guardianPhoneInput = document.getElementById('guardianPhone');
    const studentContactBox = document.getElementById('studentContactBox');
    const studentContactName = document.getElementById('studentContactName');
    const studentContactPhone = document.getElementById('studentContactPhone');
    const guardianPhoneHint = document.getElementById('guardianPhoneHint');

    if (!studentIdInput || !guardianPhoneInput) return;

    const studentId = studentIdInput.value;
    const student = studentData[studentId] || null;
    const guardianPhone = student && student.guardianPhone ? student.guardianPhone : '';

    if (guardianPhoneInput.dataset.studentId !== studentId) {
        guardianPhoneInput.value = guardianPhone;
        guardianPhoneInput.dataset.studentId = studentId;
    }

    if (studentContactBox) {
        if (student && studentId && document.getElementById('selectedExeatType').value !== 'internal') {
            const name = student.name || 'Student';
            const phone = guardianPhone || 'No parent/guardian number on file';
            studentContactName.textContent = name;
            studentContactPhone.textContent = phone;
            studentContactBox.classList.remove('d-none');
        } else {
            studentContactBox.classList.add('d-none');
        }
    }

    if (guardianPhoneHint) {
        guardianPhoneHint.textContent = guardianPhone
            ? 'Using the selected student\'s registered parent/guardian phone number.'
            : 'No parent/guardian phone number is registered for this student.';
    }
}

function setupStudentSearch() {
    const searchInput = document.getElementById('studentSearchInput');
    const studentIdInput = document.getElementById('studentId');
    const studentOptions = document.querySelectorAll('#studentOptions option');

    if (!searchInput || !studentIdInput) return;

    searchInput.addEventListener('input', function () {
        const selectedOption = Array.from(studentOptions).find(option => option.value === this.value);
        studentIdInput.value = selectedOption ? selectedOption.dataset.studentId : '';
        updateStudentDetails();
    });
}

window.addEventListener('DOMContentLoaded', function () {
    updateStudentDetails();
    setupStudentSearch();

    const createForm = document.querySelector('.exeat-create-form-body');
    if (createForm) {
        createForm.addEventListener('submit', function () {
            if (document.getElementById('selectedExeatType').value === 'vacation' && window.SDS?.toast) {
                window.SDS.toast('info', canCreateForStudent
                    ? 'Creating vacation...'
                    : 'Submitting vacation request...');
            }
        });
    }
});
</script>
<?php require APP_ROOT . '/app/views/components/footer/footer.php'; ?>
