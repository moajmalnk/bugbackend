<?php
/**
 * Why: Activate/deactivate must leave an auditable trail (who, when, from→to)
 * so HR can review status flips without guessing from updated_at alone.
 */

if (!function_exists('br_ensure_user_account_status_history_schema')) {
    function br_ensure_user_account_status_history_schema(PDO $conn): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        try {
            $exists = $conn->query("SHOW TABLES LIKE 'user_account_status_history'")->rowCount() > 0;
            if (!$exists) {
                $conn->exec(
                    "CREATE TABLE IF NOT EXISTS `user_account_status_history` (
                      `id` varchar(36) NOT NULL,
                      `user_id` varchar(36) NOT NULL,
                      `action` varchar(16) NOT NULL,
                      `previous_active` tinyint(1) DEFAULT NULL,
                      `next_active` tinyint(1) NOT NULL,
                      `changed_by` varchar(36) DEFAULT NULL,
                      `note` varchar(255) DEFAULT NULL,
                      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                      PRIMARY KEY (`id`),
                      KEY `idx_uash_user_created` (`user_id`, `created_at`),
                      KEY `idx_uash_changed_by` (`changed_by`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
                );
            }
            $ready = true;
            return true;
        } catch (Throwable $e) {
            error_log('br_ensure_user_account_status_history_schema: ' . $e->getMessage());
            $ready = false;
            return false;
        }
    }
}

if (!function_exists('br_log_user_account_status_change')) {
    /**
     * @param 'activate'|'deactivate' $action
     */
    function br_log_user_account_status_change(
        PDO $conn,
        string $userId,
        string $action,
        ?int $previousActive,
        int $nextActive,
        ?string $changedBy,
        ?string $note = null
    ): void {
        if (!br_ensure_user_account_status_history_schema($conn)) {
            return;
        }
        $action = strtolower(trim($action));
        if ($action !== 'activate' && $action !== 'deactivate') {
            return;
        }
        try {
            if (!class_exists('Utils', false)) {
                @include_once __DIR__ . '/../config/utils.php';
            }
            $id = class_exists('Utils')
                ? Utils::generateUUID()
                : sprintf(
                    '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                    mt_rand(0, 0xffff),
                    mt_rand(0, 0xffff),
                    mt_rand(0, 0xffff),
                    mt_rand(0, 0x0fff) | 0x4000,
                    mt_rand(0, 0x3fff) | 0x8000,
                    mt_rand(0, 0xffff),
                    mt_rand(0, 0xffff),
                    mt_rand(0, 0xffff)
                );
            $stmt = $conn->prepare(
                'INSERT INTO user_account_status_history
                  (id, user_id, action, previous_active, next_active, changed_by, note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
            );
            $stmt->execute([
                $id,
                $userId,
                $action,
                $previousActive,
                $nextActive === 1 ? 1 : 0,
                $changedBy,
                $note !== null && $note !== '' ? mb_substr($note, 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            error_log('br_log_user_account_status_change: ' . $e->getMessage());
        }
    }
}

if (!function_exists('br_list_user_account_status_history')) {
    /**
     * @return list<array<string, mixed>>
     */
    function br_list_user_account_status_history(PDO $conn, string $userId, int $limit = 100): array
    {
        if (!br_ensure_user_account_status_history_schema($conn)) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        try {
            $avatarCols = [];
            $colsRes = $conn->query('SHOW COLUMNS FROM users');
            $userCols = [];
            if ($colsRes) {
                while ($row = $colsRes->fetch(PDO::FETCH_ASSOC)) {
                    $userCols[] = $row['Field'];
                }
            }
            $avatarSelect = in_array('avatar', $userCols, true) ? 'actor.avatar AS changed_by_avatar' : 'NULL AS changed_by_avatar';
            $roleSelect = in_array('role', $userCols, true) ? 'actor.role AS changed_by_role' : 'NULL AS changed_by_role';

            $sql = "SELECT
                      h.id,
                      h.user_id,
                      h.action,
                      h.previous_active,
                      h.next_active,
                      h.changed_by,
                      h.note,
                      h.created_at,
                      actor.username AS changed_by_username,
                      {$avatarSelect},
                      {$roleSelect}
                    FROM user_account_status_history h
                    LEFT JOIN users actor ON actor.id = h.changed_by
                    WHERE h.user_id = ?
                    ORDER BY h.created_at DESC, h.id DESC
                    LIMIT {$limit}";
            $stmt = $conn->prepare($sql);
            $stmt->execute([$userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as &$row) {
                $row['previous_active'] = $row['previous_active'] === null
                    ? null
                    : ((int) $row['previous_active'] === 1 ? 1 : 0);
                $row['next_active'] = (int) ($row['next_active'] ?? 0) === 1 ? 1 : 0;
            }
            unset($row);
            return $rows;
        } catch (Throwable $e) {
            error_log('br_list_user_account_status_history: ' . $e->getMessage());
            return [];
        }
    }
}
