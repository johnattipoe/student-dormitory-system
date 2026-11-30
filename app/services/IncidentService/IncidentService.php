<?php

namespace App\Services;

class IncidentService
{
    private FirebaseService $firebase;

    private string $collection = 'incidents';

    public function __construct()
    {
        $this->firebase = FirebaseService::getInstance();
    }

    public function all(int $limit = 150): array
    {
        try {
            return $this->firebase->getCollection(
                $this->collection,
                [],
                $limit
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function find(?string $id): ?array
    {
        if (!$id) {
            return null;
        }

        try {
            return $this->firebase->getDocument(
                $this->collection,
                $id
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function findForHouse(?string $id, ?string $houseId): ?array
    {
        $id = trim((string) $id);
        $houseId = trim((string) $houseId);
        if ($id === '' || $houseId === '') {
            return null;
        }

        $incident = $this->find($id);
        if ($incident === null || empty($incident['studentId'])) {
            return null;
        }

        try {
            $studentId = (string) $incident['studentId'];
            $student = $this->firebase->getDocument('students', $studentId);
            if ($student !== null) {
                $studentHouseId = (string) (
                    $student['houseId']
                    ?? $student['house_id']
                    ?? $student['assignedHouseId']
                    ?? $student['assigned_house_id']
                    ?? ''
                );
                if ($studentHouseId === $houseId) {
                    return $incident;
                }
            }

            $students = $this->firebase->getCollection(
                'students',
                [['houseId', '=', $houseId]]
            );
            foreach ($students as $student) {
                $studentId = (string) ($student['studentId'] ?? $student['id'] ?? '');
                if ($studentId !== '' && $studentId === (string) $incident['studentId']) {
                    return $incident;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    public function findForStudent(?string $id, ?string $studentId): ?array
    {
        $studentId = trim((string) $studentId);
        if ($studentId === '') {
            return null;
        }

        $incident = $this->find($id);
        return $incident !== null && (string) ($incident['studentId'] ?? '') === $studentId
            ? $incident
            : null;
    }

    public function create(array $data): array
    {
        try {

            if (empty($data['title'])) {
                return [
                    'success' => false,
                    'message' => 'Incident title is required.'
                ];
            }

            $id = $this->firebase->addDocument(
                $this->collection,
                [
                    'title' => $data['title'],
                    'description' => $data['description'] ?? '',
                    'type' => $data['type'] ?? 'other',
                    'studentId' => $data['studentId'] ?? null,
                    'priority' => $data['priority'] ?? 'medium',
                    'status' => 'open',
                    'reportedBy' => $data['reportedBy'] ?? null,
                    'reportedByName' => $data['reportedByName'] ?? (function_exists('current_user') ? (current_user()['name'] ?? '') : ''),
                    'reportedAt' => $data['reportedAt'] ?? date('c')
                ]
            );

            return [
                'success' => true,
                'message' => 'Incident reported successfully.',
                'id' => $id
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to report incident.'
            ];
        }
    }

    public function update(string $id, array $data): array
    {
        try {

            $allowedFields = ['title', 'description', 'type', 'priority', 'status', 'resolvedAt'];
            $updates = array_intersect_key($data, array_flip($allowedFields));
            if (!$updates) {
                return ['success' => false, 'message' => 'No incident changes supplied.'];
            }
            $this->firebase->updateDocument($this->collection, $id, $updates);

            return [
                'success' => true,
                'message' => 'Incident updated successfully.'
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to update incident.'
            ];
        }
    }

    public function deleteForStudent(string $id, ?string $studentId): array
    {
        if (!$studentId || !$this->findForStudent($id, $studentId)) {
            return [
                'success' => false,
                'message' => 'Incident not found.'
            ];
        }

        try {
            $this->firebase->deleteDocument($this->collection, $id);
            return [
                'success' => true,
                'message' => 'Incident deleted successfully.'
            ];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to delete incident.'
            ];
        }
    }

    public function resolve(string $id): array
    {
        return $this->update(
            $id,
            [
                'status' => 'resolved',
                'resolvedAt' => date('c')
            ]
        );
    }

    public function count(): int
    {
        try {
            return $this->firebase->count($this->collection);
        } catch (\Throwable $e) {
            error_log('Incident count unavailable: ' . $e->getMessage());
            return 0;
        }
    }

    public function openCount(): int
    {
        try {
            return $this->firebase->count(
                $this->collection,
                [
                    ['status', '=', 'open']
                ]
            );
        } catch (\Throwable $e) {
            error_log('Open incident count unavailable: ' . $e->getMessage());
            return 0;
        }
    }

    public function highPriorityCount(): int
    {
        try {
            return $this->firebase->count(
                $this->collection,
                [[
                    'priority',
                    'in',
                    ['high', 'High', 'HIGH', 'critical', 'Critical', 'CRITICAL', 'urgent', 'Urgent', 'URGENT'],
                ]]
            );
        } catch (\Throwable $e) {
            error_log('High-priority incident count unavailable: ' . $e->getMessage());
            return 0;
        }
    }

    public function countSummary(): array
    {
        $result = [
            'total' => $this->count(),
            'open' => $this->openCount(),
            'resolved' => $this->firebase->count($this->collection, [['status', '=', 'resolved']]),
            'high' => $this->firebase->count($this->collection, [['priority', '=', 'high']]),
            'medium' => $this->firebase->count($this->collection, [['priority', '=', 'medium']]),
            'low' => $this->firebase->count($this->collection, [['priority', '=', 'low']]),
        ];

        return $result;
    }

    public function openByHouse(?string $houseId): int
    {
        if (!$houseId) {
            return 0;
        }

        try {
            $students = $this->firebase->getCollection(
                'students',
                [['houseId', '=', $houseId]]
            );

            $studentIds = [];
            foreach ($students as $student) {
                $studentId = $student['studentId'] ?? $student['id'] ?? null;
                if ($studentId) {
                    $studentIds[] = (string) $studentId;
                }
            }

            $count = 0;
            foreach (array_chunk(array_values(array_unique($studentIds)), 10) as $studentIdBatch) {
                $count += $this->firebase->count($this->collection, [
                    ['studentId', 'in', $studentIdBatch],
                    ['status', '=', 'open'],
                ]);
            }

            return $count;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function byHouse(
        ?string $houseId,
        bool $openOnly = false,
        ?array $houseStudents = null
    ): array {
        if (!$houseId) {
            return [];
        }

        try {
            $students = $houseStudents ?? $this->firebase->getCollection(
                'students',
                [['houseId', '=', $houseId]]
            );

            $studentIds = [];
            $studentNamesById = [];
            foreach ($students as $student) {
                $studentId = $student['studentId']
                    ?? $student['id']
                    ?? null;

                if ($studentId) {
                    $studentId = (string) $studentId;
                    $studentIds[] = $studentId;
                    $studentName = trim((string) ($student['firstName'] ?? '') . ' ' . (string) ($student['lastName'] ?? ''));
                    if ($studentName !== '') {
                        $studentNamesById[$studentId] = $studentName;
                        if (!empty($student['id'])) {
                            $studentNamesById[(string) $student['id']] = $studentName;
                        }
                    }
                }
            }

            $studentIds = array_values(array_unique($studentIds));
            if ($studentIds === []) {
                return [];
            }

            $result = [];
            foreach (array_chunk($studentIds, 30) as $studentIdBatch) {
                $wheres = [['studentId', 'in', $studentIdBatch]];

                $incidents = $this->firebase->getCollection(
                    $this->collection,
                    $wheres,
                    150
                );

                foreach ($incidents as $incident) {
                    if (
                        $openOnly &&
                        ($incident['status'] ?? '') !== 'open'
                    ) {
                        continue;
                    }

                    $incidentStudentId = (string) ($incident['studentId'] ?? '');
                    if (empty($incident['studentName']) && isset($studentNamesById[$incidentStudentId])) {
                        $incident['studentName'] = $studentNamesById[$incidentStudentId];
                    }

                    $result[] = $incident;
                }
            }

            return $result;

        } catch (\Throwable $e) {
            return [];
        }
    }

    public function studentIncidents(?string $studentId): array
    {
        if (!$studentId) {
            return [];
        }

        try {
            return $this->firebase->getCollection(
                $this->collection,
                [
                    ['studentId', '=', $studentId]
                ]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function recentStudentIncidents(?string $studentId, int $limit = 5): array
    {
        if (!$studentId) {
            return [];
        }

        return $this->firebase->getCollection(
            $this->collection,
            [['studentId', '=', $studentId]],
            max(1, min(50, $limit)),
            0,
            false,
            [['reportedAt', 'DESC']]
        );
    }

    public function countForStudent(?string $studentId, bool $openOnly = false): int
    {
        if (!$studentId) {
            return 0;
        }

        $wheres = [['studentId', '=', $studentId]];
        if ($openOnly) {
            $wheres[] = ['status', '=', 'open'];
        }

        return $this->firebase->count($this->collection, $wheres);
    }

    public function history(): array
    {
        return $this->all();
    }

    public static function byStudent(?string $studentId): array
    {
        if (!$studentId) {
            return [];
        }
        try {
            $service = new self();
            return $service->studentIncidents($studentId);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
