<?php

require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/../ActivityLogger.php';

class BugController extends BaseAPI {
    private $baseUrl;

    public function __construct() {
        parent::__construct();
        $this->baseUrl = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://';
        $this->baseUrl .= $_SERVER['HTTP_HOST'];
        
        // Handle different environments
        $host = $_SERVER['HTTP_HOST'];
        if (strpos($host, 'localhost') !== false || strpos($host, '127.0.0.1') !== false) {
            // Local development
            $this->baseUrl .= '/BugRicer/backend';
        } elseif (strpos($host, 'bugbackend.moajmalnk.in') !== false) {
            // Production backend - no additional path needed
            // Base URL is already correct
        } else {
            // Other environments - try to detect if we're in a subdirectory
            $scriptPath = dirname($_SERVER['SCRIPT_NAME']);
            if ($scriptPath !== '/' && $scriptPath !== '') {
                $this->baseUrl .= $scriptPath;
            }
        }
    }

    private function getFullPath($path) {
        // Remove any leading slashes
        $path = ltrim($path, '/');
        
        // Check if this is an image file
        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'svg'];
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        
        if (in_array($extension, $imageExtensions)) {
            // Use the image API endpoint for images to ensure CORS
            return $this->baseUrl . '/api/image.php?path=' . urlencode($path);
        } else {
            // Use direct path for non-image files
            return $this->baseUrl . '/' . $path;
        }
    }

    public function handleError($message, $code = 400) {
        header('Content-Type: application/json');
        http_response_code($code);
        echo json_encode([
            'success' => false,
            'message' => $message
        ]);
        exit;
    }

    private function handleSuccess($message, $data = []) {
        header('Content-Type: application/json');
        http_response_code(200);
        echo json_encode([
            'success' => true,
            'message' => $message,
            'data' => $data
        ]);
        exit;
    }

    private function generateUUID() {
        return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }

    /**
     * Same async notification trigger as HTTP create() (CLI script or HTTP fallback).
     */
    protected function spawnBugCreatedNotifications(string $id): void
    {
        $execDisabled = in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))));
        $spawned = false;

        if (!$execDisabled) {
            $triggerScript = realpath(__DIR__ . '/../../trigger-bug-notifications.php');
            $phpBin = 'php';
            if (defined('PHP_BINARY') && PHP_BINARY) {
                $phpBin = PHP_BINARY;
            } elseif (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN' && file_exists('/usr/bin/php')) {
                $phpBin = '/usr/bin/php';
            } elseif (file_exists('/Applications/XAMPP/bin/php')) {
                $phpBin = '/Applications/XAMPP/bin/php';
            }
            if ($triggerScript && file_exists($triggerScript)) {
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    @pclose(@popen('start /B ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($triggerScript) . ' ' . escapeshellarg((string)$id), 'r'));
                    $spawned = true;
                } else {
                    @exec('nohup ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($triggerScript) . ' ' . escapeshellarg((string)$id) . ' > /dev/null 2>&1 &');
                    $spawned = true;
                }
            }
            if (!$spawned) {
                $base = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
                $path = dirname(dirname($_SERVER['SCRIPT_NAME'] ?? ''));
                $url = rtrim($base . $path, '/') . '/notifications/trigger-bug.php';
                $payload = 'bug_id=' . urlencode((string)$id);
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    @pclose(@popen('start /B curl -s -X POST -d "' . addslashes($payload) . '" "' . addslashes($url) . '"', 'r'));
                    $spawned = true;
                } elseif (trim((string)@shell_exec('which curl 2>/dev/null'))) {
                    @exec('curl -s -X POST -d ' . escapeshellarg($payload) . ' ' . escapeshellarg($url) . ' > /dev/null 2>&1 &');
                    $spawned = true;
                }
            }
        }

        if (!$spawned) {
            error_log("⚠️ Bug $id: async notification trigger not spawned; skipping inline notifications to keep create response fast.");
        }
    }

    private function bugsTableHasAiMetadataColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'ai_metadata'");
            $cached = $st && $st->rowCount() > 0;
        } catch (Exception $e) {
            $cached = false;
        }
        return $cached;
    }

    private function bugsTableHasAlreadyRaisedColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'already_raised'");
            $cached = $st && $st->rowCount() > 0;
        } catch (Exception $e) {
            $cached = false;
        }
        return $cached;
    }

    private function bugsTableHasDuplicateOfColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'duplicate_of'");
            $cached = $st && $st->rowCount() > 0;
        } catch (Exception $e) {
            $cached = false;
        }
        return $cached;
    }

    /**
     * Why: Duplicate leaves the open queue the same way Declined and Rejected do.
     * @return string[]
     */
    private function closedBugStatuses(): array
    {
        return ['fixed', 'declined', 'rejected', 'duplicate'];
    }

    /**
     * Why: A duplicate must point at a different bug in the same project.
     * Any other status clears that link.
     * @return array{ok:bool,error?:string,duplicate_of:?string}
     */
    private function resolveDuplicateLink(string $bugId, string $status, $duplicateOf): array
    {
        if ($status !== 'duplicate') {
            return ['ok' => true, 'duplicate_of' => null];
        }
        if (!$this->bugsTableHasDuplicateOfColumn()) {
            return [
                'ok' => false,
                'error' => 'Duplicate status is not available yet. Run the latest database migration.',
            ];
        }
        $originalId = trim((string) ($duplicateOf ?? ''));
        if ($originalId === '') {
            return ['ok' => false, 'error' => 'Choose the original bug this duplicates.'];
        }
        if ($originalId === $bugId) {
            return ['ok' => false, 'error' => 'A bug cannot be a duplicate of itself.'];
        }
        $stmt = $this->conn->prepare('SELECT id, project_id FROM bugs WHERE id = ? LIMIT 1');
        $stmt->execute([$originalId]);
        $original = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$original) {
            return ['ok' => false, 'error' => 'Original bug was not found.'];
        }
        $bugStmt = $this->conn->prepare('SELECT project_id FROM bugs WHERE id = ? LIMIT 1');
        $bugStmt->execute([$bugId]);
        $bug = $bugStmt->fetch(PDO::FETCH_ASSOC);
        if (!$bug || (string) $bug['project_id'] !== (string) $original['project_id']) {
            return ['ok' => false, 'error' => 'The original bug must be in the same project.'];
        }
        return ['ok' => true, 'duplicate_of' => $originalId];
    }

    /**
     * Why: Invalid status must roll back the open update transaction before the JSON response exits.
     */
    private function failBugUpdate(int $status, string $message): void
    {
        if ($this->conn->inTransaction()) {
            $this->conn->rollBack();
        }
        $this->sendJsonResponse($status, $message);
    }

    /**
     * @param array<int, string> $updateFields
     * @param array<int, mixed> $params
     */
    private function appendStatusUpdate(array &$updateFields, array &$params, array $data): void
    {
        if (!isset($data['status'])) {
            return;
        }
        $status = (string) $data['status'];
        $allowed = ['pending', 'in_progress', 'fixed', 'declined', 'rejected', 'duplicate'];
        if (!in_array($status, $allowed, true)) {
            $this->failBugUpdate(400, 'Invalid status');
        }
        $bugId = (string) ($data['id'] ?? '');
        $link = $this->resolveDuplicateLink($bugId, $status, $data['duplicate_of'] ?? null);
        if (!$link['ok']) {
            $this->failBugUpdate(400, (string) ($link['error'] ?? 'Invalid duplicate link'));
        }
        $updateFields[] = 'status = ?';
        $params[] = $status;
        if ($this->bugsTableHasDuplicateOfColumn()) {
            $updateFields[] = 'duplicate_of = ?';
            $params[] = $link['duplicate_of'];
        }
    }

    private function attachDuplicateOfTitle(array &$bug): void
    {
        if (!array_key_exists('duplicate_of', $bug)) {
            return;
        }
        $bug['duplicate_of_title'] = null;
        $originalId = trim((string) ($bug['duplicate_of'] ?? ''));
        if ($originalId === '') {
            return;
        }
        try {
            $stmt = $this->conn->prepare('SELECT title FROM bugs WHERE id = ? LIMIT 1');
            $stmt->execute([$originalId]);
            $title = $stmt->fetchColumn();
            $bug['duplicate_of_title'] = $title !== false ? (string) $title : null;
        } catch (Exception $e) {
            $bug['duplicate_of_title'] = null;
        }
    }

    private function parseAlreadyRaisedFlag($value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $normalized = strtolower(trim((string) $value));
        return in_array($normalized, ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
    }

    private function bugsTableHasBugLevelColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'bug_level'");
            $cached = $st && $st->rowCount() > 0;
        } catch (Exception $e) {
            $cached = false;
        }
        return $cached;
    }

    private function parseBugLevel($value): string
    {
        $allowed = ['normal', 'floap', 'utter_floap'];
        if ($value === null || $value === '') {
            return 'normal';
        }
        $normalized = strtolower(str_replace([' ', '-'], '_', trim((string) $value)));
        if ($normalized === 'utterfloap') {
            return 'utter_floap';
        }
        return in_array($normalized, $allowed, true) ? $normalized : 'normal';
    }

    private function bugTypesTablesExist(): bool
    {
        // Only cache positive results. Caching `false` in PHP-FPM workers stuck
        // sync off forever if the first check ran before migrations existed.
        static $cachedTrue = false;
        if ($cachedTrue) {
            return true;
        }
        try {
            $stmt = $this->conn->query(
                "SELECT COUNT(*) AS c
                 FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name IN ('bug_types', 'bug_bug_types')"
            );
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            $exists = $row && (int) ($row['c'] ?? 0) >= 2;
            if (!$exists) {
                $types = $this->conn->query("SHOW TABLES LIKE 'bug_types'");
                $junction = $this->conn->query("SHOW TABLES LIKE 'bug_bug_types'");
                $exists = ($types && $types->fetch(PDO::FETCH_NUM))
                    && ($junction && $junction->fetch(PDO::FETCH_NUM));
            }
            // Last resort: try selecting from the tables directly
            if (!$exists) {
                try {
                    $probe = $this->conn->query("SELECT 1 FROM bug_types LIMIT 1");
                    $probe2 = $this->conn->query("SELECT 1 FROM bug_bug_types LIMIT 1");
                    $exists = $probe !== false && $probe2 !== false;
                } catch (Exception $ignore) {
                    $exists = false;
                }
            }
            if ($exists) {
                $cachedTrue = true;
            }
            return $exists;
        } catch (Exception $e) {
            error_log('bugTypesTablesExist: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Normalize bug_type_ids from FormData / JSON into a unique list of string IDs.
     * Merges every known field so one missing key cannot drop the selection.
     * @return string[]
     */
    private function parseBugTypeIds($data): array
    {
        if (!is_array($data)) {
            return [];
        }

        $chunks = [];

        foreach (['bug_type_ids', 'bug_type_ids[]', 'bug_types'] as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $value = $data[$key];
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed === '') {
                    continue;
                }
                if ($trimmed[0] === '[') {
                    $decoded = json_decode($trimmed, true);
                    if (is_array($decoded)) {
                        $chunks[] = $decoded;
                    } else {
                        $chunks[] = [$trimmed];
                    }
                } else {
                    $chunks[] = [$trimmed];
                }
            } elseif (is_array($value)) {
                $chunks[] = $value;
            }
        }

        // Indexed keys like bug_type_ids[0]
        $indexed = [];
        foreach ($data as $key => $value) {
            if (preg_match('/^bug_type_ids\[\d*\]$/', (string) $key)) {
                if (is_array($value)) {
                    foreach ($value as $v) {
                        $indexed[] = $v;
                    }
                } else {
                    $indexed[] = $value;
                }
            }
        }
        if (!empty($indexed)) {
            $chunks[] = $indexed;
        }

        $ids = [];
        foreach ($chunks as $chunk) {
            foreach ($chunk as $value) {
                if (is_array($value) && isset($value['id'])) {
                    $value = $value['id'];
                }
                $id = trim((string) $value);
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }
        }
        return array_keys($ids);
    }

    private function requestHasBugTypeIds($data): bool
    {
        if (!is_array($data)) {
            return false;
        }
        if (
            array_key_exists('bug_type_ids', $data)
            || array_key_exists('bug_type_ids[]', $data)
            || array_key_exists('bug_types', $data)
        ) {
            return true;
        }
        foreach (array_keys($data) as $key) {
            if (preg_match('/^bug_type_ids(\[\d*\])?$/', (string) $key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Replace junction rows for a bug. Only keeps IDs that exist in bug_types.
     * @param string[] $typeIds
     * @return array<int, array{id:string,name:string,slug:string}>
     */
    private function syncBugTypes(string $bugId, array $typeIds): array
    {
        try {
            $delete = $this->conn->prepare(
                "DELETE FROM bug_bug_types
                 WHERE bug_id COLLATE utf8mb4_unicode_ci = CAST(? AS CHAR) COLLATE utf8mb4_unicode_ci"
            );
            $delete->execute([$bugId]);
        } catch (Exception $e) {
            error_log("syncBugTypes: delete failed for bug {$bugId}: " . $e->getMessage());
            return [];
        }

        if (empty($typeIds)) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
            $validStmt = $this->conn->prepare(
                "SELECT id, name, slug FROM bug_types
                 WHERE id COLLATE utf8mb4_unicode_ci IN ($placeholders)"
            );
            // Bind with explicit collation-safe string values
            $validStmt->execute(array_map('strval', $typeIds));
            $valid = $validStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            // Fallback without COLLATE for hosts that reject it on IN lists
            try {
                $placeholders = implode(',', array_fill(0, count($typeIds), '?'));
                $validStmt = $this->conn->prepare(
                    "SELECT id, name, slug FROM bug_types WHERE id IN ($placeholders)"
                );
                $validStmt->execute(array_map('strval', $typeIds));
                $valid = $validStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } catch (Exception $e2) {
                error_log("syncBugTypes: select failed for bug {$bugId}: " . $e2->getMessage());
                return [];
            }
        }

        if (empty($valid)) {
            error_log(
                "syncBugTypes: no matching bug_types for bug {$bugId}; requested=" .
                json_encode($typeIds)
            );
            return [];
        }

        try {
            $insert = $this->conn->prepare(
                "INSERT INTO bug_bug_types (bug_id, bug_type_id) VALUES (?, ?)"
            );
            foreach ($valid as $row) {
                $insert->execute([$bugId, $row['id']]);
            }
        } catch (Exception $e) {
            error_log("syncBugTypes: insert failed for bug {$bugId}: " . $e->getMessage());
            return [];
        }

        error_log(
            "syncBugTypes: bug {$bugId} synced " . count($valid) . " types"
        );

        return array_map(static function ($row) {
            return [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
            ];
        }, $valid);
    }

    /**
     * @return array<int, array{id:string,name:string,slug:string}>
     */
    private function getBugTypesForBug(string $bugId): array
    {
        try {
            $stmt = $this->conn->prepare(
                "SELECT t.id, t.name, t.slug
                 FROM bug_bug_types j
                 INNER JOIN bug_types t
                   ON t.id COLLATE utf8mb4_unicode_ci = j.bug_type_id COLLATE utf8mb4_unicode_ci
                 WHERE j.bug_id COLLATE utf8mb4_unicode_ci = CAST(? AS CHAR) COLLATE utf8mb4_unicode_ci
                 ORDER BY t.sort_order ASC, t.name ASC"
            );
            $stmt->execute([$bugId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            return array_map(static function ($row) {
                return [
                    'id' => (string) $row['id'],
                    'name' => (string) $row['name'],
                    'slug' => (string) $row['slug'],
                ];
            }, $rows);
        } catch (Exception $e) {
            error_log("getBugTypesForBug({$bugId}): " . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<int, array{id?:string,name?:string}> $types
     */
    private function formatBugTypesLabel(array $types): string
    {
        $names = [];
        foreach ($types as $type) {
            $name = trim((string) ($type['name'] ?? ''));
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return empty($names) ? 'None' : implode(', ', $names);
    }

    /**
     * @param array<int, array{id?:string}> $types
     */
    private function bugTypeIdSignature(array $types): string
    {
        $ids = [];
        foreach ($types as $type) {
            $id = (string) ($type['id'] ?? '');
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        sort($ids);
        return implode(',', $ids);
    }

    /**
     * Why: Status journey needs explicit from→to hops for classification fields
     * (level, type, already raised, priority), not only status changes.
     *
     * @param array<string, mixed> $existingBug
     * @param array<string, mixed> $updatedBug
     * @param array<int, array{id?:string,name?:string}> $oldTypes
     * @param array<int, array{id?:string,name?:string}> $newTypes
     * @return array<int, array{field:string,from:string,to:string}>
     */
    private function collectBugMetaChanges(array $existingBug, array $updatedBug, array $oldTypes, array $newTypes): array
    {
        $changes = [];

        if ($this->bugsTableHasBugLevelColumn()) {
            $fromLevel = $this->parseBugLevel($existingBug['bug_level'] ?? 'normal');
            $toLevel = $this->parseBugLevel($updatedBug['bug_level'] ?? 'normal');
            if ($fromLevel !== $toLevel) {
                $changes[] = [
                    'field' => 'bug_level',
                    'from' => $fromLevel,
                    'to' => $toLevel,
                ];
            }
        }

        if ($this->bugsTableHasAlreadyRaisedColumn()) {
            $fromRaised = $this->parseAlreadyRaisedFlag($existingBug['already_raised'] ?? 0);
            $toRaised = $this->parseAlreadyRaisedFlag($updatedBug['already_raised'] ?? 0);
            if ($fromRaised !== $toRaised) {
                $changes[] = [
                    'field' => 'already_raised',
                    'from' => $fromRaised ? '1' : '0',
                    'to' => $toRaised ? '1' : '0',
                ];
            }
        }

        $fromPriority = strtolower(trim((string) ($existingBug['priority'] ?? '')));
        $toPriority = strtolower(trim((string) ($updatedBug['priority'] ?? '')));
        if ($fromPriority !== '' && $toPriority !== '' && $fromPriority !== $toPriority) {
            $changes[] = [
                'field' => 'priority',
                'from' => $fromPriority,
                'to' => $toPriority,
            ];
        }

        if ($this->bugTypesTablesExist() && $this->bugTypeIdSignature($oldTypes) !== $this->bugTypeIdSignature($newTypes)) {
            $changes[] = [
                'field' => 'bug_types',
                'from' => $this->formatBugTypesLabel($oldTypes),
                'to' => $this->formatBugTypesLabel($newTypes),
            ];
        }

        return $changes;
    }

    /**
     * Public wrapper so list endpoints can attach bug_types after custom queries.
     * @param array<int, array<string, mixed>> $bugs
     */
    public function enrichBugsWithTypes(array &$bugs): void
    {
        $this->attachBugTypesToBugs($bugs);
    }

    /**
     * Attach bug_types onto a list of bug rows (single query).
     * @param array<int, array<string, mixed>> $bugs
     */
    private function attachBugTypesToBugs(array &$bugs): void
    {
        if (empty($bugs) || !$this->bugTypesTablesExist()) {
            foreach ($bugs as &$bug) {
                $bug['bug_types'] = $bug['bug_types'] ?? [];
            }
            unset($bug);
            return;
        }

        $bugIds = array_values(array_filter(array_map(static function ($b) {
            return isset($b['id']) ? (string) $b['id'] : '';
        }, $bugs)));

        if (empty($bugIds)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($bugIds), '?'));
        try {
            $stmt = $this->conn->prepare(
                "SELECT j.bug_id, t.id, t.name, t.slug, t.sort_order
                 FROM bug_bug_types j
                 INNER JOIN bug_types t
                   ON t.id COLLATE utf8mb4_unicode_ci = j.bug_type_id COLLATE utf8mb4_unicode_ci
                 WHERE j.bug_id COLLATE utf8mb4_unicode_ci IN ($placeholders)
                 ORDER BY t.sort_order ASC, t.name ASC"
            );
            $stmt->execute($bugIds);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            foreach ($bugs as &$bug) {
                $bug['bug_types'] = [];
            }
            unset($bug);
            return;
        }

        $byBug = [];
        foreach ($rows as $row) {
            $bid = (string) $row['bug_id'];
            $byBug[$bid][] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
            ];
        }

        foreach ($bugs as &$bug) {
            $bid = (string) ($bug['id'] ?? '');
            $bug['bug_types'] = $byBug[$bid] ?? [];
        }
        unset($bug);
    }

    private function bugsTableHasTesterRetestColumns(): bool
    {
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'tester_retested'");
            return (bool) ($st && $st->rowCount() > 0);
        } catch (Exception $e) {
            return false;
        }
    }

    /** Why: Soft-deleted (recycle bin) bugs must be excluded from lists and badge counts. */
    private function bugsTableHasDeletedAtColumn(): bool
    {
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'deleted_at'");
            return (bool) ($st && $st->rowCount() > 0);
        } catch (Exception $e) {
            return false;
        }
    }

    private function bugRecycleBinExclude(string $alias = 'b'): string
    {
        if (!$this->bugsTableHasDeletedAtColumn()) {
            return '1=1';
        }
        $p = $alias !== '' ? $alias . '.' : '';
        return "{$p}deleted_at IS NULL";
    }

    /**
     * Why: Fixes page verification tabs must filter in SQL, not on one paginated page.
     */
    private function verificationFilterSql(string $filter): ?string
    {
        if (!$this->bugsTableHasTesterRetestColumns()) {
            return null;
        }

        $filter = strtolower(trim($filter));
        $allowed = [
            'retest_pending',
            'not_retested',
            'verified_fixed',
            'still_broken',
            'retested',
            'retest_history',
        ];
        if (!in_array($filter, $allowed, true)) {
            return null;
        }

        switch ($filter) {
            case 'retest_pending':
                return 'b.tester_retested IS NULL';
            case 'not_retested':
                return 'b.tester_retested = 0';
            case 'verified_fixed':
                return 'b.tester_retested = 1 AND b.tester_issue_fixed = 1';
            case 'still_broken':
                return 'b.tester_retested = 1 AND b.tester_issue_fixed = 0';
            case 'retested':
                return 'b.tester_retested = 1 AND b.tester_issue_fixed IS NULL';
            case 'retest_history':
                return 'b.tester_retested IS NOT NULL';
            default:
                return null;
        }
    }

    private function bugsTableHasTesterVerificationNotesColumn(): bool
    {
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE 'tester_verification_notes'");
            return (bool) ($st && $st->rowCount() > 0);
        } catch (Exception $e) {
            return false;
        }
    }

    private function bugAttachmentsHasUploadContextColumn(): bool
    {
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bug_attachments LIKE 'upload_context'");
            return (bool) ($st && $st->rowCount() > 0);
        } catch (Exception $e) {
            return false;
        }
    }

    private function bugAttachmentsHasDurationColumn(): bool
    {
        try {
            $st = $this->conn->query("SHOW COLUMNS FROM bug_attachments LIKE 'duration'");
            return (bool) ($st && $st->rowCount() > 0);
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Why: Legacy DBs stored updated_by/fixed_by as INT while users.id is UUID.
     * MySQL then coerces UUID→0 and LEFT JOIN users multiplies every bug into many rows.
     */
    private function ensureBugActorColumnsAreUuid(): void
    {
        foreach (['updated_by', 'fixed_by', 'reported_by'] as $col) {
            try {
                $st = $this->conn->query("SHOW COLUMNS FROM bugs LIKE " . $this->conn->quote($col));
                $row = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
                if (!$row) {
                    continue;
                }
                $type = strtolower((string) ($row['Type'] ?? ''));
                if (strpos($type, 'int') === false) {
                    continue;
                }
                $this->conn->exec(
                    "ALTER TABLE bugs MODIFY `{$col}` VARCHAR(36) NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                error_log("ensureBugActorColumnsAreUuid {$col}: " . $e->getMessage());
            }
        }
    }

    /**
     * Why: Scalar username lookup never multiplies list rows (unlike LEFT JOIN users).
     * CAST forces string compare so INT 0 / truncated ids do not match every UUID.
     */
    private function bugActorUsernameSelectSql(string $column, string $alias): string
    {
        $safeCol = preg_replace('/[^a-z_]/', '', strtolower($column));
        $safeAlias = preg_replace('/[^a-z_]/', '', strtolower($alias));
        if ($safeCol === '' || $safeAlias === '') {
            return "NULL AS invalid_alias";
        }
        return "(SELECT username FROM users WHERE id = CAST(b.`{$safeCol}` AS CHAR) LIMIT 1) AS {$safeAlias}";
    }

    /**
     * Why: Belt-and-suspenders if any JOIN still fans out — keep one row per bug id.
     */
    private function dedupeBugsById(array $bugs): array
    {
        $seen = [];
        $out = [];
        foreach ($bugs as $bug) {
            $id = isset($bug['id']) ? (string) $bug['id'] : '';
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $bug;
        }
        return $out;
    }

    /**
     * Ensure tester retest columns exist (idempotent for hosts that skip migrations).
     */
    private function ensureTesterRetestColumns(): void
    {
        if (!$this->bugsTableHasTesterRetestColumns()) {
            try {
                $this->conn->exec(
                    "ALTER TABLE bugs
                     ADD COLUMN tester_retested TINYINT(1) NULL DEFAULT NULL,
                     ADD COLUMN tester_issue_fixed TINYINT(1) NULL DEFAULT NULL,
                     ADD COLUMN tester_verified_by VARCHAR(36) NULL DEFAULT NULL,
                     ADD COLUMN tester_verified_at DATETIME NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                error_log('ensureTesterRetestColumns: ' . $e->getMessage());
            }
        }
        if (!$this->bugsTableHasTesterVerificationNotesColumn()) {
            try {
                $this->conn->exec(
                    "ALTER TABLE bugs ADD COLUMN tester_verification_notes TEXT NULL"
                );
            } catch (Throwable $e) {
                error_log('ensureTesterVerificationNotes: ' . $e->getMessage());
            }
        }
        if (!$this->bugAttachmentsHasUploadContextColumn()) {
            try {
                $this->conn->exec(
                    "ALTER TABLE bug_attachments ADD COLUMN upload_context VARCHAR(32) NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                error_log('ensureAttachmentUploadContext: ' . $e->getMessage());
            }
        }
        if (!$this->bugAttachmentsHasDurationColumn()) {
            try {
                $this->conn->exec(
                    "ALTER TABLE bug_attachments ADD COLUMN duration INT NULL DEFAULT NULL"
                );
            } catch (Throwable $e) {
                error_log('ensureAttachmentDuration: ' . $e->getMessage());
            }
        }
    }

    /**
     * Insert a bug attachment; tags upload_context / duration when available.
     */
    private function insertBugAttachmentRow(
        string $bugId,
        string $fileName,
        string $relativePath,
        string $fileType,
        $uploadedBy,
        ?string $uploadContext = null,
        ?int $duration = null
    ): bool {
        $this->ensureTesterRetestColumns();
        $attachmentId = $this->generateUUID();
        $hasContext = $this->bugAttachmentsHasUploadContextColumn();
        $hasDuration = $this->bugAttachmentsHasDurationColumn();

        if ($hasContext && $hasDuration) {
            $stmt = $this->conn->prepare(
                "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by, upload_context, duration)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            return (bool) $stmt->execute([
                $attachmentId,
                $bugId,
                $fileName,
                $relativePath,
                $fileType,
                $uploadedBy,
                $uploadContext,
                $duration,
            ]);
        }
        if ($hasContext) {
            $stmt = $this->conn->prepare(
                "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by, upload_context)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            return (bool) $stmt->execute([
                $attachmentId,
                $bugId,
                $fileName,
                $relativePath,
                $fileType,
                $uploadedBy,
                $uploadContext,
            ]);
        }
        if ($hasDuration) {
            $stmt = $this->conn->prepare(
                "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by, duration)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            return (bool) $stmt->execute([
                $attachmentId,
                $bugId,
                $fileName,
                $relativePath,
                $fileType,
                $uploadedBy,
                $duration,
            ]);
        }
        $stmt = $this->conn->prepare(
            "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?)"
        );
        return (bool) $stmt->execute([
            $attachmentId,
            $bugId,
            $fileName,
            $relativePath,
            $fileType,
            $uploadedBy,
        ]);
    }

    /**
     * Why: Voice note duration arrives as float seconds from the recorder clock;
     * store whole seconds so the player can show length before WebM metadata loads.
     */
    private function parseVoiceNoteDurationFromRequest(array $data, $key): ?int
    {
        $raw = $data["voice_note_duration_$key"] ?? $_POST["voice_note_duration_$key"] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $seconds = (int) round((float) $raw);
        return $seconds > 0 ? $seconds : null;
    }

    private function resolveUploadContextFromRequest(array $data): ?string
    {
        $raw = $data['upload_context'] ?? $data['verification_upload'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        if ($raw === '1' || $raw === 1 || $raw === true || $raw === 'true' || $raw === 'verification') {
            return 'verification';
        }
        $normalized = strtolower(trim((string) $raw));
        return in_array($normalized, ['verification', 'report'], true) ? $normalized : null;
    }

    /**
     * Nullable yes/no: null=unset, 0=no, 1=yes
     */
    private function parseNullableYesNo($value): ?int
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $normalized = strtolower(trim((string) $value));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return 1;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return 0;
        }
        return null;
    }

    /**
     * Why: When a tester marks a fixed bug as still broken, it must leave the
     * Fixes queue and re-enter open Bugs (pending) so work is tracked correctly.
     *
     * @return bool True when status was forced back to pending
     */
    private function applyFailedVerificationReopen(array &$data, string $previousStatus): bool
    {
        if (!in_array($previousStatus, ['fixed', 'rejected'], true)) {
            return false;
        }
        if (!array_key_exists('tester_retested', $data) || !array_key_exists('tester_issue_fixed', $data)) {
            return false;
        }

        $retested = $this->parseNullableYesNo($data['tester_retested']);
        $issueFixed = $this->parseNullableYesNo($data['tester_issue_fixed']);
        if ($retested !== 1 || $issueFixed !== 0) {
            return false;
        }

        $data['status'] = 'pending';
        if ($this->bugsTableHasAlreadyRaisedColumn()) {
            $data['already_raised'] = 1;
        }
        return true;
    }

    /**
     * Apply tester verification fields onto an UPDATE field/param list.
     */
    private function appendTesterRetestUpdateFields(array &$updateFields, array &$params, array $data, string $actorUserId): void
    {
        $this->ensureTesterRetestColumns();
        if (!$this->bugsTableHasTesterRetestColumns()) {
            return;
        }

        $hasRetestKey = array_key_exists('tester_retested', $data);
        $hasIssueKey = array_key_exists('tester_issue_fixed', $data);
        if (!$hasRetestKey && !$hasIssueKey) {
            return;
        }

        $retested = $hasRetestKey ? $this->parseNullableYesNo($data['tester_retested']) : null;
        $issueFixed = $hasIssueKey ? $this->parseNullableYesNo($data['tester_issue_fixed']) : null;

        if ($hasRetestKey) {
            $updateFields[] = 'tester_retested = ?';
            $params[] = $retested;
            // If not retested, clear issue-fixed confirmation
            if ($retested !== 1) {
                $issueFixed = null;
            }
        }

        if ($hasRetestKey || $hasIssueKey) {
            $updateFields[] = 'tester_issue_fixed = ?';
            $params[] = ($retested === 1) ? $issueFixed : null;
            $updateFields[] = 'tester_verified_by = ?';
            $params[] = $actorUserId !== '' ? $actorUserId : null;
            $updateFields[] = 'tester_verified_at = NOW()';
        }
    }

    /**
     * Create bug from BugBot JSON path; triggers same WhatsApp/in-app flow as create().
     *
     * @param object $decoded JWT payload (user_id, role, …)
     * @param array{title: string, description: string, project_id: string, priority?: string, expected_result?: ?string, actual_result?: ?string, ai_metadata?: ?array} $data
     * @return array{bug_id: string, title: string, project_id: string, priority: string, status: string}
     * @throws Exception
     */
    public function bugBotCreateBug($decoded, array $data): array
    {
        require_once __DIR__ . '/../projects/ProjectMemberController.php';
        $pmc = new ProjectMemberController();
        if (!$pmc->hasProjectAccess($decoded->user_id, $data['project_id'])) {
            throw new Exception('No access to this project');
        }

        $priority = isset($data['priority']) ? strtolower((string)$data['priority']) : 'medium';
        if (!in_array($priority, ['low', 'medium', 'high'], true)) {
            $priority = 'medium';
        }

        $this->conn->beginTransaction();
        try {
            $id = Utils::generateUUID();
            $istTime = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
            $istTimeStr = $istTime->format('Y-m-d H:i:s');
            $status = 'pending';

            $hasMeta = $this->bugsTableHasAiMetadataColumn() && !empty($data['ai_metadata']) && is_array($data['ai_metadata']);
            $metaJson = $hasMeta ? json_encode($data['ai_metadata'], JSON_UNESCAPED_UNICODE) : null;

            if ($hasMeta && $metaJson !== false) {
                $stmt = $this->conn->prepare(
                    "INSERT INTO bugs (id, title, description, expected_result, actual_result, project_id, reported_by, priority, status, created_at, updated_at, ai_metadata)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $id,
                    $data['title'],
                    $data['description'],
                    $data['expected_result'] ?? null,
                    $data['actual_result'] ?? null,
                    $data['project_id'],
                    $decoded->user_id,
                    $priority,
                    $status,
                    $istTimeStr,
                    $istTimeStr,
                    $metaJson,
                ]);
            } else {
                $stmt = $this->conn->prepare(
                    "INSERT INTO bugs (id, title, description, expected_result, actual_result, project_id, reported_by, priority, status, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $id,
                    $data['title'],
                    $data['description'],
                    $data['expected_result'] ?? null,
                    $data['actual_result'] ?? null,
                    $data['project_id'],
                    $decoded->user_id,
                    $priority,
                    $status,
                    $istTimeStr,
                    $istTimeStr,
                ]);
            }

            $this->conn->commit();
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }

        try {
            $logger = ActivityLogger::getInstance();
            $logger->logBugCreated(
                $decoded->user_id,
                $data['project_id'],
                $id,
                $data['title'],
                [
                    'priority' => $priority,
                    'status' => $status,
                    'attachments_count' => 0,
                    'source' => 'bugbot',
                ]
            );
        } catch (Exception $e) {
            error_log('BugBot activity log: ' . $e->getMessage());
        }

        $this->spawnBugCreatedNotifications($id);

        return [
            'bug_id' => $id,
            'title' => $data['title'],
            'project_id' => $data['project_id'],
            'priority' => $priority,
            'status' => $status,
        ];
    }

    public function createBug($data) {
        try {
            // Validate required fields
            $requiredFields = ['name', 'project_id', 'reporter_id'];
            foreach ($requiredFields as $field) {
                if (empty($data[$field])) {
                    throw new Exception("Missing required field: $field");
                }
            }

            $this->conn->beginTransaction();

            $bugId = $this->generateUUID();
            
            // Insert bug
            $stmt = $this->conn->prepare("
                INSERT INTO bugs (
                    id, title, description, expected_result, actual_result, project_id, reported_by,
                    priority, status
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $result = $stmt->execute([
                $bugId,
                $data['name'],
                $data['description'],
                isset($data['expected_result']) ? $data['expected_result'] : null,
                isset($data['actual_result']) ? $data['actual_result'] : null,
                $data['project_id'],
                $data['reporter_id'],
                $data['priority'],
                $data['status']
            ]);

            if (!$result) {
                $error = $stmt->errorInfo();
                throw new PDOException("Failed to insert bug: " . $error[2]);
            }

            // Initialize uploadedAttachments array
            $uploadedAttachments = [];

            // Insert screenshots
            if (!empty($data['screenshots'])) {
                $stmt = $this->conn->prepare("
                    INSERT INTO bug_attachments (
                        id, bug_id, file_name, file_path, file_type,
                        uploaded_by
                    ) VALUES (?, ?, ?, ?, ?, ?)
                ");

                foreach ($data['screenshots'] as $screenshot) {
                    $attachmentId = $this->generateUUID();
                    $result = $stmt->execute([
                        $attachmentId,
                        $bugId,
                        $screenshot['file_name'],
                        $screenshot['file_path'],
                        $screenshot['file_type'],
                        $data['reporter_id']
                    ]);

                    if (!$result) {
                        $error = $stmt->errorInfo();
                        throw new PDOException("Failed to insert screenshot: " . $error[2]);
                    }
                    $uploadedAttachments[] = $screenshot['file_path'];
                }
            }

            // Insert other files
            if (!empty($data['files'])) {
                $stmt = $this->conn->prepare("
                    INSERT INTO bug_attachments (
                        id, bug_id, file_name, file_path, file_type,
                        uploaded_by
                    ) VALUES (?, ?, ?, ?, ?, ?)
                ");

                foreach ($data['files'] as $file) {
                    $attachmentId = $this->generateUUID();
                    $result = $stmt->execute([
                        $attachmentId,
                        $bugId,
                        $file['file_name'],
                        $file['file_path'],
                        $file['file_type'],
                        $data['reporter_id']
                    ]);

                    if (!$result) {
                        $error = $stmt->errorInfo();
                        throw new PDOException("Failed to insert file: " . $error[2]);
                    }
                    $uploadedAttachments[] = $file['file_path'];
                }
            }

            // Insert affected dashboards
            if (!empty($data['affected_dashboards'])) {
                $stmt = $this->conn->prepare("
                    INSERT INTO bug_dashboards (
                        bug_id, dashboard_id
                    ) VALUES (?, ?)
                ");

                foreach ($data['affected_dashboards'] as $dashboardId) {
                    $result = $stmt->execute([$bugId, $dashboardId]);
                    if (!$result) {
                        $error = $stmt->errorInfo();
                        throw new PDOException("Failed to insert dashboard: " . $error[2]);
                    }
                }
            }

            $this->conn->commit();

            // Log activity
            try {
                $logger = ActivityLogger::getInstance();
                $logger->logBugCreated(
                    $data['reporter_id'],
                    $data['project_id'],
                    $bugId,
                    $data['name'],
                    [
                        'priority' => $data['priority'],
                        'status' => $data['status'],
                        'attachments_count' => count($uploadedAttachments)
                    ]
                );
            } catch (Exception $e) {
                error_log("Failed to log bug creation activity: " . $e->getMessage());
            }

            $this->handleSuccess("Bug created successfully", [
                'bugId' => $bugId,
                'uploadedAttachments' => $uploadedAttachments
            ]);
        } catch (PDOException $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            $this->handleError("Database error: " . $e->getMessage(), 500);
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            $this->handleError("Server error: " . $e->getMessage(), 500);
        }
    }

    public function getBugs() {
        try {
            $stmt = $this->conn->prepare("
                SELECT b.*, 
                       GROUP_CONCAT(DISTINCT ba.file_path) as screenshots,
                       GROUP_CONCAT(DISTINCT bd.dashboard_id) as dashboards
                FROM bugs b
                LEFT JOIN bug_attachments ba ON b.id = ba.bug_id
                LEFT JOIN bug_dashboards bd ON b.id = bd.bug_id
                GROUP BY b.id
                ORDER BY b.created_at DESC
            ");

            $stmt->execute();
            $bugs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $this->handleSuccess("Bugs retrieved successfully", [
                'bugs' => $bugs
            ]);
        } catch (Exception $e) {
            $this->handleError("Failed to retrieve bugs: " . $e->getMessage(), 500);
        }
    }

    public function getAll() {
        if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
            $this->sendJsonResponse(405, "Method not allowed");
            return;
        }

        try {
            $decoded = $this->validateToken();
            
            $projectId = isset($_GET['project_id']) ? $_GET['project_id'] : null;
            
            $query = "SELECT b.*, 
                            p.name as project_name,
                            " . $this->bugActorUsernameSelectSql('reported_by', 'reporter_name') . ",
                            " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name') . ",
                            " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name') . "
                     FROM bugs b
                     LEFT JOIN projects p ON CAST(b.project_id AS CHAR) = CAST(p.id AS CHAR)";
                     
            if ($projectId) {
                $query .= " WHERE b.project_id = ?";
            }
            
            $query .= " ORDER BY b.created_at DESC";
            
            $stmt = $this->conn->prepare($query);
            
            if ($projectId) {
                $stmt->execute([$projectId]);
            } else {
                $stmt->execute();
            }
            
            $bugs = $this->dedupeBugsById($stmt->fetchAll(PDO::FETCH_ASSOC));
            
            $this->sendJsonResponse(200, "Bugs retrieved successfully", $bugs);
            
        } catch (Exception $e) {
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }
    
    /**
     * Whether a bug belongs in the Common Bugs catalog (already raised or duplicate title).
     *
     * @return array{is_common: bool, reasons: list<string>}
     */
    public function getCommonBugMeta(string $bugId): array
    {
        $reasons = [];
        try {
            $hasAlreadyRaised = $this->bugsTableHasAlreadyRaisedColumn();
            $select = $hasAlreadyRaised
                ? 'SELECT id, project_id, title, already_raised FROM bugs WHERE id = ?'
                : 'SELECT id, project_id, title FROM bugs WHERE id = ?';
            $stmt = $this->conn->prepare($select);
            $stmt->execute([$bugId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['is_common' => false, 'reasons' => []];
            }

            if ($hasAlreadyRaised && $this->parseAlreadyRaisedFlag($row['already_raised'] ?? 0)) {
                $reasons[] = 'already_raised';
            }

            $title = trim((string) ($row['title'] ?? ''));
            $projectId = $row['project_id'] ?? null;
            if ($title !== '' && $projectId !== null && $projectId !== '') {
                $dupStmt = $this->conn->prepare(
                    'SELECT COUNT(*) AS duplicate_count
                     FROM bugs
                     WHERE project_id = ? AND LOWER(TRIM(title)) = LOWER(TRIM(?))'
                );
                $dupStmt->execute([$projectId, $title]);
                $duplicateCount = (int) ($dupStmt->fetch(PDO::FETCH_ASSOC)['duplicate_count'] ?? 0);
                if ($duplicateCount > 1) {
                    $reasons[] = 'duplicate';
                }
            }
        } catch (Exception $e) {
            error_log('BugController::getCommonBugMeta: ' . $e->getMessage());
        }

        return [
            'is_common' => $reasons !== [],
            'reasons' => $reasons,
        ];
    }

    public function getById($id, array $viewMeta = []) {
        try {
            // Ensure ID is string for consistent comparison
            $id = (string)$id;
            $this->ensureTesterRetestColumns();

            $hasRetest = $this->bugsTableHasTesterRetestColumns();
            $retesterSelect = $hasRetest ? ', retester.username as tester_verified_by_name' : '';
            $retesterJoin = $hasRetest
                ? 'LEFT JOIN users retester ON b.tester_verified_by = retester.id'
                : '';
            
            $stmt = $this->conn->prepare("
                SELECT b.*, 
                       p.name as project_name,
                       reporter.username as reporter_name,
                       " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name') . ",
                       " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name') . "
                       $retesterSelect
                FROM bugs b
                LEFT JOIN projects p ON b.project_id = p.id
                LEFT JOIN users reporter ON b.reported_by = reporter.id
                $retesterJoin
                WHERE b.id = ?
            ");
            
            $stmt->execute([$id]);
            $bug = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$bug) {
                $this->handleError("Bug not found", 404);
                return;
            }

            $this->attachDuplicateOfTitle($bug);

            // Get attachments - use CAST to handle type mismatches
            $this->ensureTesterRetestColumns();
            $durationSelect = $this->bugAttachmentsHasDurationColumn() ? ', duration' : '';
            $contextSelect = $this->bugAttachmentsHasUploadContextColumn() ? ', upload_context' : '';
            $attachStmt = $this->conn->prepare("
                SELECT id, file_name, file_path, file_type, uploaded_by, created_at{$contextSelect}{$durationSelect}
                FROM bug_attachments
                WHERE CAST(bug_id AS CHAR) = CAST(? AS CHAR)
                ORDER BY created_at ASC
            ");
            $attachStmt->execute([$id]);
            $attachments = $attachStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Debug logging
            error_log("BugController::getById - Bug ID: $id (type: " . gettype($id) . "), Attachments found: " . count($attachments));
            if (count($attachments) > 0) {
                error_log("BugController::getById - Sample attachment: " . json_encode($attachments[0]));
            } else {
                // Check if attachments exist at all - try multiple query methods
                $checkStmt1 = $this->conn->prepare("SELECT COUNT(*) as count FROM bug_attachments WHERE bug_id = ?");
                $checkStmt1->execute([$id]);
                $checkResult1 = $checkStmt1->fetch(PDO::FETCH_ASSOC);
                
                $checkStmt2 = $this->conn->prepare("SELECT COUNT(*) as count FROM bug_attachments WHERE CAST(bug_id AS CHAR) = CAST(? AS CHAR)");
                $checkStmt2->execute([$id]);
                $checkResult2 = $checkStmt2->fetch(PDO::FETCH_ASSOC);
                
                // Also check raw bug_id values in database
                $checkStmt3 = $this->conn->prepare("SELECT DISTINCT bug_id FROM bug_attachments LIMIT 10");
                $checkStmt3->execute();
                $sampleBugIds = $checkStmt3->fetchAll(PDO::FETCH_COLUMN);
                
                error_log("BugController::getById - Direct query count: " . ($checkResult1['count'] ?? 0));
                error_log("BugController::getById - CAST query count: " . ($checkResult2['count'] ?? 0));
                error_log("BugController::getById - Sample bug_ids in attachments table: " . json_encode($sampleBugIds));
                error_log("BugController::getById - Looking for bug_id: " . $id);
            }

            // Process attachments and add them to the bug object
            $bug['attachments'] = [];
            $bug['screenshots'] = [];
            $bug['files'] = [];
            
            foreach ($attachments as $attachment) {
                // Ensure path has the correct prefix
                $path = $attachment['file_path'];
                $fullPath = $this->getFullPath($path);
                
                // Create attachment object for frontend
                $attachmentObj = [
                    'id' => $attachment['id'],
                    'file_name' => $attachment['file_name'],
                    'file_path' => $attachment['file_path'], // Keep original path for frontend
                    'file_type' => $attachment['file_type'],
                    'uploaded_by' => $attachment['uploaded_by'],
                    'created_at' => $attachment['created_at'],
                    'upload_context' => $attachment['upload_context'] ?? null,
                    'duration' => isset($attachment['duration']) && $attachment['duration'] !== null
                        ? (int) $attachment['duration']
                        : null,
                ];
                
                $bug['attachments'][] = $attachmentObj;
                
                // Also categorize them for backward compatibility
                if (strpos($attachment['file_type'], 'image/') === 0 || 
                    preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/i', $attachment['file_name'])) {
                    $bug['screenshots'][] = [
                        'id' => $attachment['id'],
                        'name' => $attachment['file_name'],
                        'path' => $fullPath,
                        'type' => $attachment['file_type']
                    ];
                } else {
                    $bug['files'][] = [
                        'id' => $attachment['id'],
                        'name' => $attachment['file_name'],
                        'path' => $fullPath,
                        'type' => $attachment['file_type']
                    ];
                }
            }
            
            // Add debug info to response in development
            if (isset($_SERVER['HTTP_HOST']) && (strpos($_SERVER['HTTP_HOST'], 'localhost') !== false || strpos($_SERVER['HTTP_HOST'], '127.0.0.1') !== false)) {
                $bug['_debug'] = [
                    'bug_id' => $id,
                    'bug_id_type' => gettype($id),
                    'attachments_count' => count($attachments),
                    'query_used' => 'CAST(bug_id AS CHAR) = CAST(? AS CHAR)'
                ];
            }

            $bug['bug_types'] = $this->getBugTypesForBug($id);
            $bug['_bug_types_count'] = is_array($bug['bug_types']) ? count($bug['bug_types']) : 0;

            if (!empty($viewMeta['common_bug_read_only'])) {
                $bug['common_bug_read_only'] = true;
                $bug['common_reasons'] = array_values(
                    array_unique((array) ($viewMeta['common_reasons'] ?? []))
                );
            }
            
            $this->handleSuccess("Bug details retrieved successfully", $bug);
        } catch (Exception $e) {
            $this->handleError("Failed to retrieve bug details: " . $e->getMessage(), 500);
        }
    }

    /**
     * Status timeline + cycle metrics for a single bug detail view.
     */
    public function getLifecycle($id) {
        try {
            try {
                $this->validateToken();
            } catch (Exception $e) {
                $this->handleError("Authentication failed", 401);
                return;
            }

            if (!$this->conn) {
                $this->handleError("Database connection failed", 500);
                return;
            }

            $id = (string)$id;
            if ($id === '') {
                $this->handleError("Bug ID is required", 400);
                return;
            }

            $formatDuration = function ($seconds) {
                $seconds = max(0, (int)$seconds);
                if ($seconds < 60) {
                    return $seconds . 's';
                }
                $days = intdiv($seconds, 86400);
                $hours = intdiv($seconds % 86400, 3600);
                $mins = intdiv($seconds % 3600, 60);
                $parts = [];
                if ($days > 0) $parts[] = $days . 'd';
                if ($hours > 0) $parts[] = $hours . 'h';
                if ($mins > 0 || empty($parts)) $parts[] = $mins . 'm';
                return implode(' ', $parts);
            };

            $parseTs = function ($value) {
                if ($value === null || $value === '') {
                    return null;
                }
                $ts = strtotime((string)$value);
                return $ts === false ? null : $ts;
            };

            $bugCols = [];
            $bugColRes = $this->conn->query("SHOW COLUMNS FROM bugs");
            if ($bugColRes) {
                while ($r = $bugColRes->fetch(PDO::FETCH_ASSOC)) {
                    $bugCols[] = $r['Field'];
                }
            }
            $hasFixedBy = in_array('fixed_by', $bugCols, true);
            $hasBugLevel = in_array('bug_level', $bugCols, true);
            $hasAlreadyRaised = in_array('already_raised', $bugCols, true);

            $select = "b.id, b.title, b.status, b.priority, b.created_at, b.updated_at, b.project_id,
                       b.reported_by, b.updated_by,
                       p.name AS project_name,
                       reporter.username AS reporter_name,
                       " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name');
            if ($hasFixedBy) {
                $select .= ", b.fixed_by, " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name');
            }
            if ($hasBugLevel) $select .= ", b.bug_level";
            if ($hasAlreadyRaised) $select .= ", b.already_raised";

            $stmt = $this->conn->prepare(
                "SELECT $select
                 FROM bugs b
                 LEFT JOIN projects p ON p.id = b.project_id
                 LEFT JOIN users reporter ON b.reported_by = reporter.id
                 WHERE b.id = ?
                 LIMIT 1"
            );
            $stmt->execute([$id]);
            $bug = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$bug) {
                $this->handleError("Bug not found", 404);
                return;
            }

            $actStmt = $this->conn->prepare(
                "SELECT pa.activity_type, pa.metadata, pa.created_at, pa.user_id, u.username AS actor_name
                 FROM project_activities pa
                 LEFT JOIN users u ON u.id = pa.user_id
                 WHERE CAST(pa.related_id AS CHAR) = CAST(? AS CHAR)
                   AND pa.activity_type IN (
                     'bug_created','bug_reported','bug_updated','bug_fixed','bug_status_changed','bug_assigned','bug_meta_changed'
                   )
                 ORDER BY pa.created_at ASC
                 LIMIT 500"
            );
            $actStmt->execute([$id]);
            $activities = $actStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $convStmt = $this->conn->prepare(
                "SELECT pa.metadata, pa.description, pa.created_at, pa.user_id, u.username AS actor_name
                 FROM project_activities pa
                 LEFT JOIN users u ON u.id = pa.user_id
                 WHERE CAST(pa.related_id AS CHAR) = CAST(? AS CHAR)
                   AND pa.activity_type = 'bug_converted'
                 ORDER BY pa.created_at ASC
                 LIMIT 200"
            );
            $convStmt->execute([$id]);
            $conversionRows = $convStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $conversionHistory = [];
            $seenConversions = [];
            foreach ($conversionRows as $row) {
                $meta = [];
                if (!empty($row['metadata'])) {
                    $decodedMeta = json_decode($row['metadata'], true);
                    if (is_array($decodedMeta)) {
                        $meta = $decodedMeta;
                    }
                }
                $fromId = (string)($meta['from_project_id'] ?? '');
                $toId = (string)($meta['to_project_id'] ?? '');
                $at = (string)($row['created_at'] ?? '');
                // Dedupe twin logs written before convert.php logged once
                $dedupeKey = $fromId . '|' . $toId . '|' . substr($at, 0, 16) . '|' . (string)($row['user_id'] ?? '');
                if (isset($seenConversions[$dedupeKey])) {
                    continue;
                }
                $seenConversions[$dedupeKey] = true;
                $conversionHistory[] = [
                    'from_project_id' => $fromId !== '' ? $fromId : null,
                    'from_project_name' => $meta['from_project_name'] ?? null,
                    'to_project_id' => $toId !== '' ? $toId : null,
                    'to_project_name' => $meta['to_project_name'] ?? null,
                    'actor_name' => $row['actor_name'] ?? null,
                    'created_at' => $row['created_at'] ?? null,
                    'description' => $row['description'] ?? null,
                ];
            }

            $status = (string)($bug['status'] ?? 'pending');
            $raisedAt = $bug['created_at'] ?? null;
            $updatedAt = $bug['updated_at'] ?? null;
            $nowTs = time();

            $events = [];
            $metaEvents = [];
            $seq = 0;
            $raisedTs = $parseTs($raisedAt);
            if ($raisedTs !== null) {
                $events[] = [
                    'status' => 'pending',
                    'from_status' => null,
                    'at' => $raisedAt,
                    'at_ts' => $raisedTs,
                    'seq' => $seq++,
                    'source' => 'raised',
                    'actor_name' => $bug['reporter_name'] ?? null,
                    'event_label' => 'raised',
                    'reason' => null,
                ];
            }

            $lastStatus = 'pending';
            foreach ($activities as $activity) {
                $meta = [];
                if (!empty($activity['metadata'])) {
                    $decodedMeta = json_decode($activity['metadata'], true);
                    if (is_array($decodedMeta)) {
                        $meta = $decodedMeta;
                    }
                }

                $type = (string)($activity['activity_type'] ?? '');
                $at = $activity['created_at'] ?? null;
                $atTs = $parseTs($at);
                if ($atTs === null) {
                    continue;
                }

                $changeList = [];
                if ($type === 'bug_meta_changed' || ($type === 'bug_updated' && !empty($meta['changes']))) {
                    $changeList = is_array($meta['changes'] ?? null) ? $meta['changes'] : [];
                }
                foreach ($changeList as $change) {
                    if (!is_array($change)) {
                        continue;
                    }
                    $field = (string) ($change['field'] ?? '');
                    if (!in_array($field, ['bug_level', 'already_raised', 'bug_types', 'priority'], true)) {
                        continue;
                    }
                    $fromVal = isset($change['from']) ? (string) $change['from'] : '';
                    $toVal = isset($change['to']) ? (string) $change['to'] : '';
                    if ($fromVal === $toVal) {
                        continue;
                    }
                    $metaEvents[] = [
                        'kind' => 'meta',
                        'status' => 'meta',
                        'field' => $field,
                        'from_value' => $fromVal,
                        'to_value' => $toVal,
                        'from_status' => null,
                        'entered_at' => $at,
                        'exited_at' => null,
                        'duration_seconds' => 0,
                        'duration_label' => null,
                        'is_current' => false,
                        'source' => $type ?: 'activity',
                        'actor_name' => $activity['actor_name'] ?? null,
                        'event_label' => $field . '_changed',
                        'reason' => null,
                    ];
                }
                if ($type === 'bug_meta_changed') {
                    continue;
                }

                $toStatus = null;
                $fromStatus = null;

                if ($type === 'bug_status_changed' || !empty($meta['from']) || !empty($meta['to'])) {
                    $fromStatus = isset($meta['from']) ? (string)$meta['from'] : null;
                    $toStatus = isset($meta['to']) ? (string)$meta['to'] : null;
                }

                if (!$toStatus && isset($meta['status']) && is_string($meta['status'])) {
                    $toStatus = (string)$meta['status'];
                    $fromStatus = $lastStatus;
                }

                if ($type === 'bug_fixed') {
                    $toStatus = 'fixed';
                    $fromStatus = $fromStatus ?: $lastStatus;
                }

                if ($type === 'bug_created' || $type === 'bug_reported') {
                    $toStatus = $toStatus ?: 'pending';
                    $fromStatus = null;
                }

                if (!$toStatus || $toStatus === $lastStatus) {
                    continue;
                }

                $eventLabel = 'status_changed';
                $fromNorm = strtolower((string) ($fromStatus ?: $lastStatus));
                $toNorm = strtolower($toStatus);
                $closedStatuses = $this->closedBugStatuses();
                if (in_array($fromNorm, $closedStatuses, true) && in_array($toNorm, ['pending', 'in_progress'], true)) {
                    $eventLabel = 'reopened';
                } elseif ($toNorm === 'fixed') {
                    $eventLabel = 'fixed';
                } elseif ($type === 'bug_created' || $type === 'bug_reported' || $fromStatus === null) {
                    $eventLabel = 'raised';
                } elseif (!empty($meta['event']) && $meta['event'] === 'reopened') {
                    $eventLabel = 'reopened';
                }

                $events[] = [
                    'status' => $toStatus,
                    'from_status' => $fromStatus ?: $lastStatus,
                    'at' => $at,
                    'at_ts' => $atTs,
                    'seq' => $seq++,
                    'source' => $type ?: 'activity',
                    'actor_name' => $activity['actor_name'] ?? null,
                    'event_label' => $eventLabel,
                    'reason' => $meta['reason'] ?? null,
                ];
                $lastStatus = $toStatus;
            }

            if ($status && $status !== $lastStatus) {
                $updatedTs = $parseTs($updatedAt) ?: $raisedTs;
                if ($updatedTs !== null) {
                    $fromNorm = strtolower($lastStatus);
                    $toNorm = strtolower($status);
                    $closedStatuses = $this->closedBugStatuses();
                    $inferredLabel = 'status_changed';
                    if (in_array($fromNorm, $closedStatuses, true) && in_array($toNorm, ['pending', 'in_progress'], true)) {
                        $inferredLabel = 'reopened';
                    } elseif ($toNorm === 'fixed') {
                        $inferredLabel = 'fixed';
                    }
                    $events[] = [
                        'status' => $status,
                        'from_status' => $lastStatus,
                        'at' => $updatedAt ?: $raisedAt,
                        'at_ts' => $updatedTs,
                        'seq' => $seq++,
                        'source' => 'inferred',
                        'actor_name' => $bug['updated_by_name'] ?? ($bug['fixed_by_name'] ?? null),
                        'event_label' => $inferredLabel,
                        'reason' => null,
                    ];
                }
            }

            usort($events, function ($a, $b) {
                $ta = $a['at_ts'] ?? 0;
                $tb = $b['at_ts'] ?? 0;
                if ($ta === $tb) {
                    return ($a['seq'] ?? 0) <=> ($b['seq'] ?? 0);
                }
                return $ta <=> $tb;
            });

            $deduped = [];
            foreach ($events as $event) {
                $prev = end($deduped);
                if ($prev && ($prev['status'] ?? null) === ($event['status'] ?? null)) {
                    continue;
                }
                $deduped[] = $event;
            }

            $timeline = [];
            $count = count($deduped);
            for ($i = 0; $i < $count; $i++) {
                $enteredAt = $deduped[$i]['at'] ?? null;
                $enteredTs = $deduped[$i]['at_ts'] ?? null;
                $stepStatus = $deduped[$i]['status'] ?? null;
                if (!$stepStatus || $enteredTs === null) {
                    continue;
                }

                $isCurrent = ($i === $count - 1);
                $exitedAt = null;
                $exitedTs = null;
                if (!$isCurrent) {
                    $exitedAt = $deduped[$i + 1]['at'] ?? null;
                    $exitedTs = $deduped[$i + 1]['at_ts'] ?? null;
                } else {
                    $exitedTs = $nowTs;
                }

                $duration = ($exitedTs !== null && $enteredTs !== null)
                    ? max(0, $exitedTs - $enteredTs)
                    : null;

                $timeline[] = [
                    'kind' => 'status',
                    'status' => $stepStatus,
                    'from_status' => $deduped[$i]['from_status'] ?? null,
                    'entered_at' => $enteredAt,
                    'exited_at' => $isCurrent ? null : $exitedAt,
                    'duration_seconds' => $duration,
                    'duration_label' => $duration !== null ? $formatDuration($duration) : null,
                    'is_current' => $isCurrent,
                    'source' => $deduped[$i]['source'] ?? 'activity',
                    'actor_name' => $deduped[$i]['actor_name'] ?? null,
                    'event_label' => $deduped[$i]['event_label'] ?? null,
                    'reason' => $deduped[$i]['reason'] ?? null,
                ];
            }

            if (empty($timeline)) {
                $timeline[] = [
                    'kind' => 'status',
                    'status' => $status,
                    'from_status' => null,
                    'entered_at' => $raisedAt,
                    'exited_at' => null,
                    'duration_seconds' => $raisedTs !== null ? max(0, $nowTs - $raisedTs) : null,
                    'duration_label' => $raisedTs !== null ? $formatDuration($nowTs - $raisedTs) : null,
                    'is_current' => true,
                    'source' => 'current',
                    'actor_name' => $bug['reporter_name'] ?? null,
                    'event_label' => 'raised',
                    'reason' => null,
                ];
            }

            $closed = $this->closedBugStatuses();
            $isOpen = !in_array(strtolower($status), $closed, true);

            $resolvedAt = null;
            $resolvedTs = null;
            $inProgressTs = null;
            foreach ($timeline as $step) {
                $s = strtolower((string)($step['status'] ?? ''));
                $enteredTs = $parseTs($step['entered_at'] ?? null);
                if ($s === 'in_progress' && $inProgressTs === null) {
                    $inProgressTs = $enteredTs;
                }
                if (in_array($s, $closed, true)) {
                    $resolvedAt = $step['entered_at'] ?? null;
                    $resolvedTs = $enteredTs;
                }
            }

            $endTs = $resolvedTs ?: ($isOpen ? $nowTs : $parseTs($timeline[count($timeline) - 1]['entered_at'] ?? null));
            $riseSeconds = ($raisedTs !== null && $endTs !== null) ? max(0, $endTs - $raisedTs) : null;
            $fixSeconds = null;
            if ($resolvedTs !== null && strtolower($status) === 'fixed') {
                $startFix = $inProgressTs ?: $raisedTs;
                if ($startFix !== null) {
                    $fixSeconds = max(0, $resolvedTs - $startFix);
                }
            }

            $waitSeconds = 0;
            $activeSeconds = 0;
            foreach ($timeline as $step) {
                $s = strtolower((string)($step['status'] ?? ''));
                $dur = (int)($step['duration_seconds'] ?? 0);
                if (in_array($s, $closed, true) && !empty($step['is_current'])) {
                    continue;
                }
                if ($s === 'pending') $waitSeconds += $dur;
                if ($s === 'in_progress') $activeSeconds += $dur;
            }

            $waitShare = ($riseSeconds && $riseSeconds > 0) ? round(($waitSeconds / $riseSeconds) * 100, 1) : null;
            $activeShare = ($riseSeconds && $riseSeconds > 0) ? round(($activeSeconds / $riseSeconds) * 100, 1) : null;
            $fixToCycle = ($riseSeconds && $riseSeconds > 0 && $fixSeconds !== null)
                ? round(($fixSeconds / $riseSeconds) * 100, 1)
                : null;

            $ageSeconds = $raisedTs !== null ? max(0, $nowTs - $raisedTs) : null;

            foreach ($metaEvents as $metaEvent) {
                $timeline[] = $metaEvent;
            }

            $this->handleSuccess("Bug lifecycle retrieved successfully", [
                'bug_id' => $bug['id'],
                'title' => $bug['title'],
                'status' => $status,
                'priority' => $bug['priority'] ?? null,
                'bug_level' => $bug['bug_level'] ?? null,
                'already_raised' => isset($bug['already_raised']) ? (int)$bug['already_raised'] : null,
                'project_id' => $bug['project_id'] ?? null,
                'project_name' => $bug['project_name'] ?? null,
                'raised_at' => $raisedAt,
                'resolved_at' => $resolvedAt,
                'updated_at' => $updatedAt,
                'is_open' => $isOpen,
                'rise_duration_seconds' => $riseSeconds,
                'rise_duration_label' => $riseSeconds !== null ? $formatDuration($riseSeconds) : null,
                'fix_duration_seconds' => $fixSeconds,
                'fix_duration_label' => $fixSeconds !== null ? $formatDuration($fixSeconds) : null,
                'age_seconds' => $ageSeconds,
                'age_label' => $ageSeconds !== null ? $formatDuration($ageSeconds) : null,
                'wait_share_percent' => $waitShare,
                'active_share_percent' => $activeShare,
                'fix_to_cycle_percent' => $fixToCycle,
                'status_timeline' => $timeline,
                'conversion_history' => $conversionHistory,
                'activity_count' => count($activities),
                'actors' => [
                    'reporter_name' => $bug['reporter_name'] ?? null,
                    'updated_by_name' => $bug['updated_by_name'] ?? null,
                    'fixed_by_name' => $bug['fixed_by_name'] ?? null,
                ],
            ]);
        } catch (Exception $e) {
            error_log("BugController::getLifecycle error: " . $e->getMessage());
            $this->handleError("Failed to retrieve bug lifecycle: " . $e->getMessage(), 500);
        }
    }
    
    public function create() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendJsonResponse(405, "Method not allowed");
            return;
        }

        try {
            $decoded = $this->validateToken();
            $data = $this->getRequestData();
            
            if (!isset($data['title']) || !isset($data['description']) || !isset($data['project_id'])) {
                $this->sendJsonResponse(400, "Title, description and project_id are required");
                return;
            }

            require_once __DIR__ . '/../projects/ProjectMemberController.php';
            $projectMemberController = new ProjectMemberController();
            if (!$projectMemberController->hasProjectAccess($decoded->user_id, $data['project_id'])) {
                $this->sendJsonResponse(403, "You do not have access to report bugs for this project");
                return;
            }
            
            $this->conn->beginTransaction();
            
            $id = Utils::generateUUID();
            
            // Get IST time for insertion
            $istTime = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
            $istTimeStr = $istTime->format('Y-m-d H:i:s');
            
            $priority = isset($data['priority']) ? $data['priority'] : 'medium';
            $status = 'pending';
            $expectedResult = isset($data['expected_result']) ? $data['expected_result'] : null;
            $actualResult = isset($data['actual_result']) ? $data['actual_result'] : null;
            $alreadyRaised = $this->parseAlreadyRaisedFlag($data['already_raised'] ?? 0);
            $bugLevel = $this->parseBugLevel($data['bug_level'] ?? 'normal');
            $hasAlreadyRaised = $this->bugsTableHasAlreadyRaisedColumn();
            $hasBugLevel = $this->bugsTableHasBugLevelColumn();

            $columns = [
                'id', 'title', 'description', 'expected_result', 'actual_result',
            ];
            $values = [
                $id,
                $data['title'],
                $data['description'],
                $expectedResult,
                $actualResult,
            ];

            if ($hasAlreadyRaised) {
                $columns[] = 'already_raised';
                $values[] = $alreadyRaised;
            }
            if ($hasBugLevel) {
                $columns[] = 'bug_level';
                $values[] = $bugLevel;
            }

            $columns = array_merge($columns, [
                'project_id', 'reported_by', 'priority', 'status', 'created_at', 'updated_at',
            ]);
            $values = array_merge($values, [
                $data['project_id'],
                $decoded->user_id,
                $priority,
                $status,
                $istTimeStr,
                $istTimeStr,
            ]);

            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $columnList = implode(', ', $columns);
            $stmt = $this->conn->prepare(
                "INSERT INTO bugs ($columnList) VALUES ($placeholders)"
            );
            $stmt->execute($values);

            $syncedBugTypes = [];
            $parsedTypeIds = $this->parseBugTypeIds($data);
            error_log(
                "BugController::create - bug_type_ids parsed=" . json_encode($parsedTypeIds) .
                " post_keys=" . json_encode(array_keys(is_array($data) ? $data : [])) .
                " raw_bug_types=" . json_encode($data['bug_types'] ?? null)
            );
            $syncedBugTypes = $this->syncBugTypes($id, $parsedTypeIds);
            // Re-read from DB so response matches what details view will load
            $syncedBugTypes = $this->getBugTypesForBug($id);

            // Initialize array to collect all uploaded file paths
            $uploadedAttachments = [];

            // Debug: Log received files
            error_log("BugController::create - Received FILES keys: " . json_encode(array_keys($_FILES)));
            if (!empty($_FILES)) {
                foreach ($_FILES as $key => $file) {
                    if (is_array($file) && isset($file['name'])) {
                        // Single file
                        error_log("BugController::create - File key: $key, Name: " . ($file['name'] ?? 'N/A') . ", Error: " . ($file['error'] ?? 'N/A') . ", Size: " . ($file['size'] ?? 'N/A'));
                    } else if (is_array($file) && isset($file[0])) {
                        // Multiple files
                        error_log("BugController::create - File key: $key, Count: " . count($file));
                        foreach ($file as $idx => $f) {
                            if (is_array($f)) {
                                error_log("BugController::create -   [$idx] Name: " . ($f['name'] ?? 'N/A') . ", Error: " . ($f['error'] ?? 'N/A') . ", Size: " . ($f['size'] ?? 'N/A'));
                            }
                        }
                    }
                }
            } else {
                error_log("BugController::create - WARNING: \$_FILES is empty!");
            }

            // Handle screenshots
            if (!empty($_FILES['screenshots'])) {
                $uploadDir = __DIR__ . '/../../uploads/screenshots/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                foreach ($_FILES['screenshots']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['screenshots']['name'][$key];
                    $fileType = $_FILES['screenshots']['type'][$key];
                    $fileError = $_FILES['screenshots']['error'][$key];
                    
                    // Check for upload errors
                    if ($fileError !== UPLOAD_ERR_OK || empty($tmp_name)) {
                        error_log("BugController::create - Skipping screenshot $fileName (Error: $fileError)");
                        continue;
                    }
                    
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        error_log("BugController::create - Saved screenshot: $filePath");
                        $attachmentId = Utils::generateUUID();
                        // Store path relative to the 'uploads' directory
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $stmt = $this->conn->prepare(
                            "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by) 
                             VALUES (?, ?, ?, ?, ?, ?)"
                        );
                        $bugIdForAttachment = (string)$id; // Ensure string type
                        $stmt->execute([
                            $attachmentId,
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $decoded->user_id
                        ]);
                        error_log("BugController::create - Saved attachment: bug_id=$bugIdForAttachment, file=$fileName");
                        // Add the relative path to the list
                        $uploadedAttachments[] = $relativePath;
                        @unlink($tmp_name);
                    }
                }
            }

            // Handle other files
            if (!empty($_FILES['files'])) {
                $uploadDir = __DIR__ . '/../../uploads/files/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                foreach ($_FILES['files']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['files']['name'][$key];
                    $fileType = $_FILES['files']['type'][$key];
                    $fileError = $_FILES['files']['error'][$key];
                    
                    // Check for upload errors
                    if ($fileError !== UPLOAD_ERR_OK || empty($tmp_name)) {
                        error_log("BugController::create - Skipping file $fileName (Error: $fileError)");
                        continue;
                    }
                    
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        error_log("BugController::create - Saved file: $filePath");
                        $attachmentId = Utils::generateUUID();
                        // Store path relative to the 'uploads' directory
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $stmt = $this->conn->prepare(
                            "INSERT INTO bug_attachments (id, bug_id, file_name, file_path, file_type, uploaded_by) 
                             VALUES (?, ?, ?, ?, ?, ?)"
                        );
                        $bugIdForAttachment = (string)$id; // Ensure string type
                        $stmt->execute([
                            $attachmentId,
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $decoded->user_id
                        ]);
                        error_log("BugController::create - Saved attachment: bug_id=$bugIdForAttachment, file=$fileName");
                        // Add the relative path to the list
                        $uploadedAttachments[] = $relativePath;
                        @unlink($tmp_name);
                    }
                }
            }

            // Handle voice notes
            error_log("BugController::create - Checking voice_notes: " . (empty($_FILES['voice_notes']) ? 'EMPTY' : 'NOT EMPTY'));
            if (!empty($_FILES['voice_notes'])) {
                $uploadDir = __DIR__ . '/../../uploads/voice_notes/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                
                error_log("BugController::create - Voice notes count: " . (is_array($_FILES['voice_notes']['tmp_name']) ? count($_FILES['voice_notes']['tmp_name']) : 'NOT ARRAY'));

                foreach ($_FILES['voice_notes']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['voice_notes']['name'][$key];
                    $fileType = $_FILES['voice_notes']['type'][$key];
                    $fileError = $_FILES['voice_notes']['error'][$key];
                    $fileSize = $_FILES['voice_notes']['size'][$key] ?? 0;
                    
                    error_log("BugController::create - Processing voice note [$key]: Name=$fileName, Type=$fileType, Error=$fileError, Size=$fileSize, Tmp=$tmp_name");
                    
                    // Check for upload errors
                    if ($fileError !== UPLOAD_ERR_OK) {
                        error_log("BugController::create - Upload error for voice note $fileName: Code=$fileError (UPLOAD_ERR_OK=" . UPLOAD_ERR_OK . ")");
                        continue;
                    }
                    
                    if (empty($tmp_name) || !is_uploaded_file($tmp_name)) {
                        error_log("BugController::create - Invalid temp file for voice note $fileName: $tmp_name");
                        continue;
                    }
                    
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        error_log("BugController::create - Saved voice note: $filePath");
                        // Store path relative to the 'uploads' directory
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $bugIdForAttachment = (string)$id; // Ensure string type
                        $duration = $this->parseVoiceNoteDurationFromRequest($data, $key);
                        $result = $this->insertBugAttachmentRow(
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $decoded->user_id,
                            null,
                            $duration
                        );
                        error_log("BugController::create - Saved attachment: bug_id=$bugIdForAttachment, file=$fileName, duration=$duration, success=" . ($result ? 'yes' : 'no'));
                        // Add the relative path to the list
                        $uploadedAttachments[] = $relativePath;
                        @unlink($tmp_name);
                    }
                }
            }
            
            $this->conn->commit();
            
            // Fetch attachments from database to include in response
            $this->ensureTesterRetestColumns();
            $durationSelect = $this->bugAttachmentsHasDurationColumn() ? ', duration' : '';
            $contextSelect = $this->bugAttachmentsHasUploadContextColumn() ? ', upload_context' : '';
            $attachStmt = $this->conn->prepare("
                SELECT id, file_name, file_path, file_type, uploaded_by, created_at{$contextSelect}{$durationSelect}
                FROM bug_attachments
                WHERE bug_id = ?
                ORDER BY created_at ASC
            ");
            $attachStmt->execute([$id]);
            $attachments = $attachStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Process attachments to include full URLs
            $processedAttachments = [];
            foreach ($attachments as $attachment) {
                $path = $attachment['file_path'];
                $fullPath = $this->getFullPath($path);
                $processedAttachments[] = [
                    'id' => $attachment['id'],
                    'file_name' => $attachment['file_name'],
                    'file_path' => $attachment['file_path'],
                    'file_type' => $attachment['file_type'],
                    'uploaded_by' => $attachment['uploaded_by'],
                    'created_at' => $attachment['created_at'],
                    'upload_context' => $attachment['upload_context'] ?? null,
                    'duration' => isset($attachment['duration']) && $attachment['duration'] !== null
                        ? (int) $attachment['duration']
                        : null,
                    'full_url' => $fullPath
                ];
            }
            
            error_log("BugController::create - Bug created successfully with " . count($processedAttachments) . " attachments: " . json_encode(array_column($processedAttachments, 'file_name')));
            
            // Use the IST time we already calculated for the response
            $bug = [
                'id' => $id,
                'title' => $data['title'],
                'description' => $data['description'],
                'project_id' => $data['project_id'],
                'reported_by' => $decoded->user_id,
                'priority' => $priority,
                'status' => $status,
                'created_at' => $istTimeStr,
                'updated_at' => $istTimeStr,
                'attachments' => $processedAttachments
            ];
            if ($this->bugsTableHasAlreadyRaisedColumn()) {
                $bug['already_raised'] = $alreadyRaised;
            }
            if ($this->bugsTableHasBugLevelColumn()) {
                $bug['bug_level'] = $bugLevel;
            }
            $bug['bug_types'] = $syncedBugTypes;
            
            $this->spawnBugCreatedNotifications((string)$id);

            // Return to client immediately
            $this->sendJsonResponse(200, "Bug created successfully", [
                'bug' => $bug,
                'uploadedAttachments' => $uploadedAttachments
            ]);
            
        } catch (Exception $e) {
            error_log("BugController::create - Exception: " . $e->getMessage() . " | Trace: " . $e->getTraceAsString());
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }
    
    public function update($id) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendJsonResponse(405, "Method not allowed");
            return;
        }

        try {
            $decoded = $this->validateToken();
            $data = $this->getRequestData();
            
            $updateFields = [];
            $values = [];
            
            if (isset($data['title'])) {
                $updateFields[] = "title = ?";
                $values[] = $data['title'];
            }
            
            if (isset($data['description'])) {
                $updateFields[] = "description = ?";
                $values[] = $data['description'];
            }
            
            if (isset($data['priority'])) {
                $updateFields[] = "priority = ?";
                $values[] = $data['priority'];
            }
            
            if (isset($data['status'])) {
                $data['id'] = $id;
                $this->appendStatusUpdate($updateFields, $values, $data);
            }
            
            if (isset($data['fix_description'])) {
                $updateFields[] = "fix_description = ?";
                $values[] = $data['fix_description'];
            }
            
            if (isset($data['fixed_by'])) {
                $updateFields[] = "fixed_by = ?";
                $values[] = $data['fixed_by'];
            }
            
            if (empty($updateFields)) {
                $this->sendJsonResponse(400, "No fields to update");
                return;
            }
            
            // Always set updated_at and updated_by when a bug is updated
            $updateFields[] = "updated_at = CURRENT_TIMESTAMP()";
            $updateFields[] = "updated_by = ?";
            $values[] = $decoded->user_id; // Set the current user as the one who updated the bug
            
            $query = "UPDATE bugs SET " . implode(", ", $updateFields) . " WHERE id = ?";
            $values[] = $id;
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute($values);
            
            if ($stmt->rowCount() === 0) {
                $this->sendJsonResponse(404, "Bug not found");
                return;
            }
            
            $this->sendJsonResponse(200, "Bug updated successfully");
            
        } catch (Exception $e) {
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }

    public function delete($id, $permanent = false) {
        try {
            $decoded = $this->validateToken();
            
            // First, get the bug to check who reported it and get details for logging
            $checkQuery = "SELECT reported_by, title, project_id, deleted_at FROM bugs WHERE id = :id";
            $checkStmt = $this->conn->prepare($checkQuery);
            $checkStmt->bindParam(':id', $id);
            $checkStmt->execute();
            $bug = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$bug) {
                $this->sendJsonResponse(404, "Bug not found");
                return;
            }

            if (!empty($bug['deleted_at']) && !$permanent) {
                $this->sendJsonResponse(404, "Bug not found");
                return;
            }
            
            // Check if user has permission to delete
            // Only admins and the original reporter can delete
            if ($decoded->role !== 'admin' && $decoded->user_id !== $bug['reported_by']) {
                $this->sendJsonResponse(403, "You don't have permission to delete this bug. Only the reporter and admins can delete bugs.");
                return;
            }

            if (!$permanent) {
                require_once __DIR__ . '/../recycle_bin/RecycleBinService.php';
                $rb = new RecycleBinService($this->conn);
                $rb->softDelete('bug', $id, $decoded->user_id, [
                    'title' => $bug['title'],
                    'project_id' => $bug['project_id'],
                ]);
                try {
                    $logger = ActivityLogger::getInstance();
                    $logger->logBugDeleted(
                        $decoded->user_id,
                        $bug['project_id'],
                        $id,
                        $bug['title'],
                        ['deleted_by_role' => $decoded->role, 'soft_delete' => true]
                    );
                } catch (Exception $e) {
                    error_log("Failed to log bug deletion activity: " . $e->getMessage());
                }
                $this->sendJsonResponse(200, "Bug moved to recycle bin");
                return;
            }
            
            $this->conn->beginTransaction();

            // Fetch all attachment file paths for this bug
            $attachmentQuery = "SELECT file_path FROM bug_attachments WHERE bug_id = :id";
            $attachmentStmt = $this->conn->prepare($attachmentQuery);
            $attachmentStmt->bindParam(':id', $id);
            $attachmentStmt->execute();
            $attachments = $attachmentStmt->fetchAll(PDO::FETCH_ASSOC);

            // Delete files from filesystem
            foreach ($attachments as $attachment) {
                $filePath = __DIR__ . '/../../' . $attachment['file_path'];
                if (file_exists(filename: $filePath)) {
                    @unlink($filePath);
                }
            }

            // Delete bug (cascading will handle attachments and dashboard relations)
            $query = "DELETE FROM bugs WHERE id = :id";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':id', $id);

            if ($stmt->execute()) {
                $this->conn->commit();

                // Log activity
                try {
                    $logger = ActivityLogger::getInstance();
                    $logger->logBugDeleted(
                        $decoded->user_id,
                        $bug['project_id'],
                        $id,
                        $bug['title'],
                        [
                            'attachments_count' => count($attachments),
                            'deleted_by_role' => $decoded->role
                        ]
                    );
                } catch (Exception $e) {
                    error_log("Failed to log bug deletion activity: " . $e->getMessage());
                }

                $this->sendJsonResponse(200, "Bug and attachments deleted successfully");
                return;
            }

            $this->conn->rollBack();
            $this->sendJsonResponse(500, "Failed to delete bug");
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }

    /**
     * Why: "Fixed in period" must follow when the bug was fixed, not bugs.updated_at.
     * Housekeeping writes (user force-delete nulling fixed_by, project auto-verify) bump
     * updated_at on hundreds of old fixed bugs at once, which made Today / This month
     * report the all-time fixed total. Fix time = latest `bug_fixed` activity, else the
     * first `bug_updated` logged with status fixed, else updated_at for bugs that predate
     * activity logging.
     *
     * @return array{sql:string,params:array<int,mixed>} WHERE clause (with leading JOINs) for `FROM bugs b`
     */
    private function dashboardFixedInPeriodScope(string $from, string $to, $accessUserId = null): array
    {
        $sql = "LEFT JOIN (
                    SELECT CAST(pa.related_id AS CHAR) AS bug_id, MAX(pa.created_at) AS fixed_at
                    FROM project_activities pa
                    WHERE pa.activity_type = 'bug_fixed'
                    GROUP BY CAST(pa.related_id AS CHAR)
                ) fx ON fx.bug_id = CAST(b.id AS CHAR)
                LEFT JOIN (
                    SELECT CAST(pa.related_id AS CHAR) AS bug_id, MIN(pa.created_at) AS fixed_at
                    FROM project_activities pa
                    WHERE pa.activity_type = 'bug_updated'
                      AND pa.metadata LIKE '%\"status\":\"fixed\"%'
                    GROUP BY CAST(pa.related_id AS CHAR)
                ) fu ON fu.bug_id = CAST(b.id AS CHAR)
                WHERE " . $this->bugRecycleBinExclude('b') . "
                  AND b.status = 'fixed'
                  AND DATE(COALESCE(fx.fixed_at, fu.fixed_at, b.updated_at)) BETWEEN ? AND ?";
        $params = [$from, $to];
        if ($accessUserId) {
            $sql .= " AND b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
            $params[] = $accessUserId;
            $params[] = $accessUserId;
        }
        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * Why: Ops Dashboard KPIs need full DB COUNTs (optionally period-scoped).
     * Sampling rows (e.g. LIMIT 500) falsely caps Fixed at 500.
     *
     * Period rule matches the dashboard UI: created_at OR updated_at falls in range.
     *
     * @param string|null $from Y-m-d inclusive
     * @param string|null $to Y-m-d inclusive
     * @param string|null $accessUserId Non-admin project membership scope
     */
    public function getDashboardStats($from = null, $to = null, $accessUserId = null) {
        try {
            $this->validateToken();
            if (!$this->conn) {
                throw new Exception("Database connection failed");
            }

            $from = is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : null;
            $to = is_string($to) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? $to : null;
            if ($from && $to && $from > $to) {
                $tmp = $from;
                $from = $to;
                $to = $tmp;
            }

            $where = [$this->bugRecycleBinExclude('b')];
            $params = [];

            if ($accessUserId) {
                $where[] = "b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $params[] = $accessUserId;
                $params[] = $accessUserId;
            }

            if ($from && $to) {
                $where[] = "(
                    DATE(b.created_at) BETWEEN ? AND ?
                    OR DATE(b.updated_at) BETWEEN ? AND ?
                )";
                $params[] = $from;
                $params[] = $to;
                $params[] = $from;
                $params[] = $to;
            }

            $whereSql = !empty($where) ? (' WHERE ' . implode(' AND ', $where)) : '';

            $sql = "
                SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN b.status = 'pending' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN b.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress,
                    SUM(CASE WHEN b.status = 'fixed' THEN 1 ELSE 0 END) AS fixed,
                    SUM(CASE WHEN b.status = 'declined' THEN 1 ELSE 0 END) AS declined,
                    SUM(CASE WHEN b.status = 'rejected' THEN 1 ELSE 0 END) AS rejected,
                    SUM(CASE WHEN b.status = 'duplicate' THEN 1 ELSE 0 END) AS duplicate,
                    SUM(CASE WHEN b.status IN ('pending', 'in_progress') THEN 1 ELSE 0 END) AS open_count,
                    SUM(CASE WHEN b.status IN ('fixed', 'rejected') THEN 1 ELSE 0 END) AS resolved,
                    SUM(CASE WHEN b.status IN ('pending', 'in_progress') AND b.priority = 'high' THEN 1 ELSE 0 END) AS open_high,
                    SUM(CASE WHEN b.status IN ('pending', 'in_progress') AND b.priority = 'medium' THEN 1 ELSE 0 END) AS open_medium,
                    SUM(CASE WHEN b.status IN ('pending', 'in_progress') AND b.priority = 'low' THEN 1 ELSE 0 END) AS open_low
                FROM bugs b
                {$whereSql}
            ";

            $stmt = $this->conn->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

            $pending = (int) ($row['pending'] ?? 0);
            $inProgress = (int) ($row['in_progress'] ?? 0);
            $fixed = (int) ($row['fixed'] ?? 0);
            $declined = (int) ($row['declined'] ?? 0);
            $rejected = (int) ($row['rejected'] ?? 0);
            $duplicate = (int) ($row['duplicate'] ?? 0);
            $open = (int) ($row['open_count'] ?? ($pending + $inProgress));

            // Why: "Raised" = bugs filed in the window (created_at), not touch-by-update noise.
            $raised = (int) ($row['total'] ?? 0);
            if ($from && $to) {
                $raisedWhere = [$this->bugRecycleBinExclude('b'), 'DATE(b.created_at) BETWEEN ? AND ?'];
                $raisedParams = [$from, $to];
                if ($accessUserId) {
                    $raisedWhere[] = "b.project_id IN (
                        SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                        UNION
                        SELECT DISTINCT id FROM projects WHERE created_by = ?
                    )";
                    $raisedParams[] = $accessUserId;
                    $raisedParams[] = $accessUserId;
                }
                $raisedSql = ' WHERE ' . implode(' AND ', $raisedWhere);
                $raisedStmt = $this->conn->prepare("SELECT COUNT(*) AS total FROM bugs b{$raisedSql}");
                $raisedStmt->execute($raisedParams);
                $raised = (int) ($raisedStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
            }

            $fixedScope = null;
            if ($from && $to) {
                $fixedScope = $this->dashboardFixedInPeriodScope($from, $to, $accessUserId);
                $fixedStmt = $this->conn->prepare("SELECT COUNT(*) AS total FROM bugs b {$fixedScope['sql']}");
                $fixedStmt->execute($fixedScope['params']);
                $fixed = (int) ($fixedStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
            }

            $retests = [
                'pending' => 0,
                'verified_fixed' => 0,
                'still_broken' => 0,
                'not_retested' => 0,
                'retested' => 0,
                'total' => 0,
            ];

            if ($this->bugsTableHasTesterRetestColumns()) {
                $retestWhere = $where;
                $retestParams = $params;

                if ($fixedScope) {
                    $pendingStmt = $this->conn->prepare(
                        "SELECT COUNT(*) AS total FROM bugs b {$fixedScope['sql']} AND b.tester_retested IS NULL"
                    );
                    $pendingStmt->execute($fixedScope['params']);
                } else {
                    $pendingWhere = array_merge($retestWhere, ["b.status = 'fixed'", 'b.tester_retested IS NULL']);
                    $pendingSql = ' WHERE ' . implode(' AND ', $pendingWhere);
                    $pendingStmt = $this->conn->prepare("SELECT COUNT(*) AS total FROM bugs b{$pendingSql}");
                    $pendingStmt->execute($retestParams);
                }
                $retests['pending'] = (int) ($pendingStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                $historyWhere = array_merge($retestWhere, ['b.tester_retested IS NOT NULL']);
                if ($from && $to) {
                    $historyWhere[] = 'DATE(COALESCE(b.tester_verified_at, b.updated_at)) BETWEEN ? AND ?';
                    $retestParams[] = $from;
                    $retestParams[] = $to;
                }
                $historySql = ' WHERE ' . implode(' AND ', $historyWhere);
                $historyStmt = $this->conn->prepare(
                    "SELECT
                        COUNT(*) AS total,
                        SUM(CASE WHEN b.tester_retested = 1 AND b.tester_issue_fixed = 1 THEN 1 ELSE 0 END) AS verified_fixed,
                        SUM(CASE WHEN b.tester_retested = 1 AND b.tester_issue_fixed = 0 THEN 1 ELSE 0 END) AS still_broken,
                        SUM(CASE WHEN b.tester_retested = 0 THEN 1 ELSE 0 END) AS not_retested,
                        SUM(CASE WHEN b.tester_retested = 1 AND b.tester_issue_fixed IS NULL THEN 1 ELSE 0 END) AS retested
                     FROM bugs b{$historySql}"
                );
                $historyStmt->execute($retestParams);
                $historyRow = $historyStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $retests['verified_fixed'] = (int) ($historyRow['verified_fixed'] ?? 0);
                $retests['still_broken'] = (int) ($historyRow['still_broken'] ?? 0);
                $retests['not_retested'] = (int) ($historyRow['not_retested'] ?? 0);
                $retests['retested'] = (int) ($historyRow['retested'] ?? 0);
                $retests['total'] = (int) ($historyRow['total'] ?? 0);
            }

            return [
                'from' => $from,
                'to' => $to,
                'pending' => $pending,
                'in_progress' => $inProgress,
                'fixed' => $fixed,
                'declined' => $declined,
                'rejected' => $rejected,
                'duplicate' => $duplicate,
                'open' => $open,
                'raised' => $raised,
                'resolved' => $fixedScope ? ($fixed + $rejected) : (int) ($row['resolved'] ?? ($fixed + $rejected)),
                'total' => $fixedScope
                    ? ($pending + $inProgress + $fixed + $declined + $rejected + $duplicate)
                    : (int) ($row['total'] ?? ($pending + $inProgress + $fixed + $declined + $rejected + $duplicate)),
                'open_priority' => [
                    'high' => (int) ($row['open_high'] ?? 0),
                    'medium' => (int) ($row['open_medium'] ?? 0),
                    'low' => (int) ($row['open_low'] ?? 0),
                ],
                'retests' => $retests,
            ];
        } catch (Exception $e) {
            error_log('getDashboardStats error: ' . $e->getMessage());
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Why: List bugs with server-side filters + accurate COUNT totals so Bugs/Fixes
     * badges and pagination match full DB counts (not a 1,000-row client sample).
     *
     * @param string|null $status Single status or CSV (e.g. pending,in_progress)
     * @param array $filters Optional: search, priority, fixed_by, bug_type_id,
     *                       access_user_id (non-admin scope), facet_user_id (tab badges)
     */
    public function getAllBugs($projectId = null, $page = 1, $limit = 10, $status = null, $userId = null, array $filters = []) {
        try {
            $this->validateToken();

            if (!$this->conn) {
                throw new Exception("Database connection failed");
            }

            // Prevent INT updated_by JOIN fan-out before list/cache runs
            $this->ensureBugActorColumnsAreUuid();

            $page = max(1, (int) $page);
            $limit = max(1, min(1000, (int) $limit));

            $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
            $priority = isset($filters['priority']) ? trim((string) $filters['priority']) : '';
            $fixedBy = isset($filters['fixed_by']) ? trim((string) $filters['fixed_by']) : '';
            $bugTypeId = isset($filters['bug_type_id']) ? trim((string) $filters['bug_type_id']) : '';
            $verificationFilter = isset($filters['verification_filter'])
                ? trim((string) $filters['verification_filter'])
                : '';
            $verifiedFrom = isset($filters['verified_from'])
                ? trim((string) $filters['verified_from'])
                : '';
            $verifiedTo = isset($filters['verified_to'])
                ? trim((string) $filters['verified_to'])
                : '';
            $sort = isset($filters['sort']) ? trim((string) $filters['sort']) : '';
            $accessUserId = isset($filters['access_user_id']) ? $filters['access_user_id'] : null;
            $facetUserId = isset($filters['facet_user_id']) ? $filters['facet_user_id'] : null;

            $allowedStatuses = ['pending', 'in_progress', 'fixed', 'declined', 'rejected', 'duplicate'];
            $statusList = [];
            if ($status !== null && $status !== '') {
                foreach (explode(',', (string) $status) as $part) {
                    $part = strtolower(trim($part));
                    if (in_array($part, $allowedStatuses, true)) {
                        $statusList[] = $part;
                    }
                }
                $statusList = array_values(array_unique($statusList));
            }
            $statusKey = !empty($statusList) ? implode(',', $statusList) : 'all';

            $cacheKey = 'bugs_v9_' . md5(json_encode([
                $projectId, $page, $limit, $statusKey, $userId,
                $search, $priority, $fixedBy, $bugTypeId, $verificationFilter,
                $verifiedFrom, $verifiedTo, $sort, $accessUserId, $facetUserId,
            ]));
            $cachedResult = $this->getCache($cacheKey);
            if ($cachedResult !== null) {
                return $cachedResult;
            }

            $countQuery = "SELECT COUNT(*) as total FROM bugs b";
            $where = [$this->bugRecycleBinExclude('b')];
            $countParams = [];

            // Scope to projects the non-admin user can access
            if ($accessUserId) {
                $accessSql = "b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $where[] = $accessSql;
                $countParams[] = $accessUserId;
                $countParams[] = $accessUserId;
            }

            if ($projectId) {
                $where[] = "b.project_id = ?";
                $countParams[] = $projectId;
            }

            if (count($statusList) === 1) {
                $where[] = "b.status = ?";
                $countParams[] = $statusList[0];
            } elseif (count($statusList) > 1) {
                $placeholders = implode(',', array_fill(0, count($statusList), '?'));
                $where[] = "b.status IN ($placeholders)";
                foreach ($statusList as $s) {
                    $countParams[] = $s;
                }
            }

            if ($userId) {
                $where[] = "b.reported_by = ?";
                $countParams[] = $userId;
            }

            if ($fixedBy !== '') {
                // Match UI fixer identity: prefer fixed_by, fall back to updated_by.
                // CAST avoids TRIM/illegal-mix failures on legacy INT actor columns.
                $where[] = "COALESCE(NULLIF(TRIM(CAST(b.fixed_by AS CHAR)), ''), CAST(b.updated_by AS CHAR)) = ?";
                $countParams[] = $fixedBy;
            }

            if ($priority !== '' && in_array($priority, ['high', 'medium', 'low'], true)) {
                $where[] = "b.priority = ?";
                $countParams[] = $priority;
            }

            if ($search !== '') {
                $where[] = "(b.title LIKE ? OR b.description LIKE ? OR CAST(b.id AS CHAR) LIKE ?)";
                $like = '%' . $search . '%';
                $countParams[] = $like;
                $countParams[] = $like;
                $countParams[] = $like;
            }

            if ($bugTypeId !== '' && $this->bugTypesTablesExist()) {
                // Why: bugs.id vs bug_bug_types.bug_id can differ in collation; bare `=` 500s.
                $where[] = "EXISTS (
                    SELECT 1 FROM bug_bug_types j
                    WHERE j.bug_id COLLATE utf8mb4_unicode_ci = CAST(b.id AS CHAR) COLLATE utf8mb4_unicode_ci
                      AND j.bug_type_id COLLATE utf8mb4_unicode_ci = CAST(? AS CHAR) COLLATE utf8mb4_unicode_ci
                )";
                $countParams[] = $bugTypeId;
            }

            $verificationSql = $verificationFilter !== '' && $verificationFilter !== 'all'
                ? $this->verificationFilterSql($verificationFilter)
                : null;
            if ($verificationSql !== null) {
                $where[] = $verificationSql;
            }

            if (
                $verifiedFrom !== ''
                && $verifiedTo !== ''
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $verifiedFrom)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $verifiedTo)
            ) {
                $rangeFrom = $verifiedFrom <= $verifiedTo ? $verifiedFrom : $verifiedTo;
                $rangeTo = $verifiedFrom <= $verifiedTo ? $verifiedTo : $verifiedFrom;
                $where[] = "DATE(COALESCE(b.tester_verified_at, b.updated_at)) BETWEEN ? AND ?";
                $countParams[] = $rangeFrom;
                $countParams[] = $rangeTo;
            }

            $whereSql = !empty($where) ? (" WHERE " . implode(" AND ", $where)) : "";
            $countQuery .= $whereSql;

            $countStmt = $this->conn->prepare($countQuery);
            $countStmt->execute($countParams);
            $totalBugs = (int) ($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

            // Why: Paginate unique bug ids FIRST — dedupe-after-LIMIT shrinks pages (1-10 of 73 → 1 row).
            $offset = ($page - 1) * $limit;
            $orderSql = $sort === 'verified_at'
                ? 'COALESCE(b.tester_verified_at, b.updated_at) DESC'
                : 'b.created_at DESC';
            $idQuery = "SELECT b.id FROM bugs b{$whereSql} ORDER BY {$orderSql} LIMIT ? OFFSET ?";
            $idParams = array_merge($countParams, [(int) $limit, (int) $offset]);
            $idStmt = $this->conn->prepare($idQuery);
            $idStmt->execute($idParams);
            $pageIds = array_column($idStmt->fetchAll(PDO::FETCH_ASSOC), 'id');

            $bugs = [];
            if (!empty($pageIds)) {
                $inPlaceholders = implode(',', array_fill(0, count($pageIds), '?'));
                $fieldPlaceholders = implode(',', array_fill(0, count($pageIds), '?'));
                $hasRetest = $this->bugsTableHasTesterRetestColumns();
                $retesterSelect = $hasRetest ? ', retester.username as tester_verified_by_name' : '';
                $retesterJoin = $hasRetest
                    ? 'LEFT JOIN users retester ON b.tester_verified_by = retester.id'
                    : '';
                $detailQuery = "SELECT b.*, 
                     " . $this->bugActorUsernameSelectSql('reported_by', 'reporter_name') . ",
                     p.name as project_name,
                     " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name') . ",
                     " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name') . "
                     {$retesterSelect}
                     FROM bugs b
                     LEFT JOIN projects p ON CAST(b.project_id AS CHAR) = CAST(p.id AS CHAR)
                     {$retesterJoin}
                     WHERE b.id IN ($inPlaceholders)
                     ORDER BY FIELD(b.id, $fieldPlaceholders)";
                $detailStmt = $this->conn->prepare($detailQuery);
                $detailStmt->execute(array_merge($pageIds, $pageIds));
                $bugs = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            if (!empty($bugs)) {
                $bugIds = array_column($bugs, 'id');
                $placeholders = str_repeat('?,', count($bugIds) - 1) . '?';

                $this->ensureTesterRetestColumns();
                $durationSelect = $this->bugAttachmentsHasDurationColumn() ? ', duration' : '';
                $attachmentQuery = "SELECT bug_id, id, file_name, file_path, file_type{$durationSelect}
                                  FROM bug_attachments 
                                  WHERE bug_id IN ($placeholders)
                                  ORDER BY bug_id, id";

                $attachmentStmt = $this->conn->prepare($attachmentQuery);
                $attachmentStmt->execute($bugIds);
                $allAttachments = $attachmentStmt->fetchAll(PDO::FETCH_ASSOC);

                $attachmentsByBug = [];
                foreach ($allAttachments as $attachment) {
                    $attachmentsByBug[$attachment['bug_id']][] = $attachment;
                }

                foreach ($bugs as &$bug) {
                    $bug['attachments'] = $attachmentsByBug[$bug['id']] ?? [];
                }
                unset($bug);
                $this->attachBugTypesToBugs($bugs);
            }

            // Facet totals for badges (same project/access scope; not narrowed by list filters)
            $facetWhere = [$this->bugRecycleBinExclude('b')];
            $facetParams = [];
            if ($accessUserId) {
                $facetWhere[] = "b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $facetParams[] = $accessUserId;
                $facetParams[] = $accessUserId;
            }
            if ($projectId) {
                $facetWhere[] = "b.project_id = ?";
                $facetParams[] = $projectId;
            }
            $facetSql = !empty($facetWhere) ? (" WHERE " . implode(" AND ", $facetWhere)) : "";

            $verificationFacetSql = '';
            if ($verificationFilter !== '' && $verificationFilter !== 'all') {
                $verificationSqlPart = $this->verificationFilterSql($verificationFilter);
                if ($verificationSqlPart) {
                    $verificationFacetSql = ' AND ' . $verificationSqlPart;
                }
            }
            $resolvedStatusSql = ($verificationFilter !== '' && $verificationFilter !== 'all')
                ? "b.status = 'fixed'"
                : "b.status IN ('fixed', 'rejected')";

            $openRow = $this->conn->prepare(
                "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                (!empty($facetWhere) ? " AND " : " WHERE ") .
                "b.status IN ('pending', 'in_progress')"
            );
            $openParams = $facetParams;
            $openRow->execute($openParams);
            $openCount = (int) ($openRow->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

            $resolvedRow = $this->conn->prepare(
                "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                (!empty($facetWhere) ? " AND " : " WHERE ") .
                "{$resolvedStatusSql}{$verificationFacetSql}"
            );
            $resolvedRow->execute($facetParams);
            $resolvedCount = (int) ($resolvedRow->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

            $myOpenCount = 0;
            $myResolvedCount = 0;
            if ($facetUserId) {
                $myOpenStmt = $this->conn->prepare(
                    "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                    (!empty($facetWhere) ? " AND " : " WHERE ") .
                    "b.status IN ('pending', 'in_progress') AND b.reported_by = ?"
                );
                $myOpenParams = array_merge($facetParams, [$facetUserId]);
                $myOpenStmt->execute($myOpenParams);
                $myOpenCount = (int) ($myOpenStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                $myResolvedStmt = $this->conn->prepare(
                    "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                    (!empty($facetWhere) ? " AND " : " WHERE ") .
                    "{$resolvedStatusSql}{$verificationFacetSql}
                     AND COALESCE(NULLIF(TRIM(CAST(b.fixed_by AS CHAR)), ''), CAST(b.updated_by AS CHAR)) = ?"
                );
                $myResolvedParams = array_merge($facetParams, [$facetUserId]);
                $myResolvedStmt->execute($myResolvedParams);
                $myResolvedCount = (int) ($myResolvedStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
            }

            $this->ensureTesterRetestColumns();
            $retestPendingCount = 0;
            $myRetestPendingCount = 0;
            if ($this->bugsTableHasTesterRetestColumns()) {
                $retestPendingStmt = $this->conn->prepare(
                    "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                    (!empty($facetWhere) ? " AND " : " WHERE ") .
                    "b.status = 'fixed' AND b.tester_retested IS NULL"
                );
                $retestPendingStmt->execute($facetParams);
                $retestPendingCount = (int) ($retestPendingStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                if ($facetUserId) {
                    $myRetestPendingStmt = $this->conn->prepare(
                        "SELECT COUNT(*) as total FROM bugs b{$facetSql}" .
                        (!empty($facetWhere) ? " AND " : " WHERE ") .
                        "b.status = 'fixed' AND b.tester_retested IS NULL AND b.reported_by = ?"
                    );
                    $myRetestPendingParams = array_merge($facetParams, [$facetUserId]);
                    $myRetestPendingStmt->execute($myRetestPendingParams);
                    $myRetestPendingCount = (int) ($myRetestPendingStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
                }
            }

            $response = [
                'bugs' => $bugs,
                'pagination' => [
                    'currentPage' => $page,
                    'totalPages' => $limit > 0 ? (int) ceil($totalBugs / $limit) : 1,
                    'totalBugs' => $totalBugs,
                    'limit' => $limit,
                    'pendingBugsCount' => $openCount,
                    'counts' => [
                        'open' => $openCount,
                        'resolved' => $resolvedCount,
                        'myOpen' => $myOpenCount,
                        'myResolved' => $myResolvedCount,
                        'retestPending' => $retestPendingCount,
                        'myRetestPending' => $myRetestPendingCount,
                    ],
                ],
            ];

            $this->setCache($cacheKey, $response, 120);

            return $response;

        } catch (PDOException $e) {
            error_log('getAllBugs PDO error: ' . $e->getMessage());
            throw new Exception("Failed to retrieve bugs: " . $e->getMessage());
        } catch (Exception $e) {
            error_log('getAllBugs error: ' . $e->getMessage());
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Common bugs: already raised and/or duplicate titles within a project.
     * Org-wide catalog for duplicate checking (scoped only when scopeUserId is passed).
     */
    public function getCommonBugs($page = 1, $limit = 20, $projectId = null, $reason = 'all', $scopeUserId = null) {
        try {
            if (!$this->conn) {
                throw new Exception("Database connection failed");
            }

            $page = max(1, (int) $page);
            $limit = max(1, min(1000, (int) $limit));
            $offset = ($page - 1) * $limit;
            $reason = in_array($reason, ['all', 'already_raised', 'duplicate'], true) ? $reason : 'all';
            $hasAlreadyRaised = $this->bugsTableHasAlreadyRaisedColumn();

            $bugLivePlain = $this->bugRecycleBinExclude('');
            $dupSubquery = "
                SELECT project_id, LOWER(TRIM(title)) AS norm_title, COUNT(*) AS duplicate_count
                FROM bugs
                WHERE {$bugLivePlain}
                GROUP BY project_id, LOWER(TRIM(title))
                HAVING COUNT(*) > 1
            ";

            $alreadyRaisedCondition = $hasAlreadyRaised ? 'b.already_raised = 1' : '0 = 1';
            $commonCondition = "({$alreadyRaisedCondition} OR COALESCE(dup.duplicate_count, 0) > 1)";

            $from = "
                FROM bugs b
                LEFT JOIN projects p ON CAST(p.id AS CHAR) = CAST(b.project_id AS CHAR)
                LEFT JOIN ({$dupSubquery}) dup
                    ON CAST(dup.project_id AS CHAR) = CAST(b.project_id AS CHAR)
                    AND LOWER(TRIM(b.title)) = dup.norm_title
            ";

            $where = 'WHERE ' . $this->bugRecycleBinExclude('b') . " AND {$commonCondition}";
            $params = [];

            if ($projectId) {
                $where .= ' AND b.project_id = ?';
                $params[] = $projectId;
            }

            if ($scopeUserId) {
                if ($projectId && !$this->userHasProjectAccess($scopeUserId, $projectId)) {
                    throw new Exception('You do not have access to this project');
                }

                $where .= " AND b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $params[] = $scopeUserId;
                $params[] = $scopeUserId;
            }

            if ($reason === 'already_raised' && $hasAlreadyRaised) {
                $where .= ' AND b.already_raised = 1';
            } elseif ($reason === 'duplicate') {
                $where .= ' AND COALESCE(dup.duplicate_count, 0) > 1';
            }

            $countStmt = $this->conn->prepare("SELECT COUNT(*) AS total {$from} {$where}");
            $countStmt->execute($params);
            $totalBugs = (int) ($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

            $alreadyRaisedSelect = $hasAlreadyRaised ? 'b.already_raised' : '0 AS already_raised';
            $select = "
                SELECT b.*,
                       " . $this->bugActorUsernameSelectSql('reported_by', 'reporter_name') . ",
                       p.name AS project_name,
                       COALESCE(dup.duplicate_count, 0) AS duplicate_count,
                       {$alreadyRaisedSelect}
                {$from}
                {$where}
                ORDER BY b.created_at DESC
                LIMIT ? OFFSET ?
            ";

            $listParams = array_merge($params, [$limit, $offset]);
            $stmt = $this->conn->prepare($select);
            $stmt->execute($listParams);
            $bugs = $this->dedupeBugsById($stmt->fetchAll(PDO::FETCH_ASSOC));

            $developersByProject = [];
            if (!empty($bugs)) {
                $projectIds = array_values(array_unique(array_filter(array_column($bugs, 'project_id'))));
                if (!empty($projectIds)) {
                    $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
                    $devStmt = $this->conn->prepare("
                        SELECT pm.project_id, u.id, u.username
                        FROM project_members pm
                        INNER JOIN users u ON pm.user_id = u.id
                        WHERE u.role = 'developer' AND pm.project_id IN ({$placeholders})
                        ORDER BY u.username ASC
                    ");
                    $devStmt->execute($projectIds);
                    foreach ($devStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $pid = $row['project_id'];
                        if (!isset($developersByProject[$pid])) {
                            $developersByProject[$pid] = [];
                        }
                        $developersByProject[$pid][] = [
                            'id' => (string) $row['id'],
                            'username' => $row['username'],
                        ];
                    }
                }
            }

            $summaryWhere = 'WHERE ' . $commonCondition;
            $summaryParams = [];
            if ($projectId) {
                $summaryWhere .= ' AND b.project_id = ?';
                $summaryParams[] = $projectId;
            }
            if ($scopeUserId) {
                $summaryWhere .= " AND b.project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $summaryParams[] = $scopeUserId;
                $summaryParams[] = $scopeUserId;
            }

            $summarySql = "
                SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN " . ($hasAlreadyRaised ? 'b.already_raised = 1' : '0') . " THEN 1 ELSE 0 END) AS already_raised_count,
                    SUM(CASE WHEN COALESCE(dup.duplicate_count, 0) > 1 THEN 1 ELSE 0 END) AS duplicate_count
                {$from}
                {$summaryWhere}
            ";
            $summaryStmt = $this->conn->prepare($summarySql);
            $summaryStmt->execute($summaryParams);
            $summaryRow = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

            foreach ($bugs as &$bug) {
                $reasons = [];
                if ($hasAlreadyRaised && $this->parseAlreadyRaisedFlag($bug['already_raised'] ?? 0)) {
                    $reasons[] = 'already_raised';
                }
                if ((int) ($bug['duplicate_count'] ?? 0) > 1) {
                    $reasons[] = 'duplicate';
                }
                $bug['common_reasons'] = $reasons;
                $bug['project_developers'] = $developersByProject[$bug['project_id']] ?? [];
                $bug['already_raised'] = $hasAlreadyRaised
                    ? (bool) $this->parseAlreadyRaisedFlag($bug['already_raised'] ?? 0)
                    : false;
            }
            unset($bug);

            return [
                'bugs' => $bugs,
                'pagination' => [
                    'currentPage' => $page,
                    'totalPages' => $limit > 0 ? (int) ceil($totalBugs / $limit) : 1,
                    'totalBugs' => $totalBugs,
                    'limit' => $limit,
                ],
                'summary' => [
                    'total' => (int) ($summaryRow['total'] ?? 0),
                    'already_raised_count' => (int) ($summaryRow['already_raised_count'] ?? 0),
                    'duplicate_count' => (int) ($summaryRow['duplicate_count'] ?? 0),
                ],
            ];
        } catch (PDOException $e) {
            throw new Exception('Failed to retrieve common bugs');
        } catch (Exception $e) {
            throw new Exception($e->getMessage());
        }
    }

    private function userHasProjectAccess($userId, $projectId) {
        $stmt = $this->conn->prepare("
            SELECT 1 FROM project_members WHERE user_id = ? AND project_id = ?
            UNION
            SELECT 1 FROM projects WHERE created_by = ? AND id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId, $projectId, $userId, $projectId]);
        return (bool) $stmt->fetch();
    }

    public function updateBug($data) {
        try {
            if (empty($data['id'])) {
                throw new Exception("Bug ID is required");
            }

            $this->conn->beginTransaction();

            // Check if bug exists and capture previous status + classification for journey logging
            $checkStmt = $this->conn->prepare("SELECT * FROM bugs WHERE id = ?");
            $checkStmt->execute([$data['id']]);
            $existingBug = $checkStmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$existingBug) {
                throw new Exception("Bug not found");
            }
            $previousStatus = (string) ($existingBug['status'] ?? '');
            $oldTypes = $this->getBugTypesForBug((string) $data['id']);
            $reopenedAfterFailedVerification = $this->applyFailedVerificationReopen($data, $previousStatus);

            // Build update query
            $updateFields = [];
            $params = [];
            
            if (isset($data['title'])) {
                $updateFields[] = "title = ?";
                $params[] = $data['title'];
            }
            if (isset($data['description'])) {
                $updateFields[] = "description = ?";
                $params[] = $data['description'];
            }
            // Allow updating expected_result if provided (including empty string => NULL)
            if (array_key_exists('expected_result', $data)) {
                $updateFields[] = "expected_result = ?";
                $params[] = ($data['expected_result'] === '' ? null : $data['expected_result']);
            }
            // Allow updating actual_result if provided (including empty string => NULL)
            if (array_key_exists('actual_result', $data)) {
                $updateFields[] = "actual_result = ?";
                $params[] = ($data['actual_result'] === '' ? null : $data['actual_result']);
            }
            if (isset($data['priority'])) {
                $updateFields[] = "priority = ?";
                $params[] = $data['priority'];
            }
            if (isset($data['project_id']) && $data['project_id'] !== '') {
                $updateFields[] = "project_id = ?";
                $params[] = $data['project_id'];
            }
            $this->appendStatusUpdate($updateFields, $params, $data);
            if ($this->bugsTableHasAlreadyRaisedColumn() && array_key_exists('already_raised', $data)) {
                $updateFields[] = "already_raised = ?";
                $params[] = $this->parseAlreadyRaisedFlag($data['already_raised']);
            }
            if ($this->bugsTableHasBugLevelColumn() && array_key_exists('bug_level', $data)) {
                $updateFields[] = "bug_level = ?";
                $params[] = $this->parseBugLevel($data['bug_level']);
            }
            $actorId = (string) ($data['updated_by'] ?? $data['tester_verified_by'] ?? '');
            $this->appendTesterRetestUpdateFields($updateFields, $params, $data, $actorId);
            if ($this->bugsTableHasTesterVerificationNotesColumn() && array_key_exists('tester_verification_notes', $data)) {
                $updateFields[] = 'tester_verification_notes = ?';
                $notes = $data['tester_verification_notes'];
                $params[] = ($notes === null || $notes === '') ? null : (string) $notes;
            }
            if (isset($data['fix_description'])) {
                $updateFields[] = "fix_description = ?";
                $params[] = $data['fix_description'];
            }
            if (isset($data['fixed_by'])) {
                $updateFields[] = "fixed_by = ?";
                $params[] = $data['fixed_by'];
            }
            
            // Always include updated_by if it's provided
            if (isset($data['updated_by'])) {
                $updateFields[] = "updated_by = ?";
                $params[] = $data['updated_by'];
            }

            $typesProvided = $this->requestHasBugTypeIds($data);
            $syncedBugTypes = null;

            if (empty($updateFields) && !$typesProvided) {
                throw new Exception("No fields to update");
            }

            // Add updated_at field when updating bug columns
            if (!empty($updateFields)) {
                $updateFields[] = "updated_at = CURRENT_TIMESTAMP";

                // Add bug ID to params
                $params[] = $data['id'];

                // Update bug
                $query = "UPDATE bugs SET " . implode(", ", $updateFields) . " WHERE id = ?";
                $stmt = $this->conn->prepare($query);

                if (!$stmt->execute($params)) {
                    $error = $stmt->errorInfo();
                    throw new Exception("Failed to update bug: " . implode(", ", $error));
                }
            }

            if ($typesProvided) {
                $parsedTypeIds = $this->parseBugTypeIds($data);
                error_log(
                    "BugController::updateBug - bug {$data['id']} typesProvided=1 parsed=" .
                    json_encode($parsedTypeIds) .
                    " keys=" . json_encode(array_keys($data))
                );
                $syncedBugTypes = $this->syncBugTypes((string) $data['id'], $parsedTypeIds);
                $syncedBugTypes = $this->getBugTypesForBug((string) $data['id']);
            }

            // Get updated bug data with updated_by_name
            // Try the complex JOIN query first, fallback to simple query if it fails
            $updatedBug = null;
            
            try {
                $fetchQuery = "
                    SELECT b.*, 
                           p.name as project_name, 
                           reporter.username as reporter_name,
                           " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name') . ",
                           " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name') . ",
                           retester.username as tester_verified_by_name
                    FROM bugs b
                    LEFT JOIN projects p ON b.project_id COLLATE utf8mb4_unicode_ci = p.id COLLATE utf8mb4_unicode_ci
                    LEFT JOIN users reporter ON b.reported_by COLLATE utf8mb4_unicode_ci = reporter.id COLLATE utf8mb4_unicode_ci
                    LEFT JOIN users retester ON b.tester_verified_by COLLATE utf8mb4_unicode_ci = retester.id COLLATE utf8mb4_unicode_ci
                    WHERE b.id = ?
                ";
                
                $stmt = $this->conn->prepare($fetchQuery);
                $stmt->execute([$data['id']]);
                $updatedBug = $stmt->fetch(PDO::FETCH_ASSOC);
                
            } catch (Exception $joinError) {
                // Fallback to simple query without JOINs
                try {
                    $fallbackQuery = "SELECT * FROM bugs WHERE id = ?";
                    $stmt = $this->conn->prepare($fallbackQuery);
                    $stmt->execute([$data['id']]);
                    $updatedBug = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($updatedBug) {
                        // Add empty values for the missing JOIN fields
                        $updatedBug['project_name'] = null;
                        $updatedBug['reporter_name'] = null;
                        $updatedBug['updated_by_name'] = null;
                        $updatedBug['fixed_by_name'] = null;
                    }
                } catch (Exception $fallbackError) {
                    error_log("Both JOIN and fallback queries failed: " . $fallbackError->getMessage());
                }
            }

            if (!$updatedBug) {
                throw new Exception("Failed to fetch updated bug data");
            }

            $updatedBug['bug_types'] = $syncedBugTypes !== null
                ? $syncedBugTypes
                : $this->getBugTypesForBug((string) $data['id']);
            $this->attachDuplicateOfTitle($updatedBug);

            $this->conn->commit();

            $newStatus = (string) ($updatedBug['status'] ?? '');
            $actorForLog = (string) ($data['updated_by'] ?? '');

            // Log activity (non-blocking, but synchronous for now)
            try {
                $logger = ActivityLogger::getInstance();
                $logger->logBugUpdated(
                    $actorForLog,
                    $data['project_id'] ?? $updatedBug['project_id'],
                    $data['id'],
                    $updatedBug['title'],
                    [
                        'priority' => $data['priority'] ?? $updatedBug['priority'],
                        'status' => $newStatus !== '' ? $newStatus : ($data['status'] ?? $updatedBug['status']),
                        'updated_fields' => array_keys($data)
                    ]
                );

                // Explicit status history for lifecycle timeline (fixed → reopen → fixed …)
                if ($previousStatus !== '' && $newStatus !== '' && $previousStatus !== $newStatus) {
                    $statusMeta = [];
                    if (!empty($reopenedAfterFailedVerification)) {
                        $statusMeta['reason'] = 'tester_verification_failed';
                        $statusMeta['event'] = 'reopened';
                    }
                    if ($newStatus === 'fixed') {
                        $logger->logBugFixed(
                            $actorForLog,
                            $updatedBug['project_id'],
                            $data['id'],
                            $updatedBug['title'],
                            $statusMeta
                        );
                    }
                    $logger->logBugStatusChanged(
                        $actorForLog,
                        $updatedBug['project_id'],
                        $data['id'],
                        $updatedBug['title'],
                        $previousStatus,
                        $newStatus,
                        $statusMeta
                    );
                }

                $metaChanges = $this->collectBugMetaChanges(
                    $existingBug,
                    $updatedBug,
                    $oldTypes,
                    is_array($updatedBug['bug_types'] ?? null) ? $updatedBug['bug_types'] : []
                );
                if (!empty($metaChanges)) {
                    $logger->logBugMetaChanged(
                        $actorForLog,
                        $data['project_id'] ?? $updatedBug['project_id'],
                        $data['id'],
                        $updatedBug['title'],
                        $metaChanges
                    );
                }
            } catch (Exception $e) {
                error_log("Failed to log bug update activity: " . $e->getMessage());
            }

            // Store notification data when status transitions to fixed
            if ($newStatus === 'fixed' && $previousStatus !== 'fixed') {
                $updatedBug['_notification_data'] = [
                    'status' => 'fixed',
                    'bug_id' => $data['id'],
                    'bug_title' => $updatedBug['title'],
                    'project_id' => $updatedBug['project_id'],
                    'updated_by' => $data['updated_by'] ?? null,
                    'reported_by' => $updatedBug['reported_by'] ?? $existingBug['reported_by'] ?? null,
                    'fixed_at' => $updatedBug['updated_at'] ?? date('Y-m-d H:i:s'),
                    'bug_level' => $updatedBug['bug_level'] ?? $existingBug['bug_level'] ?? 'normal',
                    'already_raised' => $updatedBug['already_raised'] ?? $existingBug['already_raised'] ?? 0,
                ];
            }

            if (!empty($reopenedAfterFailedVerification)) {
                $updatedBug['_reopened_after_failed_verification'] = true;
            }

            return $updatedBug;

        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }

    public function updateBugWithAttachments($data, $userId) {
        try {
            // Don't start a new transaction if one is already active
            $startedTransaction = false;
            if (!$this->conn->inTransaction()) {
                $this->conn->beginTransaction();
                $startedTransaction = true;
            }

            // Update the bug fields (without transaction since we're managing it here)
            if (empty($data['id'])) {
                throw new Exception("Bug ID is required");
            }

            $existingStmt = $this->conn->prepare("SELECT * FROM bugs WHERE id = ?");
            $existingStmt->execute([$data['id']]);
            $existingBug = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existingBug) {
                throw new Exception("Bug not found");
            }
            $previousStatus = (string) ($existingBug['status'] ?? '');
            $oldTypes = $this->getBugTypesForBug((string) $data['id']);
            $reopenedAfterFailedVerification = $this->applyFailedVerificationReopen($data, $previousStatus);

            // Build update query for bug fields only
            $updateFields = [];
            $params = [];
            
            if (isset($data['title'])) {
                $updateFields[] = "title = ?";
                $params[] = $data['title'];
            }
            if (isset($data['description'])) {
                $updateFields[] = "description = ?";
                $params[] = $data['description'];
            }
            if (array_key_exists('expected_result', $data)) {
                $updateFields[] = "expected_result = ?";
                $params[] = ($data['expected_result'] === '' ? null : $data['expected_result']);
            }
            if (array_key_exists('actual_result', $data)) {
                $updateFields[] = "actual_result = ?";
                $params[] = ($data['actual_result'] === '' ? null : $data['actual_result']);
            }
            if (isset($data['priority'])) {
                $updateFields[] = "priority = ?";
                $params[] = $data['priority'];
            }
            if (isset($data['project_id']) && $data['project_id'] !== '') {
                $updateFields[] = "project_id = ?";
                $params[] = $data['project_id'];
            }
            $this->appendStatusUpdate($updateFields, $params, $data);
            if ($this->bugsTableHasAlreadyRaisedColumn() && array_key_exists('already_raised', $data)) {
                $updateFields[] = "already_raised = ?";
                $params[] = $this->parseAlreadyRaisedFlag($data['already_raised']);
            }
            if ($this->bugsTableHasBugLevelColumn() && array_key_exists('bug_level', $data)) {
                $updateFields[] = "bug_level = ?";
                $params[] = $this->parseBugLevel($data['bug_level']);
            }
            $actorId = (string) ($data['updated_by'] ?? $userId ?? '');
            $this->appendTesterRetestUpdateFields($updateFields, $params, $data, $actorId);
            if ($this->bugsTableHasTesterVerificationNotesColumn() && array_key_exists('tester_verification_notes', $data)) {
                $updateFields[] = 'tester_verification_notes = ?';
                $notes = $data['tester_verification_notes'];
                $params[] = ($notes === null || $notes === '') ? null : (string) $notes;
            }
            if (isset($data['updated_by'])) {
                $updateFields[] = "updated_by = ?";
                $params[] = $data['updated_by'];
            }

            if (!empty($updateFields)) {
                $updateFields[] = "updated_at = CURRENT_TIMESTAMP";
                $params[] = $data['id'];
                
                $query = "UPDATE bugs SET " . implode(", ", $updateFields) . " WHERE id = ?";
                $stmt = $this->conn->prepare($query);
                
                if (!$stmt->execute($params)) {
                    throw new Exception("Failed to update bug");
                }
            }

            $syncedBugTypes = null;
            if ($this->requestHasBugTypeIds($data)) {
                $syncedBugTypes = $this->syncBugTypes(
                    (string) $data['id'],
                    $this->parseBugTypeIds($data)
                );
            }

            // Handle attachment deletions
            if (isset($data['attachments_to_delete']) && !empty($data['attachments_to_delete'])) {
                $attachmentsToDelete = json_decode($data['attachments_to_delete'], true);
                if (is_array($attachmentsToDelete)) {
                    foreach ($attachmentsToDelete as $attachmentId) {
                        $stmt = $this->conn->prepare("SELECT file_path FROM bug_attachments WHERE id = ?");
                        $stmt->execute([$attachmentId]);
                        $attachment = $stmt->fetch(PDO::FETCH_ASSOC);
                        
                        if ($attachment) {
                            $deleteStmt = $this->conn->prepare("DELETE FROM bug_attachments WHERE id = ?");
                            $deleteStmt->execute([$attachmentId]);
                            
                            $filePath = __DIR__ . '/../../' . $attachment['file_path'];
                            if (file_exists($filePath)) {
                                @unlink($filePath);
                            }
                        }
                    }
                }
            }

            // Handle new screenshots
            $uploadContext = $this->resolveUploadContextFromRequest($data);
            if (!empty($_FILES['screenshots'])) {
                error_log("BugController::updateBugWithAttachments - Processing screenshots, count: " . count($_FILES['screenshots']['tmp_name'] ?? []));
                $uploadDir = __DIR__ . '/../../uploads/screenshots/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                foreach ($_FILES['screenshots']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['screenshots']['name'][$key] ?? 'unknown';
                    $fileType = $_FILES['screenshots']['type'][$key] ?? 'image/jpeg';
                    $fileError = $_FILES['screenshots']['error'][$key] ?? UPLOAD_ERR_NO_FILE;
                    
                    error_log("BugController::updateBugWithAttachments - Screenshot [$key]: name=$fileName, type=$fileType, error=$fileError, tmp=$tmp_name");
                    
                    if ($fileError !== UPLOAD_ERR_OK) {
                        error_log("BugController::updateBugWithAttachments - Upload error for screenshot $fileName: $fileError");
                        continue;
                    }
                    
                    if (empty($tmp_name) || !is_uploaded_file($tmp_name)) {
                        error_log("BugController::updateBugWithAttachments - Invalid temp file for screenshot $fileName");
                        continue;
                    }
                    
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $bugIdForAttachment = (string)$data['id'];
                        $result = $this->insertBugAttachmentRow(
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $userId,
                            $uploadContext
                        );
                        error_log("BugController::updateBugWithAttachments - Saved screenshot: bug_id=$bugIdForAttachment, file=$fileName, success=" . ($result ? 'yes' : 'no'));
                    } else {
                        error_log("BugController::updateBugWithAttachments - Failed to move uploaded file: $tmp_name to $filePath");
                    }
                }
            } else {
                error_log("BugController::updateBugWithAttachments - No screenshots in \$_FILES");
            }

            // Handle new files
            if (!empty($_FILES['files'])) {
                $uploadDir = __DIR__ . '/../../uploads/files/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                foreach ($_FILES['files']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['files']['name'][$key];
                    $fileType = $_FILES['files']['type'][$key];
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $bugIdForAttachment = (string)$data['id'];
                        $result = $this->insertBugAttachmentRow(
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $userId,
                            $uploadContext
                        );
                        error_log("BugController::updateBugWithAttachments - Saved file: bug_id=$bugIdForAttachment, file=$fileName, success=" . ($result ? 'yes' : 'no'));
                    }
                }
            }

            // Handle new voice notes
            if (!empty($_FILES['voice_notes'])) {
                error_log("BugController::updateBugWithAttachments - Processing voice notes, count: " . count($_FILES['voice_notes']['tmp_name'] ?? []));
                $uploadDir = __DIR__ . '/../../uploads/voice_notes/';
                if (!file_exists($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }

                foreach ($_FILES['voice_notes']['tmp_name'] as $key => $tmp_name) {
                    $fileName = $_FILES['voice_notes']['name'][$key] ?? 'unknown';
                    $fileType = $_FILES['voice_notes']['type'][$key] ?? 'audio/webm';
                    $fileError = $_FILES['voice_notes']['error'][$key] ?? UPLOAD_ERR_NO_FILE;
                    
                    error_log("BugController::updateBugWithAttachments - Voice note [$key]: name=$fileName, type=$fileType, error=$fileError, tmp=$tmp_name");
                    
                    if ($fileError !== UPLOAD_ERR_OK) {
                        error_log("BugController::updateBugWithAttachments - Upload error for voice note $fileName: $fileError");
                        continue;
                    }
                    
                    if (empty($tmp_name) || !is_uploaded_file($tmp_name)) {
                        error_log("BugController::updateBugWithAttachments - Invalid temp file for voice note $fileName");
                        continue;
                    }
                    
                    $filePath = $uploadDir . uniqid() . '_' . $fileName;
                    
                    if (move_uploaded_file($tmp_name, $filePath)) {
                        $relativePath = str_replace(__DIR__ . '/../../uploads/', 'uploads/', $filePath);
                        $bugIdForAttachment = (string)$data['id'];
                        $duration = $this->parseVoiceNoteDurationFromRequest($data, $key);
                        $result = $this->insertBugAttachmentRow(
                            $bugIdForAttachment,
                            $fileName,
                            $relativePath,
                            $fileType,
                            $userId,
                            $uploadContext,
                            $duration
                        );
                        error_log("BugController::updateBugWithAttachments - Saved voice note: bug_id=$bugIdForAttachment, file=$fileName, duration=$duration, success=" . ($result ? 'yes' : 'no'));
                    } else {
                        error_log("BugController::updateBugWithAttachments - Failed to move uploaded file: $tmp_name to $filePath");
                    }
                }
            } else {
                error_log("BugController::updateBugWithAttachments - No voice notes in \$_FILES");
            }

            // Get updated bug data with attachments (same format as getById)
            $bugIdForQuery = (string)$data['id']; // Ensure string type for consistent querying
            $this->ensureTesterRetestColumns();
            $hasRetest = $this->bugsTableHasTesterRetestColumns();
            $retesterSelect = $hasRetest ? ', retester.username as tester_verified_by_name' : '';
            $retesterJoin = $hasRetest
                ? 'LEFT JOIN users retester ON b.tester_verified_by = retester.id'
                : '';
            $stmt = $this->conn->prepare("
                SELECT b.*, 
                       p.name as project_name,
                       reporter.username as reporter_name,
                       " . $this->bugActorUsernameSelectSql('updated_by', 'updated_by_name') . ",
                       " . $this->bugActorUsernameSelectSql('fixed_by', 'fixed_by_name') . "
                       $retesterSelect
                FROM bugs b
                LEFT JOIN projects p ON b.project_id = p.id
                LEFT JOIN users reporter ON b.reported_by = reporter.id
                $retesterJoin
                WHERE CAST(b.id AS CHAR) = CAST(? AS CHAR)
            ");
            $stmt->execute([$bugIdForQuery]);
            $updatedBug = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$updatedBug) {
                throw new Exception("Failed to retrieve updated bug");
            }

            // Get attachments (same logic as getById) - use CAST for type safety
            $this->ensureTesterRetestColumns();
            $durationSelect = $this->bugAttachmentsHasDurationColumn() ? ', duration' : '';
            $contextSelect = $this->bugAttachmentsHasUploadContextColumn() ? ', upload_context' : '';
            $attachStmt = $this->conn->prepare("
                SELECT id, file_name, file_path, file_type, uploaded_by, created_at{$contextSelect}{$durationSelect}
                FROM bug_attachments
                WHERE CAST(bug_id AS CHAR) = CAST(? AS CHAR)
                ORDER BY created_at ASC
            ");
            $attachStmt->execute([$bugIdForQuery]);
            $attachments = $attachStmt->fetchAll(PDO::FETCH_ASSOC);
            
            // Debug logging
            error_log("BugController::updateBugWithAttachments - After update, Bug ID: $bugIdForQuery, Attachments found: " . count($attachments));
            if (count($attachments) > 0) {
                error_log("BugController::updateBugWithAttachments - Sample attachment: " . json_encode($attachments[0]));
            }

            // Process attachments and add them to the bug object (same format as getById)
            $updatedBug['attachments'] = [];
            $updatedBug['screenshots'] = [];
            $updatedBug['files'] = [];
            
            foreach ($attachments as $attachment) {
                $path = $attachment['file_path'];
                $fullPath = $this->getFullPath($path);
                
                // Create attachment object for frontend
                $attachmentObj = [
                    'id' => $attachment['id'],
                    'file_name' => $attachment['file_name'],
                    'file_path' => $attachment['file_path'],
                    'file_type' => $attachment['file_type'],
                    'uploaded_by' => $attachment['uploaded_by'],
                    'created_at' => $attachment['created_at'],
                    'upload_context' => $attachment['upload_context'] ?? null,
                    'duration' => isset($attachment['duration']) && $attachment['duration'] !== null
                        ? (int) $attachment['duration']
                        : null,
                ];
                
                $updatedBug['attachments'][] = $attachmentObj;
                
                // Also categorize them for backward compatibility
                if (strpos($attachment['file_type'], 'image/') === 0 || 
                    preg_match('/\.(jpg|jpeg|png|gif|webp|bmp|svg)$/i', $attachment['file_name'])) {
                    $updatedBug['screenshots'][] = [
                        'id' => $attachment['id'],
                        'name' => $attachment['file_name'],
                        'path' => $fullPath,
                        'type' => $attachment['file_type']
                    ];
                } else if (strpos($attachment['file_type'], 'audio/') === 0 || 
                          preg_match('/\.(wav|mp3|m4a|ogg|webm)$/i', $attachment['file_name'])) {
                    // Voice notes go into files array
                    $updatedBug['files'][] = [
                        'id' => $attachment['id'],
                        'name' => $attachment['file_name'],
                        'path' => $fullPath,
                        'type' => $attachment['file_type']
                    ];
                } else {
                    $updatedBug['files'][] = [
                        'id' => $attachment['id'],
                        'name' => $attachment['file_name'],
                        'path' => $fullPath,
                        'type' => $attachment['file_type']
                    ];
                }
            }

            // Commit if we started the transaction
            if ($startedTransaction) {
                $this->conn->commit();
            }

            if ($syncedBugTypes !== null) {
                $updatedBug['bug_types'] = $syncedBugTypes;
            } else {
                $updatedBug['bug_types'] = $this->getBugTypesForBug((string) $data['id']);
            }
            $this->attachDuplicateOfTitle($updatedBug);

            // Log activity (non-blocking, but synchronous for now)
            try {
                $logger = ActivityLogger::getInstance();
                $actorForLog = (string) ($data['updated_by'] ?? $userId ?? '');
                $newStatus = (string) ($updatedBug['status'] ?? ($data['status'] ?? ''));
                $projectIdForLog = $updatedBug['project_id'] ?? ($data['project_id'] ?? null);
                $titleForLog = $updatedBug['title'] ?? ($data['title'] ?? 'Bug');

                $logger->logBugUpdated(
                    $actorForLog,
                    $projectIdForLog,
                    $data['id'],
                    $titleForLog,
                    [
                        'priority' => $data['priority'] ?? ($updatedBug['priority'] ?? null),
                        'status' => $newStatus !== '' ? $newStatus : null,
                    ]
                );

                if ($previousStatus !== '' && $newStatus !== '' && $previousStatus !== $newStatus) {
                    $statusMeta = [];
                    if (!empty($reopenedAfterFailedVerification)) {
                        $statusMeta['reason'] = 'tester_verification_failed';
                        $statusMeta['event'] = 'reopened';
                    }
                    if ($newStatus === 'fixed') {
                        $logger->logBugFixed(
                            $actorForLog,
                            $projectIdForLog,
                            $data['id'],
                            $titleForLog,
                            $statusMeta
                        );
                    }
                    $logger->logBugStatusChanged(
                        $actorForLog,
                        $projectIdForLog,
                        $data['id'],
                        $titleForLog,
                        $previousStatus,
                        $newStatus,
                        $statusMeta
                    );
                }

                $metaChanges = $this->collectBugMetaChanges(
                    $existingBug,
                    $updatedBug,
                    $oldTypes,
                    is_array($updatedBug['bug_types'] ?? null) ? $updatedBug['bug_types'] : []
                );
                if (!empty($metaChanges)) {
                    $logger->logBugMetaChanged(
                        $actorForLog,
                        $projectIdForLog,
                        $data['id'],
                        $titleForLog,
                        $metaChanges
                    );
                }
            } catch (Exception $e) {
                error_log("Failed to log bug update activity: " . $e->getMessage());
            }

            // Store notification data when status transitions to fixed
            $newStatus = (string) ($updatedBug['status'] ?? ($data['status'] ?? ''));
            if ($newStatus === 'fixed' && $previousStatus !== 'fixed') {
                $updatedBug['_notification_data'] = [
                    'status' => 'fixed',
                    'bug_id' => $data['id'],
                    'bug_title' => $updatedBug['title'],
                    'project_id' => $updatedBug['project_id'],
                    'updated_by' => $data['updated_by'] ?? $userId,
                    'reported_by' => $updatedBug['reported_by'] ?? $existingBug['reported_by'] ?? null,
                    'fixed_at' => $updatedBug['updated_at'] ?? date('Y-m-d H:i:s'),
                    'bug_level' => $updatedBug['bug_level'] ?? $existingBug['bug_level'] ?? 'normal',
                    'already_raised' => $updatedBug['already_raised'] ?? $existingBug['already_raised'] ?? 0,
                ];
            }

            if (!empty($reopenedAfterFailedVerification)) {
                $updatedBug['_reopened_after_failed_verification'] = true;
            }

            return $updatedBug;

        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }

    function convertToWebP($sourcePath, $destinationPath, $quality = 80) {
        $info = getimagesize($sourcePath);
        if (!$info) return false;

        switch ($info['mime']) {
            case 'image/jpeg':
                $image = imagecreatefromjpeg($sourcePath);
                break;
            case 'image/png':
                $image = imagecreatefrompng($sourcePath);
                // For PNG, preserve transparency
                imagepalettetotruecolor($image);
                imagealphablending($image, true);
                imagesavealpha($image, true);
                break;
            case 'image/gif':
                $image = imagecreatefromgif($sourcePath);
                break;
            default:
                return false; // Not a supported image
        }

        // Convert and compress to WebP
        $result = imagewebp($image, $destinationPath, $quality);
        imagedestroy($image);
        return $result;
    }

    /**
     * Why: Overview needs a continuous month series from the first bug to now
     * with created/fixed/updates counts and ratios — not LIMIT samples.
     *
     * @param string|null $accessUserId Non-admin project membership scope
     * @return array{first_month:?string,last_month:string,months:list<array>}
     */
    public function getMonthlyTimeline($accessUserId = null)
    {
        try {
            // Auth already enforced by the endpoint; avoid double-validate side effects.
            if (!$this->conn) {
                throw new Exception('Database connection failed');
            }

            $tz = new DateTimeZone('Asia/Kolkata');
            $now = new DateTime('now', $tz);
            $lastMonth = $now->format('Y-m');

            $projectScopeSql = '';
            $projectParams = [];
            if ($accessUserId) {
                $projectScopeSql = " AND project_id IN (
                    SELECT DISTINCT project_id FROM project_members WHERE user_id = ?
                    UNION
                    SELECT DISTINCT id FROM projects WHERE created_by = ?
                )";
                $projectParams = [(string)$accessUserId, (string)$accessUserId];
            }

            $firstMonth = null;
            try {
                $stmt = $this->conn->prepare(
                    "SELECT DATE_FORMAT(MIN(created_at), '%Y-%m') AS first_month
                     FROM bugs
                     WHERE created_at IS NOT NULL {$projectScopeSql}"
                );
                $stmt->execute($projectParams);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!empty($row['first_month']) && preg_match('/^\d{4}-\d{2}$/', $row['first_month'])) {
                    $firstMonth = $row['first_month'];
                }
            } catch (Throwable $e) {
                error_log('getMonthlyTimeline first bug: ' . $e->getMessage());
            }

            if ($firstMonth === null) {
                try {
                    $stmt = $this->conn->prepare(
                        "SELECT DATE_FORMAT(MIN(created_at), '%Y-%m') AS first_month
                         FROM updates
                         WHERE created_at IS NOT NULL {$projectScopeSql}"
                    );
                    $stmt->execute($projectParams);
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!empty($row['first_month']) && preg_match('/^\d{4}-\d{2}$/', $row['first_month'])) {
                        $firstMonth = $row['first_month'];
                    }
                } catch (Throwable $e) {
                    error_log('getMonthlyTimeline first update: ' . $e->getMessage());
                }
            }

            if ($firstMonth === null) {
                $firstMonth = $lastMonth;
            }

            $start = DateTime::createFromFormat('Y-m-d H:i:s', $firstMonth . '-01 00:00:00', $tz);
            $end = DateTime::createFromFormat('Y-m-d H:i:s', $lastMonth . '-01 00:00:00', $tz);
            if (!$start instanceof DateTime) {
                $start = new DateTime('first day of this month 00:00:00', $tz);
                $firstMonth = $start->format('Y-m');
            }
            if (!$end instanceof DateTime) {
                $end = new DateTime('first day of this month 00:00:00', $tz);
                $lastMonth = $end->format('Y-m');
            }
            if ($start > $end) {
                $tmp = $start;
                $start = $end;
                $end = $tmp;
                $firstMonth = $start->format('Y-m');
                $lastMonth = $end->format('Y-m');
            }
            $monthsDiff = ((int)$end->format('Y') - (int)$start->format('Y')) * 12
                + ((int)$end->format('n') - (int)$start->format('n'));
            if ($monthsDiff > 59) {
                $start = (clone $end)->modify('-59 months');
                $firstMonth = $start->format('Y-m');
            }

            // Why: avoid DATE_FORMAT(...) BETWEEN ? AND ? collation mix (utf8mb4_unicode vs general).
            $rangeStart = $start->format('Y-m-d') . ' 00:00:00';
            $rangeEndExclusive = (clone $end)->modify('+1 month')->format('Y-m-d') . ' 00:00:00';
            $rangeParams = array_merge([$rangeStart, $rangeEndExclusive], $projectParams);

            $createdByMonth = [];
            $fixedByMonth = [];
            $declinedByMonth = [];
            $rejectedByMonth = [];
            $duplicateByMonth = [];
            $highCreatedByMonth = [];
            $updatesByMonth = [];
            $updatesCompletedByMonth = [];

            $bugCreatedSql = "
                SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                       COUNT(*) AS cnt,
                       SUM(CASE WHEN priority = 'high' THEN 1 ELSE 0 END) AS high_cnt
                FROM bugs
                WHERE created_at IS NOT NULL
                  AND created_at >= ?
                  AND created_at < ?
                  {$projectScopeSql}
                GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                ORDER BY ym ASC
            ";
            $stmt = $this->conn->prepare($bugCreatedSql);
            $stmt->execute($rangeParams);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $ym = $row['ym'];
                $createdByMonth[$ym] = (int)$row['cnt'];
                $highCreatedByMonth[$ym] = (int)$row['high_cnt'];
            }

            $bugClosedSql = "
                SELECT DATE_FORMAT(updated_at, '%Y-%m') AS ym,
                       SUM(CASE WHEN status = 'fixed' THEN 1 ELSE 0 END) AS fixed_cnt,
                       SUM(CASE WHEN status = 'declined' THEN 1 ELSE 0 END) AS declined_cnt,
                       SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_cnt,
                       SUM(CASE WHEN status = 'duplicate' THEN 1 ELSE 0 END) AS duplicate_cnt
                FROM bugs
                WHERE updated_at IS NOT NULL
                  AND status IN ('fixed', 'declined', 'rejected', 'duplicate')
                  AND updated_at >= ?
                  AND updated_at < ?
                  {$projectScopeSql}
                GROUP BY DATE_FORMAT(updated_at, '%Y-%m')
                ORDER BY ym ASC
            ";
            $stmt = $this->conn->prepare($bugClosedSql);
            $stmt->execute($rangeParams);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $ym = $row['ym'];
                $fixedByMonth[$ym] = (int)$row['fixed_cnt'];
                $declinedByMonth[$ym] = (int)$row['declined_cnt'];
                $rejectedByMonth[$ym] = (int)$row['rejected_cnt'];
                $duplicateByMonth[$ym] = (int)$row['duplicate_cnt'];
            }

            $updSql = "
                SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
                       COUNT(*) AS cnt
                FROM updates
                WHERE created_at IS NOT NULL
                  AND created_at >= ?
                  AND created_at < ?
                  {$projectScopeSql}
                GROUP BY DATE_FORMAT(created_at, '%Y-%m')
                ORDER BY ym ASC
            ";
            $stmt = $this->conn->prepare($updSql);
            $stmt->execute($rangeParams);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $updatesByMonth[$row['ym']] = (int)$row['cnt'];
            }

            try {
                $colCheck = $this->conn->query("SHOW COLUMNS FROM updates LIKE 'completed_at'");
                if ($colCheck && $colCheck->fetch(PDO::FETCH_ASSOC)) {
                    $compSql = "
                        SELECT DATE_FORMAT(completed_at, '%Y-%m') AS ym,
                               COUNT(*) AS cnt
                        FROM updates
                        WHERE completed_at IS NOT NULL
                          AND completed_at >= ?
                          AND completed_at < ?
                          {$projectScopeSql}
                        GROUP BY DATE_FORMAT(completed_at, '%Y-%m')
                        ORDER BY ym ASC
                    ";
                    $stmt = $this->conn->prepare($compSql);
                    $stmt->execute($rangeParams);
                    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                        $updatesCompletedByMonth[$row['ym']] = (int)$row['cnt'];
                    }
                }
            } catch (Throwable $e) {
                // completed_at optional
            }

            // Why: average time retention = created→fixed cycle time for growth/velocity tracking.
            $formatDuration = static function ($seconds) {
                $seconds = max(0, (int)$seconds);
                if ($seconds < 60) {
                    return $seconds . 's';
                }
                $days = intdiv($seconds, 86400);
                $hours = intdiv($seconds % 86400, 3600);
                $mins = intdiv($seconds % 3600, 60);
                $parts = [];
                if ($days > 0) {
                    $parts[] = $days . 'd';
                }
                if ($hours > 0) {
                    $parts[] = $hours . 'h';
                }
                if ($mins > 0 || empty($parts)) {
                    $parts[] = $mins . 'm';
                }
                return implode(' ', $parts);
            };

            $avgFixSecsByMonth = [];
            $fixSampleByMonth = [];
            try {
                $retentionSql = "
                    SELECT DATE_FORMAT(updated_at, '%Y-%m') AS ym,
                           AVG(TIMESTAMPDIFF(SECOND, created_at, updated_at)) AS avg_secs,
                           COUNT(*) AS sample_cnt
                    FROM bugs
                    WHERE status = 'fixed'
                      AND created_at IS NOT NULL
                      AND updated_at IS NOT NULL
                      AND updated_at >= created_at
                      AND updated_at >= ?
                      AND updated_at < ?
                      {$projectScopeSql}
                    GROUP BY DATE_FORMAT(updated_at, '%Y-%m')
                    ORDER BY ym ASC
                ";
                $stmt = $this->conn->prepare($retentionSql);
                $stmt->execute($rangeParams);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $ym = $row['ym'];
                    $avgFixSecsByMonth[$ym] = (int)round((float)$row['avg_secs']);
                    $fixSampleByMonth[$ym] = (int)$row['sample_cnt'];
                }
            } catch (Throwable $e) {
                error_log('getMonthlyTimeline retention: ' . $e->getMessage());
            }

            $overallAvgFixSecs = null;
            $overallFixSamples = 0;
            try {
                $overallSql = "
                    SELECT AVG(TIMESTAMPDIFF(SECOND, created_at, updated_at)) AS avg_secs,
                           COUNT(*) AS sample_cnt
                    FROM bugs
                    WHERE status = 'fixed'
                      AND created_at IS NOT NULL
                      AND updated_at IS NOT NULL
                      AND updated_at >= created_at
                      AND updated_at >= ?
                      AND updated_at < ?
                      {$projectScopeSql}
                ";
                $stmt = $this->conn->prepare($overallSql);
                $stmt->execute($rangeParams);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && (int)($row['sample_cnt'] ?? 0) > 0) {
                    $overallAvgFixSecs = (int)round((float)$row['avg_secs']);
                    $overallFixSamples = (int)$row['sample_cnt'];
                }
            } catch (Throwable $e) {
                error_log('getMonthlyTimeline overall retention: ' . $e->getMessage());
            }

            $months = [];
            $cursor = clone $start;
            $guard = 0;
            $prevAvgSecs = null;
            while ($cursor <= $end && $guard < 72) {
                $ym = $cursor->format('Y-m');
                $created = $createdByMonth[$ym] ?? 0;
                $fixed = $fixedByMonth[$ym] ?? 0;
                $declined = $declinedByMonth[$ym] ?? 0;
                $rejected = $rejectedByMonth[$ym] ?? 0;
                $duplicate = $duplicateByMonth[$ym] ?? 0;
                $updates = $updatesByMonth[$ym] ?? 0;
                $updatesCompleted = $updatesCompletedByMonth[$ym] ?? 0;
                $high = $highCreatedByMonth[$ym] ?? 0;
                $closed = $fixed + $declined + $rejected + $duplicate;
                $activity = $created + $fixed + $updates;

                $fixRate = $created > 0 ? round(($fixed / $created) * 100, 1) : null;
                $closeRate = $created > 0 ? round(($closed / $created) * 100, 1) : null;
                $updateRatio = $created > 0 ? round($updates / $created, 2) : ($updates > 0 ? null : 0.0);

                $avgFixSecs = $avgFixSecsByMonth[$ym] ?? null;
                $fixSamples = $fixSampleByMonth[$ym] ?? 0;
                $avgFixDays = $avgFixSecs !== null ? round($avgFixSecs / 86400, 2) : null;
                $retentionDeltaDays = null;
                $retentionTrend = null;
                if ($avgFixSecs !== null && $prevAvgSecs !== null && $prevAvgSecs > 0) {
                    $retentionDeltaDays = round(($avgFixSecs - $prevAvgSecs) / 86400, 2);
                    // Faster (lower cycle time) = improving velocity / growth.
                    if ($retentionDeltaDays <= -0.05) {
                        $retentionTrend = 'improving';
                    } elseif ($retentionDeltaDays >= 0.05) {
                        $retentionTrend = 'slowing';
                    } else {
                        $retentionTrend = 'stable';
                    }
                }
                if ($avgFixSecs !== null) {
                    $prevAvgSecs = $avgFixSecs;
                }

                $label = $cursor->format('M Y');
                $months[] = [
                    'month' => $ym,
                    'label' => $label,
                    'bugs_created' => $created,
                    'bugs_fixed' => $fixed,
                    'bugs_declined' => $declined,
                    'bugs_rejected' => $rejected,
                    'bugs_duplicate' => $duplicate,
                    'bugs_closed' => $closed,
                    'bugs_high_created' => $high,
                    'updates_created' => $updates,
                    'updates_completed' => $updatesCompleted,
                    'activity' => $activity,
                    'fix_rate' => $fixRate,
                    'close_rate' => $closeRate,
                    'update_to_bug_ratio' => $updateRatio,
                    'avg_fix_duration_seconds' => $avgFixSecs,
                    'avg_fix_duration_label' => $avgFixSecs !== null ? $formatDuration($avgFixSecs) : null,
                    'avg_fix_days' => $avgFixDays,
                    'fix_sample_count' => $fixSamples,
                    'retention_delta_days' => $retentionDeltaDays,
                    'retention_trend' => $retentionTrend,
                ];
                $cursor->modify('+1 month');
                $guard++;
            }

            $totals = [
                'bugs_created' => 0,
                'bugs_fixed' => 0,
                'bugs_declined' => 0,
                'bugs_rejected' => 0,
                'bugs_duplicate' => 0,
                'updates_created' => 0,
                'updates_completed' => 0,
                'bugs_high_created' => 0,
            ];
            $peak = null;
            $fastestMonth = null;
            $slowestMonth = null;
            foreach ($months as $m) {
                $totals['bugs_created'] += $m['bugs_created'];
                $totals['bugs_fixed'] += $m['bugs_fixed'];
                $totals['bugs_declined'] += $m['bugs_declined'];
                $totals['bugs_rejected'] += $m['bugs_rejected'];
                $totals['bugs_duplicate'] += $m['bugs_duplicate'];
                $totals['updates_created'] += $m['updates_created'];
                $totals['updates_completed'] += $m['updates_completed'];
                $totals['bugs_high_created'] += $m['bugs_high_created'];
                if ($peak === null || $m['activity'] > $peak['activity']) {
                    $peak = $m;
                }
                if ($m['avg_fix_duration_seconds'] !== null && ($m['fix_sample_count'] ?? 0) > 0) {
                    if ($fastestMonth === null || $m['avg_fix_duration_seconds'] < $fastestMonth['avg_fix_duration_seconds']) {
                        $fastestMonth = $m;
                    }
                    if ($slowestMonth === null || $m['avg_fix_duration_seconds'] > $slowestMonth['avg_fix_duration_seconds']) {
                        $slowestMonth = $m;
                    }
                }
            }

            $avgFixRate = null;
            if ($totals['bugs_created'] > 0) {
                $avgFixRate = round(($totals['bugs_fixed'] / $totals['bugs_created']) * 100, 1);
            }

            // Recent retention trend: compare last two months that have samples.
            $retentionGrowth = null;
            $withRetention = array_values(array_filter($months, static function ($m) {
                return ($m['avg_fix_duration_seconds'] ?? null) !== null;
            }));
            $retCount = count($withRetention);
            if ($retCount >= 2) {
                $latest = $withRetention[$retCount - 1];
                $prior = $withRetention[$retCount - 2];
                $deltaSecs = (int)$latest['avg_fix_duration_seconds'] - (int)$prior['avg_fix_duration_seconds'];
                $deltaDays = round($deltaSecs / 86400, 2);
                $pctChange = ((int)$prior['avg_fix_duration_seconds'] > 0)
                    ? round(($deltaSecs / (int)$prior['avg_fix_duration_seconds']) * 100, 1)
                    : null;
                $direction = 'stable';
                if ($deltaDays <= -0.05) {
                    $direction = 'improving';
                } elseif ($deltaDays >= 0.05) {
                    $direction = 'slowing';
                }
                $retentionGrowth = [
                    'from_month' => $prior['month'],
                    'from_label' => $prior['label'],
                    'to_month' => $latest['month'],
                    'to_label' => $latest['label'],
                    'delta_days' => $deltaDays,
                    'delta_percent' => $pctChange,
                    'direction' => $direction,
                ];
            }

            return [
                'first_month' => $firstMonth,
                'last_month' => $lastMonth,
                'month_count' => count($months),
                'months' => $months,
                'totals' => $totals,
                'avg_fix_rate' => $avgFixRate,
                'avg_fix_duration_seconds' => $overallAvgFixSecs,
                'avg_fix_duration_label' => $overallAvgFixSecs !== null ? $formatDuration($overallAvgFixSecs) : null,
                'avg_fix_days' => $overallAvgFixSecs !== null ? round($overallAvgFixSecs / 86400, 2) : null,
                'fix_sample_count' => $overallFixSamples,
                'retention_growth' => $retentionGrowth,
                'fastest_month' => $fastestMonth
                    ? [
                        'month' => $fastestMonth['month'],
                        'label' => $fastestMonth['label'],
                        'avg_fix_duration_label' => $fastestMonth['avg_fix_duration_label'],
                        'avg_fix_days' => $fastestMonth['avg_fix_days'],
                    ]
                    : null,
                'slowest_month' => $slowestMonth
                    ? [
                        'month' => $slowestMonth['month'],
                        'label' => $slowestMonth['label'],
                        'avg_fix_duration_label' => $slowestMonth['avg_fix_duration_label'],
                        'avg_fix_days' => $slowestMonth['avg_fix_days'],
                    ]
                    : null,
                'peak_month' => $peak
                    ? [
                        'month' => $peak['month'],
                        'label' => $peak['label'],
                        'activity' => $peak['activity'],
                    ]
                    : null,
            ];
        } catch (Throwable $e) {
            error_log('getMonthlyTimeline error: ' . $e->getMessage());
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Get basic bug information
     * 
     * @param string $id Bug ID
     * @return array|false Basic bug info or false if not found
     */
    public function getBugBasicInfo($id) {
        try {
            $stmt = $this->conn->prepare("SELECT id, project_id FROM bugs WHERE id = ?");
            $stmt->execute([$id]);
            return $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            return false;
        }
    }
}