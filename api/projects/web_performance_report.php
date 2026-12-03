<?php
/**
 * GET    ?project_id=&audit_date=  → list or single report
 * POST   multipart/json → create report (new audit_date)
 * POST with id → update report (48h window or Super Admin gap-fill)
 */
require_once __DIR__ . '/../../config/cors.php';
require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/../../config/utils.php';
require_once __DIR__ . '/../../utils/web_performance_reports.php';
require_once __DIR__ . '/../../utils/super_admin.php';

$api = new BaseAPI();
$decoded = $api->validateToken();
$conn = $api->getConnection();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!$conn) {
    $api->sendJsonResponse(503, 'Database unavailable');
    exit;
}

/**
 * @param array<string, mixed> $data
 */
function webPerfValidatePayload(array $data, bool $isCreate): array
{
    $outcome = isset($data['outcome']) ? trim((string) $data['outcome']) : '';
    if (!in_array($outcome, ['completed', 'not_completed'], true)) {
        return ['ok' => false, 'message' => 'outcome must be completed or not_completed'];
    }

    $auditDate = isset($data['audit_date']) ? trim((string) $data['audit_date']) : '';
    if ($auditDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $auditDate)) {
        return ['ok' => false, 'message' => 'audit_date is required (YYYY-MM-DD)'];
    }

    $payload = [
        'outcome' => $outcome,
        'audit_date' => $auditDate,
        'mobile_performance' => br_web_perf_clamp_score($data['mobile_performance'] ?? null),
        'desktop_performance' => br_web_perf_clamp_score($data['desktop_performance'] ?? null),
        'mobile_accessibility' => br_web_perf_clamp_score($data['mobile_accessibility'] ?? null),
        'desktop_accessibility' => br_web_perf_clamp_score($data['desktop_accessibility'] ?? null),
        'mobile_best_practices' => br_web_perf_clamp_score($data['mobile_best_practices'] ?? null),
        'desktop_best_practices' => br_web_perf_clamp_score($data['desktop_best_practices'] ?? null),
        'mobile_seo' => br_web_perf_clamp_score($data['mobile_seo'] ?? null),
        'desktop_seo' => br_web_perf_clamp_score($data['desktop_seo'] ?? null),
        'notes' => isset($data['notes']) ? trim((string) $data['notes']) : null,
    ];

    if ($outcome === 'completed') {
        if ($payload['mobile_performance'] === null || $payload['desktop_performance'] === null) {
            return ['ok' => false, 'message' => 'Mobile and Desktop Performance scores are required when marking DoD met.'];
        }
    }

    if ($isCreate && $outcome === 'not_completed' && br_web_perf_empty($payload['notes'])) {
        return ['ok' => false, 'message' => 'Add a short note explaining why DoD is not met yet.'];
    }

    return ['ok' => true, 'payload' => $payload];
}

function webPerfStoreScreenshot(
    string $projectId,
    string $auditDate,
    string $slot,
    ?array $file
): ?array {
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $tmp = $file['tmp_name'] ?? '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return null;
    }

    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    $type = (string) ($file['type'] ?? '');
    if (!in_array($type, $allowed, true)) {
        return null;
    }

    $baseDir = __DIR__ . '/../../uploads/lighthouse_reports/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $projectId) . '/' . $auditDate . '/';
    if (!is_dir($baseDir)) {
        mkdir($baseDir, 0775, true);
    }

    $orig = basename((string) ($file['name'] ?? 'screenshot.webp'));
    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $orig);
    $target = $baseDir . $slot . '_' . uniqid('', true) . '_' . $safe;

    if (!move_uploaded_file($tmp, $target)) {
        return null;
    }

    $relative = str_replace(__DIR__ . '/../../', '', $target);
    return ['path' => $relative, 'name' => $orig];
}

