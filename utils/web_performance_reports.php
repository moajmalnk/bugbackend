<?php
/**
 * Why: Web projects store Lighthouse outcomes per audit date with a 48h edit window.
 * After the window, only Super Admin may fill fields that were never set.
 */

require_once __DIR__ . '/../config/utils.php';

const BR_WEB_PERF_EDIT_HOURS = 48;

function br_web_perf_normalize_audit_date(?string $value): string
{
    if ($value === null || trim($value) === '') {
        return '';
    }
    $trimmed = trim($value);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $trimmed, $m)) {
        return $m[1];
    }
    $ts = strtotime($trimmed);
    return $ts !== false ? date('Y-m-d', $ts) : $trimmed;
}

function br_web_perf_table_ready(PDO $conn): bool
{
    try {
        $stmt = $conn->prepare(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE()
               AND table_name = ?
             LIMIT 1'
        );
        $stmt->execute(['project_web_performance_reports']);
        if (!$stmt->fetchColumn()) {
            return false;
        }
        $conn->query(
            'SELECT id, project_id, outcome, audit_date, submitted_by, created_at
             FROM project_web_performance_reports LIMIT 0'
        );
        return true;
    } catch (Throwable $e) {
        error_log('br_web_perf_table_ready: ' . $e->getMessage());
        return false;
    }
}

