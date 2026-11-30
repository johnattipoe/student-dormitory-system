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

$allowedRoles = [ROLE_NURSE];
require APP_ROOT . '/app/middleware/RoleMiddleware/RoleMiddleware.php';

use App\Services\MedicalService;
use App\Services\StudentService;

$medicalService = new MedicalService();
$nurseMedicalStudents = [];
$nurseMedicalLazyStudentOptions = true;
$nurseMedicalModalId = 'nurseMedicalRecordCreate';
$nurseMedicalReturnTo = 'records';
$nurseMedicalSelectedStudentId = '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = max(1, min(150, (int) ($_GET['limit'] ?? app_config()['pagination_per_page'] ?? 25)));
$studentMap = [];
$studentLabel = static function (array $record) use (&$studentMap): string {
    $studentId = (string) ($record['studentId'] ?? '');
    return $studentId !== '' && isset($studentMap[$studentId])
        ? $studentMap[$studentId]['name'] . ' (' . $studentMap[$studentId]['admissionNo'] . ')'
        : ($studentId !== '' ? $studentId : 'Not linked');
};
$totalRecords = $medicalService->count();
$criticalRecords = $medicalService->countBySeverity('severe')
    + $medicalService->countBySeverity('critical')
    + $medicalService->countBySeverity('emergency');
$moderateRecords = $medicalService->countBySeverity('moderate');
$routineRecords = $medicalService->countBySeverity('normal')
    + $medicalService->countBySeverity('minor')
    + $medicalService->countBySeverity('routine')
    + $medicalService->countBySeverity('mild');
$totalPages = max(1, (int) ceil($totalRecords / $limit));
$page = min($page, $totalPages);
$records = $medicalService->page($limit, ($page - 1) * $limit);
$studentIds = array_values(array_unique(array_filter(array_map(
    static fn(array $record): string => trim((string) ($record['studentId'] ?? '')),
    $records
))));
foreach (StudentService::forIds($studentIds) as $student) {
    $studentId = trim((string) ($student['id'] ?? ''));
    if ($studentId !== '') {
        $studentName = trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''));
        $studentMap[$studentId] = [
            'name' => $studentName !== '' ? $studentName : 'Unnamed student',
            'admissionNo' => $student['admissionNo'] ?? $student['studentId'] ?? $studentId,
        ];
    }
}

$pageTitle = 'Medical Records';
$navItems = [
    ['icon' => 'bi-speedometer2', 'label' => 'Dashboard', 'href' => url('views/nurse/dashboard/dashboard.php')],
    ['icon' => 'bi-people', 'label' => 'Students', 'href' => url('views/nurse/students/students.php')],
    ['icon' => 'bi-journal-medical', 'label' => 'Medical Records', 'href' => url('views/nurse/medical-records/medical-records.php'), 'active' => true],
    ['icon' => 'bi-exclamation-triangle', 'label' => 'Emergency Cases', 'href' => url('views/nurse/emergency-cases/emergency-cases.php')],
    ['icon' => 'bi-bell', 'label' => 'Notifications', 'href' => url('views/nurse/notifications/notifications.php')],
];