try {
    if ($method === 'GET') {
        $projectId = isset($_GET['project_id']) ? trim((string) $_GET['project_id']) : '';
        if ($projectId === '') {
            $api->sendJsonResponse(400, 'project_id is required');
            exit;
        }
        if (!br_web_perf_staff_can_access($conn, $decoded, $projectId)) {
            $api->sendJsonResponse(403, 'You cannot view performance reports for this project');
            exit;
        }

        $schemaReady = br_web_perf_table_ready($conn);
        if (!$schemaReady) {
            $schemaReady = br_web_perf_ensure_schema($conn);
        }

        $reports = [];
        $listError = null;
        if ($schemaReady) {
            try {
                $auditDate = isset($_GET['audit_date']) ? trim((string) $_GET['audit_date']) : null;
                $reports = br_web_perf_list_reports($conn, $projectId, $auditDate);
            } catch (PDOException $e) {
                error_log('web_performance_report.php list: ' . $e->getMessage());
                $listError = 'Could not load audit history. If the table was created manually, run DESCRIBE project_web_performance_reports and match migration 147.';
            }
        }

        $isSuper = br_actor_is_super_admin($conn, $decoded);
        $setupHint = $schemaReady
            ? $listError
            : 'Table missing or incomplete. In phpMyAdmin on the same database the API uses: if CREATE says #1050 (already exists), run DESCRIBE project_web_performance_reports and compare to migrations/147_project_web_performance_reports.sql. Then deploy the latest web_performance_report.php and refresh.';

        $api->sendJsonResponse(200, 'OK', [
            'project_id' => $projectId,
            'reports' => $reports,
            'viewer_is_super_admin' => $isSuper,
            'edit_window_hours' => BR_WEB_PERF_EDIT_HOURS,
            'schema_ready' => $schemaReady,
            'setup_hint' => $setupHint,
        ]);
        exit;
    }

    if (!br_web_perf_ensure_schema($conn)) {
        $api->sendJsonResponse(
            503,
            'Web performance reports are not set up. Run migration 147_project_web_performance_reports.sql on the production database.'
        );
        exit;
    }

    $projectId = '';
    $body = [];
    if ($method === 'POST' && isset($_POST['project_id'])) {
        $projectId = trim((string) $_POST['project_id']);
        $body = $_POST;
    } else {
        $body = $api->getRequestData();
        if (!is_array($body)) {
            $body = [];
        }
        $projectId = isset($body['project_id']) ? trim((string) $body['project_id']) : '';
    }

    if ($projectId === '') {
        $api->sendJsonResponse(400, 'project_id is required');
        exit;
    }
    if (!br_web_perf_staff_can_access($conn, $decoded, $projectId)) {
        $api->sendJsonResponse(403, 'You cannot manage performance reports for this project');
        exit;
    }

    $check = $conn->prepare('SELECT id FROM projects WHERE id = ? LIMIT 1');
    $check->execute([$projectId]);
    if (!$check->fetch()) {
        $api->sendJsonResponse(404, 'Project not found');
        exit;
    }

    $isSuper = br_actor_is_super_admin($conn, $decoded);

    if ($method === 'POST') {
        $updateId = isset($body['id']) ? trim((string) $body['id']) : '';
        if ($updateId === '') {
            $auditGuess = isset($body['audit_date'])
                ? br_web_perf_normalize_audit_date(trim((string) $body['audit_date']))
                : '';
            if ($auditGuess !== '' && $projectId !== '') {
                $dup = $conn->prepare(
                    'SELECT id FROM project_web_performance_reports WHERE project_id = ? AND audit_date = ? LIMIT 1'
                );
                $dup->execute([$projectId, $auditGuess]);
                $dupId = $dup->fetchColumn();
                if ($dupId) {
                    $updateId = (string) $dupId;
                    $body['id'] = $updateId;
                }
            }
        }
        if ($updateId !== '') {
            $load = $conn->prepare('SELECT * FROM project_web_performance_reports WHERE id = ? AND project_id = ? LIMIT 1');
            $load->execute([$updateId, $projectId]);
            $existing = $load->fetch(PDO::FETCH_ASSOC);
            if (!$existing) {
                $api->sendJsonResponse(404, 'Report not found');
                exit;
            }

            $validated = webPerfValidatePayload(array_merge($existing, $body), false);
            if (!$validated['ok']) {
                $api->sendJsonResponse(422, $validated['message']);
                exit;
            }
            /** @var array<string, mixed> $incoming */
            $incoming = $validated['payload'];
            $auditDate = br_web_perf_normalize_audit_date((string) $existing['audit_date']);
            $mobileShot = webPerfStoreScreenshot($projectId, $auditDate, 'mobile', $_FILES['mobile_screenshot'] ?? null);
            $desktopShot = webPerfStoreScreenshot($projectId, $auditDate, 'desktop', $_FILES['desktop_screenshot'] ?? null);
            if ($mobileShot) {
                $incoming['mobile_screenshot_path'] = $mobileShot['path'];
                $incoming['mobile_screenshot_name'] = $mobileShot['name'];
            }
            if ($desktopShot) {
                $incoming['desktop_screenshot_path'] = $desktopShot['path'];
                $incoming['desktop_screenshot_name'] = $desktopShot['name'];
            }

            $merge = br_web_perf_merge_update($existing, $incoming, $isSuper);
            if (!$merge['allowed']) {
                $api->sendJsonResponse(403, $merge['message']);
                exit;
            }
            /** @var array<string, mixed> $merged */
            $merged = $merge['merged'];

            $stmt = $conn->prepare(
                'UPDATE project_web_performance_reports SET
                    outcome = ?,
                    mobile_performance = ?,
                    desktop_performance = ?,
                    mobile_accessibility = ?,
                    desktop_accessibility = ?,
                    mobile_best_practices = ?,
                    desktop_best_practices = ?,
                    mobile_seo = ?,
                    desktop_seo = ?,
                    notes = ?,
                    mobile_screenshot_path = ?,
                    mobile_screenshot_name = ?,
                    desktop_screenshot_path = ?,
                    desktop_screenshot_name = ?
                 WHERE id = ? AND project_id = ?'
            );
            $stmt->execute([
                $merged['outcome'],
                $merged['mobile_performance'],
                $merged['desktop_performance'],
                $merged['mobile_accessibility'],
                $merged['desktop_accessibility'],
                $merged['mobile_best_practices'],
                $merged['desktop_best_practices'],
                $merged['mobile_seo'],
                $merged['desktop_seo'],
                $merged['notes'],
                $merged['mobile_screenshot_path'],
                $merged['mobile_screenshot_name'],
                $merged['desktop_screenshot_path'],
                $merged['desktop_screenshot_name'],
                $updateId,
                $projectId,
            ]);

            $reports = br_web_perf_list_reports($conn, $projectId, $auditDate);
            if (!empty($reports[0])) {
                $api->sendJsonResponse(200, 'Report updated', $reports[0]);
                exit;
            }
            $reload = $conn->prepare('SELECT * FROM project_web_performance_reports WHERE id = ? AND project_id = ? LIMIT 1');
            $reload->execute([$updateId, $projectId]);
            $fresh = $reload->fetch(PDO::FETCH_ASSOC);
            $api->sendJsonResponse(200, 'Report updated', br_web_perf_shape_row($fresh ?: $existing));
            exit;
        }

        $validated = webPerfValidatePayload($body, true);
        if (!$validated['ok']) {
            $api->sendJsonResponse(422, $validated['message']);
            exit;
        }
        /** @var array<string, mixed> $payload */
        $payload = $validated['payload'];
        $auditDate = br_web_perf_normalize_audit_date($payload['audit_date']);

        $mobileShot = webPerfStoreScreenshot($projectId, $auditDate, 'mobile', $_FILES['mobile_screenshot'] ?? null);
        $desktopShot = webPerfStoreScreenshot($projectId, $auditDate, 'desktop', $_FILES['desktop_screenshot'] ?? null);

        $id = Utils::generateUUID();
        $stmt = $conn->prepare(
            'INSERT INTO project_web_performance_reports (
                id, project_id, outcome, audit_date,
                mobile_performance, desktop_performance,
                mobile_accessibility, desktop_accessibility,
                mobile_best_practices, desktop_best_practices,
                mobile_seo, desktop_seo,
                notes,
                mobile_screenshot_path, mobile_screenshot_name,
                desktop_screenshot_path, desktop_screenshot_name,
                submitted_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $id,
            $projectId,
            $payload['outcome'],
            $auditDate,
            $payload['mobile_performance'],
            $payload['desktop_performance'],
            $payload['mobile_accessibility'],
            $payload['desktop_accessibility'],
            $payload['mobile_best_practices'],
            $payload['desktop_best_practices'],
            $payload['mobile_seo'],
            $payload['desktop_seo'],
            $payload['notes'],
            $mobileShot['path'] ?? null,
            $mobileShot['name'] ?? null,
            $desktopShot['path'] ?? null,
            $desktopShot['name'] ?? null,
            $decoded->user_id ?? '',
        ]);

        $reports = br_web_perf_list_reports($conn, $projectId, $auditDate);
        if (!empty($reports[0])) {
            $api->sendJsonResponse(201, 'Report saved', $reports[0]);
            exit;
        }
        $load = $conn->prepare('SELECT * FROM project_web_performance_reports WHERE id = ? LIMIT 1');
        $load->execute([$id]);
        $saved = $load->fetch(PDO::FETCH_ASSOC) ?: null;
        $api->sendJsonResponse(201, 'Report saved', $saved ? br_web_perf_shape_row($saved) : ['id' => $id, 'audit_date' => $auditDate]);
        exit;
    }

    $api->sendJsonResponse(405, 'Method not allowed');
} catch (Throwable $e) {
    error_log('web_performance_report.php: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    $msg = $e instanceof PDOException
        ? 'Database error while loading performance reports'
        : 'Internal server error';
    $api->sendJsonResponse(500, $msg);
}