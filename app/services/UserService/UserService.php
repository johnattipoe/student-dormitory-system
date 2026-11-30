<?php

namespace App\Services;

class UserService
{
    private FirebaseService $firebase;

    private string $collection = 'users';

    public function __construct()
    {
        $this->firebase = FirebaseService::getInstance();
    }

    /**
     * Get all users.
     */
    public function all(int $limit = 150): array
    {
        return $this->firebase->getCollection($this->collection, [], $limit);
    }

    public function forIds(array $userIds, int $limit = 150): array
    {
        $limit = max(1, min(150, $limit));
        $userIds = array_values(array_unique(array_filter(array_map(
            static fn($userId): string => trim((string) $userId),
            $userIds
        ))));
        $usersById = [];

        foreach (array_chunk($userIds, 30) as $userIdBatch) {
            $remainingLimit = $limit - count($usersById);
            if ($remainingLimit <= 0) {
                break;
            }

            foreach ($this->firebase->getCollection(
                $this->collection,
                [['__name__', 'in', $userIdBatch]],
                $remainingLimit,
                0,
                false
            ) as $user) {
                $id = (string) ($user['id'] ?? '');
                if ($id !== '') {
                    $usersById[$id] = $user;
                }
            }
        }

        return array_values($usersById);
    }

    /**
     * Get one user.
     */
    public function find(?string $id): ?array
    {
        if (!$id) {
            return null;
        }

        $target = trim((string) $id);
        if ($target === '') {
            return null;
        }

        try {
            $doc = $this->firebase->getDocument($this->collection, $target);
            if ($doc) {
                return $doc;
            }
        } catch (\Throwable $e) {
            // fall through below to UID lookup
        }

        try {
            foreach (['uid', 'id', 'userId', 'firebaseUid', 'email'] as $field) {
                $matches = $this->firebase->getCollection(
                    $this->collection,
                    [[$field, '=', $target]],
                    1,
                    0,
                    false
                );

                if (!empty($matches[0])) {
                    return $matches[0];
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * Count users.
     */
    public function count(): int
    {
        try {
            return $this->firebase->count($this->collection);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Create Firebase Authentication user
     * and Firestore profile.
     */
    public function create(array $data): array
    {
        try {
            $name = trim($data['name'] ?? '');
            $email = trim($data['email'] ?? '');
            $role = trim($data['role'] ?? '');

            if (!$name || !$email || !$role) {
                return [
                    'success' => false,
                    'message' => 'Name, email and role are required.'
                ];
            }

            // Determine password: use provided or generate a temporary one
            $password = $data['password'] ?? null;
            if (empty($password)) {
                $config = require APP_ROOT . '/app/config/app/app.php';
                $defaultPassword = trim((string) ($config['default_password'] ?? 'Dorm1234'));
                $password = $defaultPassword !== '' ? $defaultPassword : $this->generateTempPassword();
            }
            if (function_exists('validate_password_policy')) {
                $passwordError = validate_password_policy((string) $password);
                if ($passwordError !== null) {
                    return ['success' => false, 'message' => $passwordError];
                }
            }

            $signup = FirebaseAuthService::signUp($email, $password);
            if (!$signup || empty($signup['uid'])) {
                return [
                    'success' => false,
                    'message' => 'Firebase Authentication could not create this account. Check its configuration and whether the email is already registered.',
                ];
            }
            $uid = $signup['uid'];

            // Write to Firestore (required, no fallback)
            $emailVerified = array_key_exists('emailVerified', $data)
                ? filter_var($data['emailVerified'], FILTER_VALIDATE_BOOLEAN)
                : true;

            $this->firebase->addDocument(
                $this->collection,
                array_filter([
                    'uid' => $uid,
                    'name' => $name,
                    'email' => $email,
                    'role' => $role,
                    'houseId' => $data['houseId'] ?? null,
                    'status' => $data['status'] ?? 'active',
                    'auth_created' => true,
                    'temp_password' => null,
                    'emailVerified' => $emailVerified,
                ], static fn($value) => $value !== null),
                $uid
            );

            return [
                'success' => true,
                'message' => 'User created successfully.',
                'uid' => $uid,
                'auth_created' => $createdViaAuth,
                'temp_password' => $password,
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to create user: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Generate a human-friendly temporary password.
     */
    private function generateTempPassword(int $length = 12): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%&*';
        $max = strlen($chars) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, $max)];
        }
        return $out;
    }

    /**
     * Update Firestore user profile.
     */
    public function update(string $id, array $data): array
    {
        try {
            unset($data['password']);
            unset($data['email']);

            $this->firebase->updateDocument(
                $this->collection,
                $id,
                $data
            );

            return [
                'success' => true,
                'message' => 'User updated successfully.'
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to update user: ' . $e->getMessage()
            ];
        }
    }

    public function updatePassword(string $id, string $newPassword, string $currentPassword): array
    {
        $passwordError = function_exists('validate_password_policy') ? validate_password_policy($newPassword) : null;
        if ($passwordError !== null) {
            return ['success' => false, 'message' => $passwordError];
        }

        $user = $this->find($id);
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '') {
            return ['success' => false, 'message' => 'User email is not available for password verification.'];
        }

        try {
            return FirebaseAuthService::changePassword($email, $currentPassword, $newPassword);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Unable to update password.'];
        }
    }

    /**
     * Delete Firestore user profile.
     */
    public function delete(string $id): array
    {
        try {
            $this->firebase->deleteDocument(
                $this->collection,
                $id
            );

            return [
                'success' => true,
                'message' => 'User deleted successfully.'
            ];

        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => 'Unable to delete user: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Get users by role.
     */
    public function byRole(string $role): array
    {
        try {
            return $this->firebase->getCollection(
                $this->collection,
                [
                    ['role', '=', $role]
                ]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function byRoles(array $roles, int $limit = 150): array
    {
        $roles = array_values(array_unique(array_filter(array_map(
            static fn($role): string => trim((string) $role),
            $roles
        ))));
        if ($roles === []) {
            return [];
        }
        if (count($roles) > 30) {
            throw new \InvalidArgumentException('Role filters exceed Firestore disjunction limits.');
        }

        try {
            return $this->firebase->getCollection(
                $this->collection,
                [['role', 'in', $roles]],
                max(1, min(150, $limit)),
                0,
                false
            );
        } catch (\Throwable $e) {
            error_log('User role query unavailable: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Get users belonging to a house.
     */
    public function byHouse(string $houseId): array
    {
        try {
            return $this->firebase->getCollection(
                $this->collection,
                [
                    ['houseId', '=', $houseId]
                ]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }
}