require APP_ROOT . '/app/views/components/header/header.php';
require APP_ROOT . '/app/views/components/sidebar/sidebar.php';
?>
<div class="main-content">
    <?php require APP_ROOT . '/app/views/components/navbar/navbar.php'; ?>
    <?php require APP_ROOT . '/app/views/components/alerts/alerts.php'; ?>

    <div class="content-wrapper">

        <!-- Page Hero -->
        <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
            <div>
                <h4 class="mb-1 fw-bold text-dark">
                    <i class="bi bi-heart-pulse-fill text-danger me-2"></i>Campus Sickbay Clinical Records
                </h4>
                <p class="text-muted mb-0">Track diagnoses, prescriptions, treatment progress, and severity classifications</p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" class="btn btn-outline-success btn-sm" data-bs-toggle="modal" data-bs-target="#nurseMedicalRecordImport">
                    <i class="bi bi-file-earmark-arrow-up me-1"></i> Upload CSV/Excel
                </button>
                <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#nurseMedicalRecordCreate">
                    <i class="bi bi-plus-lg me-1"></i> New Health Record
                </button>
            </div>
        </div>

        <!-- KPI Cards -->
        <div class="row g-3 mb-4">
            <div class="col-sm-6 col-lg-3">
                <div class="card stat-card h-100 p-3 border-start border-4 border-primary shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Total Logs</span>
                            <h3 class="fw-bold my-1 text-primary"><?= e((string) $totalRecords) ?></h3>
                            <span class="small text-muted">Clinic attendances</span>
                        </div>
                        <div class="rounded-3 bg-primary bg-opacity-10 p-2 text-primary"><i class="bi bi-journal-medical fs-4"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="card stat-card h-100 p-3 border-start border-4 border-danger shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Critical / Emergency</span>
                            <h3 class="fw-bold my-1 text-danger"><?= e((string) $criticalRecords) ?></h3>
                            <span class="small text-muted">Immediate care needed</span>
                        </div>
                        <div class="rounded-3 bg-danger bg-opacity-10 p-2 text-danger"><i class="bi bi-exclamation-octagon fs-4"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="card stat-card h-100 p-3 border-start border-4 border-warning shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Moderate Cases</span>
                            <h3 class="fw-bold my-1 text-warning"><?= e((string) $moderateRecords) ?></h3>
                            <span class="small text-muted">Under observation</span>
                        </div>
                        <div class="rounded-3 bg-warning bg-opacity-10 p-2 text-warning"><i class="bi bi-bandaid fs-4"></i></div>
                    </div>
                </div>
            </div>

            <div class="col-sm-6 col-lg-3">
                <div class="card stat-card h-100 p-3 border-start border-4 border-success shadow-sm">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="text-muted small text-uppercase fw-semibold">Routine Care</span>
                            <h3 class="fw-bold my-1 text-success"><?= e((string) $routineRecords) ?></h3>
                            <span class="small text-muted">Mild ailments</span>
                        </div>
                        <div class="rounded-3 bg-success bg-opacity-10 p-2 text-success"><i class="bi bi-check2-circle fs-4"></i></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Medical Records Table Card -->
        <div class="card stat-card shadow-sm border-0">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h6 class="mb-0 fw-bold"><i class="bi bi-journal-medical me-2 text-danger"></i>Clinical Attendance Records</h6>
                <small class="text-muted">Showing <?= e((string) $totalRecords) ?> entries</small>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 data-table w-100">
                        <thead class="table-light">
                            <tr>
                                <th>Resident Student</th>
                                <th>Clinical Diagnosis</th>
                                <th>Treatment &amp; Prescriptions</th>
                                <th>Severity</th>
                                <th>Visit Date</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($records)): ?>
                                <?php foreach ($records as $record): ?>
                                    <?php 
                                    $severity = strtolower((string) ($record['severity'] ?? 'normal'));
                                    $sBadge = match(true) {
                                        in_array($severity, ['severe', 'critical', 'emergency'], true) => 'bg-danger',
                                        $severity === 'moderate' => 'bg-warning text-dark',
                                        default => 'bg-success',
                                    };
                                    $rId = (string) ($record['id'] ?? '');
                                    ?>
                                    <tr>
                                        <td><strong class="text-dark"><?= e($studentLabel($record)) ?></strong></td>
                                        <td><?= e($record['diagnosis'] ?? 'Not recorded') ?></td>
                                        <td><small class="text-muted"><?= e($record['treatment'] ?? 'Not recorded') ?></small></td>
                                        <td><span class="badge <?= $sBadge ?>"><?= ucfirst(e($severity ?: 'normal')) ?></span></td>
                                        <td><small class="text-muted"><?= e($record['createdAt'] ?? '—') ?></small></td>
                                        <td class="text-end">
                                            <?php if ($rId !== ''): ?>
                                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#nurseRecordEdit-<?= e($rId) ?>" title="Edit Record">
                                                    <i class="bi bi-pencil me-1"></i> Edit
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted small">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">No medical records registered.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php $paginationBaseUrl = url('views/nurse/medical-records/medical-records.php'); require APP_ROOT . '/app/views/components/pagination/pagination.php'; ?>
            </div>
        </div>

    </div>
</div>
<?php require __DIR__ . '/../components/medical-record-modal.php'; ?>
<div class="modal fade" id="nurseMedicalRecordImport" tabindex="-1" aria-hidden="true" data-open-on-load="<?= !empty($_GET['openImportModal']) ? 'true' : 'false' ?>">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" enctype="multipart/form-data" action="<?= url('views/nurse/medical-records/bulk-import.php') ?>" class="nurse-modal-form">
                <input type="hidden" name="action" value="import_records">
                <input type="hidden" name="returnToMedicalRecords" value="1">
                <div class="modal-header"><h5 class="modal-title">Import Medical Records</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <p class="text-muted">Upload a CSV or XLSX file with StudentId, Diagnosis, Treatment, Notes, and Severity columns.</p>
                    <label class="form-label">CSV or XLSX file</label>
                    <input type="file" name="records_file" class="form-control" accept=".csv,.xlsx" required>
                    <a class="btn btn-link px-0 mt-2" href="<?= url('views/nurse/medical-records/bulk-import.php?download_template=1') ?>"><i class="bi bi-download me-1"></i>Download import template</a>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="bi bi-cloud-arrow-up me-1"></i>Upload and import</button></div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('nurseMedicalRecordImport');
    if (modal && modal.dataset.openOnLoad === 'true') {
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }
});
</script>
<?php foreach ($records as $record): ?>
    <?php
    $modalRecordId = (string) ($record['id'] ?? '');
    if ($modalRecordId === '') continue;
    ?>
    <div class="modal fade" id="nurseRecordEdit-<?= e($modalRecordId) ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" action="<?= url('views/nurse/edit-record/edit-record.php?id=' . urlencode($modalRecordId)) ?>">
                    <div class="modal-header">
                        <h5 class="modal-title">Edit Medical Record</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="id" value="<?= e($modalRecordId) ?>">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Diagnosis</label>
                                <input type="text" name="diagnosis" class="form-control" value="<?= e($record['diagnosis'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Treatment</label>
                                <input type="text" name="treatment" class="form-control" value="<?= e($record['treatment'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Severity</label>
                                <select name="severity" class="form-select">
                                    <?php foreach (['normal', 'moderate', 'critical'] as $severityOption): ?>
                                        <option value="<?= e($severityOption) ?>" <?= strtolower((string) ($record['severity'] ?? 'normal')) === $severityOption ? 'selected' : '' ?>><?= e(ucfirst($severityOption)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Notes</label>
                                <textarea name="notes" class="form-control" rows="5"><?= e($record['notes'] ?? '') ?></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endforeach; ?>
<?php require APP_ROOT . '/app/views/components/footer/footer.php'; ?>
