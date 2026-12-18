<?php

namespace App\Services;

class ExeatService
{
    private FirebaseService $firebase;

    private string $collection = 'exeats';

    public function __construct()
    {
        $this->firebase = FirebaseService::getInstance();
    }

    public function all(int $limit = 150): array
    {
        try {
            $records = $this->firebase->getCollection($this->collection, [], $limit);
            usort($records, static fn(array $first, array $second): int => strcmp(
                (string) ($second['createdAt'] ?? ''),
                (string) ($first['createdAt'] ?? '')
            ));

            return $records;
        } catch (\Throwable $e) {
            error_log('Unable to load exeat records: ' . $e->getMessage());
            return [];
        }
    }

    public function find(?string $id): ?array
    {
        if (!$id) {
            return null;
        }

        try {
            return $this->firebase->getDocument($this->collection, $id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function create(array $data): array
    {
        $studentId = trim((string) ($data['studentId'] ?? ''));
        $submissionToken = trim((string) ($data['submissionToken'] ?? ''));
        if ($submissionToken !== '' && !preg_match('/\A[a-f0-9]{64}\z/i', $submissionToken)) {
            return ['success' => false, 'message' => 'Invalid exeat submission token.'];
        }

        $exeatType = strtolower(trim((string) ($data['exeatType'] ?? $data['type'] ?? 'external')));
        if (!in_array($exeatType, ['internal', 'external', 'vacation'], true)) {
            $exeatType = 'external';
        }

        $startDate = trim((string) ($data['startDate'] ?? $data['date'] ?? ''));
        $endDate = trim((string) ($data['endDate'] ?? $startDate));
        $startTime = trim((string) ($data['startTime'] ?? ''));
        $closeTime = trim((string) ($data['closeTime'] ?? $data['endTime'] ?? ''));
        $destination = trim((string) ($data['destination'] ?? ''));
        $reason = $exeatType === 'vacation' ? 'Vacation' : trim((string) ($data['reason'] ?? ''));

        if ($studentId === '') {
            return ['success' => false, 'message' => 'Student profile was not found for this account.'];
        }

        $typeLabel = match ($exeatType) {
            'internal' => 'Internal',
            'vacation' => 'Vacation',
            default => 'External',
        };

        if ($exeatType === 'internal') {
            if ($startDate === '' || $startTime === '' || $closeTime === '' || $reason === '') {
                return ['success' => false, 'message' => 'Date, start time, close time, and reason are required for internal exeat.'];
            }
            $endDate = $startDate;
        } else {
            if ($startDate === '' || $endDate === '' || $reason === '') {
                return ['success' => false, 'message' => 'Start date, end date, and reason are required for ' . strtolower($typeLabel) . '.'];
            }
            if ($endDate < $startDate) {
                return ['success' => false, 'message' => 'End date cannot be before the start date.'];
            }
        }

        try {
            $student = StudentService::find($studentId) ?? [];
            $createdAt = date(DATE_ATOM);
            $createdByRole = (string) ($data['createdByRole'] ?? '');
            $requestedBy = $data['requestedBy'] ?? null;
            $staffIssued = in_array($createdByRole, [
                ROLE_ADMIN,
                ROLE_HOUSE_MASTER,
                ROLE_HOUSE_MISTRESS,
                ROLE_SENIOR_HOUSEPARENT,
            ], true);
            $requiresSeniorApproval = $exeatType === 'external'
                && in_array($createdByRole, [ROLE_HOUSE_MASTER, ROLE_HOUSE_MISTRESS], true);
            $recordData = [
                'studentId' => $studentId,
                'studentName' => $data['studentName'] ?? $this->studentName($student),
                'houseId' => $data['houseId'] ?? $student['houseId'] ?? null,
                'roomId' => $data['roomId'] ?? $student['roomId'] ?? null,
                'exeatType' => $exeatType,
                'type' => $exeatType,
                'startDate' => $startDate,
                'endDate' => $endDate,
                'startTime' => $startTime,
                'closeTime' => $closeTime,
                'endTime' => $closeTime,
                'destination' => $destination,
                'reason' => $reason,
                'guardianPhone' => $data['guardianPhone'] ?? $student['guardianPhone'] ?? '',
                'status' => $staffIssued && !$requiresSeniorApproval ? 'departed' : 'pending',
                'requestedBy' => $requestedBy,
                'createdByRole' => $createdByRole !== '' ? $createdByRole : null,
                'createdAt' => $createdAt,
            ];
            if ($staffIssued && !$requiresSeniorApproval) {
                $recordData['reviewedAt'] = $createdAt;
                $recordData['reviewedBy'] = $requestedBy;
                $recordData['departedAt'] = $createdAt;
                $recordData['departedBy'] = $requestedBy;
            }
            if ($submissionToken !== '') {
                $id = hash('sha256', $submissionToken);
                if (!$this->firebase->createDocumentIfAbsent($this->collection, $id, $recordData)) {
                    return [
                        'success' => true,
                        'message' => 'This exeat was already submitted. No duplicate record or SMS was created.',
                        'id' => $id,
                        'duplicate' => true,
                    ];
                }
            } else {
                $id = $this->firebase->addDocument($this->collection, $recordData);
            }

            $message = $requiresSeniorApproval
                ? 'External exeat submitted for Senior Houseparent approval.'
                : ($staffIssued
                    ? $typeLabel . ($exeatType === 'vacation' ? ' created successfully and marked as departed.' : ' exeat issued and marked as departed.')
                    : $typeLabel . ($exeatType === 'vacation' ? ' request submitted successfully.' : ' exeat request submitted successfully.'));
            return ['success' => true, 'message' => $message, 'id' => $id];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to submit exeat request: ' . $e->getMessage()];
        }
    }

    public function update(string $id, array $data): array
    {
        if ($id === '') {
            return ['success' => false, 'message' => 'Missing exeat record reference.'];
        }

        $record = $this->find($id);
        if (!$record) {
            return ['success' => false, 'message' => 'Exeat request was not found.'];
        }

        $exeatType = strtolower(trim((string) ($data['exeatType'] ?? $data['type'] ?? $record['exeatType'] ?? 'external')));
        if (!in_array($exeatType, ['internal', 'external', 'vacation'], true)) {
            $exeatType = 'external';
        }

        $startDate = trim((string) ($data['startDate'] ?? $data['date'] ?? $record['startDate'] ?? ''));
        $endDate = trim((string) ($data['endDate'] ?? $record['endDate'] ?? $startDate));
        $startTime = trim((string) ($data['startTime'] ?? $record['startTime'] ?? ''));
        $closeTime = trim((string) ($data['closeTime'] ?? $data['endTime'] ?? $record['closeTime'] ?? ''));
        $destination = trim((string) ($data['destination'] ?? $record['destination'] ?? ''));
        $reason = $exeatType === 'vacation'
            ? 'Vacation'
            : trim((string) ($data['reason'] ?? $record['reason'] ?? ''));

        $typeLabel = match ($exeatType) {
            'internal' => 'Internal',
            'vacation' => 'Vacation',
            default => 'External',
        };

        if ($exeatType === 'internal') {
            if ($startDate === '' || $startTime === '' || $closeTime === '' || $reason === '') {
                return ['success' => false, 'message' => 'Date, start time, close time, and reason are required for internal exeat.'];
            }
            $endDate = $startDate;
        } else {
            if ($startDate === '' || $endDate === '' || $reason === '') {
                return ['success' => false, 'message' => 'Start date, end date, and reason are required for ' . strtolower($typeLabel) . '.'];
            }
            if ($endDate < $startDate) {
                return ['success' => false, 'message' => 'End date cannot be before the start date.'];
            }
        }

        $payload = [
            'exeatType' => $exeatType,
            'type' => $exeatType,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'startTime' => $startTime,
            'closeTime' => $closeTime,
            'endTime' => $closeTime,
            'destination' => $destination,
            'guardianPhone' => trim((string) ($data['guardianPhone'] ?? $record['guardianPhone'] ?? '')),
            'reason' => $reason,
            'updatedAt' => date(DATE_ATOM),
        ];

        if (!empty($data['status'])) {
            $payload['status'] = strtolower(trim((string) $data['status']));
        }

        try {
            $this->firebase->updateDocument($this->collection, $id, $payload);
            return ['success' => true, 'message' => 'Exeat request updated successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to update exeat request: ' . $e->getMessage()];
        }
    }

    public function delete(string $id): array
    {
        if ($id === '') {
            return ['success' => false, 'message' => 'Missing exeat record reference.'];
        }

        try {
            $this->firebase->deleteDocument($this->collection, $id);
            return ['success' => true, 'message' => 'Exeat request deleted successfully.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to delete exeat request: ' . $e->getMessage()];
        }
    }

    public function updateStatus(string $id, string $action, ?string $actorId = null): array
    {
        $statusMap = [
            'approve' => 'approved',
            'reject' => 'rejected',
            'depart' => 'departed',
            'return' => 'returned',
        ];

        if ($id === '') {
            return ['success' => false, 'message' => 'Missing exeat record reference.'];
        }
        if (!isset($statusMap[$action])) {
            return ['success' => false, 'message' => 'Invalid exeat action.'];
        }

        $record = $this->find($id);
        if (!$record) {
            return ['success' => false, 'message' => 'Exeat request was not found.'];
        }

        $exeatType = strtolower((string) ($record['exeatType'] ?? $record['type'] ?? 'external'));
        if ($action === 'approve' && $exeatType !== 'external') {
            return ['success' => false, 'message' => 'Only external exeats can be approved by a Senior Houseparent.'];
        }
        if ($action === 'depart' && $exeatType !== 'external') {
            return ['success' => false, 'message' => 'Only approved external exeats can be marked as departed.'];
        }

        $currentStatus = strtolower((string) ($record['status'] ?? 'pending'));
        $allowedTransitions = [
            'approve' => ['pending'],
            'reject' => ['pending'],
            'depart' => ['approved'],
            'return' => ['departed'],
        ];
        if (!in_array($currentStatus, $allowedTransitions[$action], true)) {
            return ['success' => false, 'message' => 'This request cannot be changed from ' . $currentStatus . ' using that action.'];
        }

        try {
            $newStatus = $statusMap[$action];
            $timestampField = match ($newStatus) {
                'approved', 'rejected' => 'reviewedAt',
                'departed' => 'departedAt',
                'returned' => 'returnedAt',
                default => 'updatedAt',
            };
            $actorField = match ($newStatus) {
                'approved', 'rejected' => 'reviewedBy',
                'departed' => 'departedBy',
                'returned' => 'returnedBy',
                default => 'updatedBy',
            };

            $this->firebase->updateDocument($this->collection, $id, [
                'status' => $newStatus,
                $timestampField => date(DATE_ATOM),
                $actorField => $actorId,
            ]);

            return ['success' => true, 'message' => 'Exeat request marked as ' . $newStatus . '.'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to update exeat request: ' . $e->getMessage()];
        }
    }

    public function visibleForRole(string $role, ?string $userId, ?string $houseId, ?string $studentId): array
    {
        $defaultLimit = 150;

        if ($role === \ROLE_STUDENT) {
            $records = [];

            if ($studentId) {
                $records = array_merge(
                    $records,
                    $this->firebase->getCollection(
                        $this->collection,
                        [['studentId', '=', $studentId]],
                        $defaultLimit
                    )
                );
            }

            if ($userId) {
                $records = array_merge(
                    $records,
                    $this->firebase->getCollection(
                        $this->collection,
                        [['requestedBy', '=', $userId]],
                        $defaultLimit
                    )
                );
            }

            $deduped = [];
            foreach ($records as $record) {
                $recordId = (string) ($record['id'] ?? '');
                if ($recordId !== '' && !isset($deduped[$recordId])) {
                    $deduped[$recordId] = $record;
                }
            }

            $output = array_values($deduped);
            usort($output, static fn(array $first, array $second): int => strcmp(
                (string) ($second['createdAt'] ?? ''),
                (string) ($first['createdAt'] ?? '')
            ));

            return $output;
        }

        if ($role === \ROLE_SENIOR_HOUSEPARENT && !$houseId) {
            return $this->all($defaultLimit);
        }

        if (in_array($role, [\ROLE_HOUSE_MASTER, \ROLE_HOUSE_MISTRESS, \ROLE_SENIOR_HOUSEPARENT], true)) {
            if (!$houseId) {
                return $this->all($defaultLimit);
            }

            try {
                $records = $this->firebase->getCollection(
                    $this->collection,
                    [['houseId', '=', $houseId]],
                    $defaultLimit
                );

                usort($records, static fn(array $first, array $second): int => strcmp(
                    (string) ($second['createdAt'] ?? ''),
                    (string) ($first['createdAt'] ?? '')
                ));

                return $records;
            } catch (\Throwable $e) {
                error_log('Unable to load house exeat records: ' . $e->getMessage());
                return [];
            }
        }

        return $this->all($defaultLimit);
    }

    public function studentForUser(array $user): ?array
    {
        $candidates = array_filter([
            (string) ($user['studentId'] ?? ''),
            (string) ($user['uid'] ?? ''),
            (string) ($user['id'] ?? ''),
        ]);

        foreach ($candidates as $candidate) {
            try {
                $student = StudentService::find($candidate);
                if ($student) {
                    return $student;
                }
            } catch (\Throwable $e) {
                // Try the next identifier.
            }
        }

        $email = strtolower(trim((string) ($user['email'] ?? '')));
        if ($email !== '') {
            try {
                $student = StudentService::findByEmail($email);
                if ($student) {
                    return $student;
                }
            } catch (\Throwable $e) {
                // Ignore and fallback
            }
        }

        if (!empty($user['role']) && $user['role'] === \ROLE_STUDENT) {
            $firstName = $user['firstName'] ?? $user['name'] ?? 'Student';
            $lastName = $user['lastName'] ?? '';
            return [
                'id' => (string) ($user['uid'] ?? $user['id'] ?? ''),
                'firstName' => $firstName,
                'lastName' => $lastName,
                'name' => trim($firstName . ' ' . $lastName),
                'admissionNo' => $user['admissionNo'] ?? $user['username'] ?? $user['email'] ?? '',
                'houseId' => $user['houseId'] ?? $user['house_id'] ?? null,
                'roomId' => $user['roomId'] ?? $user['room_id'] ?? null,
                'guardianPhone' => $user['guardianPhone'] ?? $user['phone'] ?? '',
            ];
        }

        return null;
    }

    public function statusCounts(array $records): array
    {
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'departed' => 0, 'returned' => 0];
        foreach ($records as $record) {
            $status = strtolower((string) ($record['status'] ?? 'pending'));
            if (!isset($counts[$status])) {
                $counts[$status] = 0;
            }
            $counts[$status]++;
        }

        return $counts;
    }

    private function studentName(array $student): string
    {
        $name = trim(($student['firstName'] ?? '') . ' ' . ($student['lastName'] ?? ''));
        return $name !== '' ? $name : (string) ($student['name'] ?? 'Unnamed student');
    }
}