function br_web_perf_ensure_schema(PDO $conn): bool
{
    if (br_web_perf_table_ready($conn)) {
        return true;
    }
    try {
        $conn->exec(
            "CREATE TABLE IF NOT EXISTS `project_web_performance_reports` (
                  `id` CHAR(36) NOT NULL,
                  `project_id` CHAR(36) NOT NULL,
                  `outcome` ENUM('completed', 'not_completed') NOT NULL,
                  `audit_date` DATE NOT NULL,
                  `mobile_performance` TINYINT UNSIGNED DEFAULT NULL,
                  `desktop_performance` TINYINT UNSIGNED DEFAULT NULL,
                  `mobile_accessibility` TINYINT UNSIGNED DEFAULT NULL,
                  `desktop_accessibility` TINYINT UNSIGNED DEFAULT NULL,
                  `mobile_best_practices` TINYINT UNSIGNED DEFAULT NULL,
                  `desktop_best_practices` TINYINT UNSIGNED DEFAULT NULL,
                  `mobile_seo` TINYINT UNSIGNED DEFAULT NULL,
                  `desktop_seo` TINYINT UNSIGNED DEFAULT NULL,
                  `notes` TEXT DEFAULT NULL,
                  `mobile_screenshot_path` VARCHAR(512) DEFAULT NULL,
                  `mobile_screenshot_name` VARCHAR(255) DEFAULT NULL,
                  `desktop_screenshot_path` VARCHAR(512) DEFAULT NULL,
                  `desktop_screenshot_name` VARCHAR(255) DEFAULT NULL,
                  `submitted_by` CHAR(36) NOT NULL,
                  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  PRIMARY KEY (`id`),
                  UNIQUE KEY `uq_proj_web_perf_audit_date` (`project_id`, `audit_date`),
                  KEY `idx_proj_web_perf_created` (`project_id`, `created_at`),
                  KEY `idx_proj_web_perf_project` (`project_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
        );
    } catch (Throwable $e) {
        error_log('br_web_perf_ensure_schema create: ' . $e->getMessage());
    }
    return br_web_perf_table_ready($conn);
}

/**
 * @param object $decoded JWT claims from BaseAPI::validateToken()
 */
function br_web_perf_staff_can_access(PDO $conn, $decoded, string $projectId): bool
{
    $role = strtolower(trim((string) ($decoded->role ?? '')));
    if ($role === 'admin') {
        return true;
    }
    if (!in_array($role, ['developer', 'tester'], true)) {
        return false;
    }
    try {
        $stmt = $conn->prepare(
            'SELECT 1 FROM project_members WHERE project_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$projectId, $decoded->user_id ?? '']);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        error_log('br_web_perf_staff_can_access: ' . $e->getMessage());
        return false;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function br_web_perf_list_reports(PDO $conn, string $projectId, ?string $auditDate = null, int $limit = 50): array
{
    $limit = max(1, min(200, $limit));
    $auditDate = $auditDate !== null && $auditDate !== ''
        ? br_web_perf_normalize_audit_date($auditDate)
        : null;

    $run = static function (bool $withUserJoin) use ($conn, $projectId, $auditDate, $limit): array {
        $userSelect = $withUserJoin
            ? 'u.username AS submitted_by_name'
            : 'NULL AS submitted_by_name';
        $userJoin = $withUserJoin ? 'LEFT JOIN users u ON u.id = r.submitted_by' : '';

        if ($auditDate !== null && $auditDate !== '') {
            $stmt = $conn->prepare(
                "SELECT r.*, {$userSelect}
                 FROM project_web_performance_reports r
                 {$userJoin}
                 WHERE r.project_id = ? AND r.audit_date = ?
                 LIMIT 1"
            );
            $stmt->execute([$projectId, $auditDate]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? [br_web_perf_shape_row($row)] : [];
        }

        $stmt = $conn->prepare(
            "SELECT r.*, {$userSelect}
             FROM project_web_performance_reports r
             {$userJoin}
             WHERE r.project_id = ?
             ORDER BY r.audit_date DESC, r.created_at DESC
             LIMIT {$limit}"
        );
        $stmt->execute([$projectId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map('br_web_perf_shape_row', $rows);
    };

    try {
        return $run(true);
    } catch (Throwable $e) {
        error_log('br_web_perf_list_reports (with user join): ' . $e->getMessage());
        return $run(false);
    }
}

function br_web_perf_within_edit_window(?string $createdAt): bool
{
    if ($createdAt === null || trim($createdAt) === '') {
        return true;
    }
    $ts = strtotime($createdAt);
    if ($ts === false) {
        return false;
    }
    return (time() - $ts) < BR_WEB_PERF_EDIT_HOURS * 3600;
}

/**
 * @param mixed $value
 */
function br_web_perf_empty($value): bool
{
    if ($value === null) {
        return true;
    }
    if (is_string($value) && trim($value) === '') {
        return true;
    }
    return false;
}

/**
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $incoming
 * @param bool $isSuperAdmin
 * @return array{allowed: bool, message: string, merged: array<string, mixed>}
 */
function br_web_perf_merge_update(array $existing, array $incoming, bool $isSuperAdmin): array
{
    $within = br_web_perf_within_edit_window($existing['created_at'] ?? null);
    $scoreKeys = [
        'mobile_performance',
        'desktop_performance',
        'mobile_accessibility',
        'desktop_accessibility',
        'mobile_best_practices',
        'desktop_best_practices',
        'mobile_seo',
        'desktop_seo',
    ];
    $fileKeys = [
        'mobile_screenshot_path',
        'mobile_screenshot_name',
        'desktop_screenshot_path',
        'desktop_screenshot_name',
    ];
    $textKeys = ['notes', 'outcome'];

  $merged = $existing;
    $allKeys = array_merge($scoreKeys, $fileKeys, $textKeys);

    if ($within) {
        foreach ($allKeys as $key) {
            if (array_key_exists($key, $incoming)) {
                $merged[$key] = $incoming[$key];
            }
        }
        return ['allowed' => true, 'message' => '', 'merged' => $merged];
    }

    if (!$isSuperAdmin) {
        return [
            'allowed' => false,
            'message' => 'This audit report is locked. Only Super Admin can fill missing fields after 48 hours.',
            'merged' => $existing,
        ];
    }

    $changedExisting = false;
    foreach ($allKeys as $key) {
        if (!array_key_exists($key, $incoming)) {
            continue;
        }
        $old = $existing[$key] ?? null;
        $new = $incoming[$key];
        if (br_web_perf_empty($old)) {
            if (!br_web_perf_empty($new)) {
                $merged[$key] = $new;
            }
            continue;
        }
        if ((string) $old !== (string) $new) {
            $changedExisting = true;
        }
    }

    if ($changedExisting) {
        return [
            'allowed' => false,
            'message' => 'After 48 hours, Super Admin can only add data that was never saved — not change existing values.',
            'merged' => $existing,
        ];
    }

    return ['allowed' => true, 'message' => '', 'merged' => $merged];
}

/**
 * @param mixed $raw
 */
function br_web_perf_clamp_score($raw): ?int
{
    if ($raw === null || $raw === '') {
        return null;
    }
    $n = (int) $raw;
    if ($n < 0) {
        $n = 0;
    }
    if ($n > 100) {
        $n = 100;
    }
    return $n;
}

/**
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function br_web_perf_shape_row(array $row): array
{
    if (isset($row['audit_date'])) {
        $row['audit_date'] = br_web_perf_normalize_audit_date((string) $row['audit_date']);
    }
    $within = br_web_perf_within_edit_window($row['created_at'] ?? null);
    $row['edit_window_open'] = $within;
    $row['edit_locked_at'] = null;
    if (!$within && !empty($row['created_at'])) {
        $ts = strtotime((string) $row['created_at']);
        if ($ts !== false) {
            $row['edit_locked_at'] = date('c', $ts + BR_WEB_PERF_EDIT_HOURS * 3600);
        }
    }
    return $row;
}