<?php
// Prevent caching to ensure fresh data
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/ProjectController.php';

$api = new BaseAPI();
$decoded = $api->validateToken();
$user_id = $decoded->user_id;
$user_role = $decoded->role;

// Check impersonation in multiple ways for robustness
$is_impersonated = false;
if (isset($decoded->impersonated)) {
    $is_impersonated = $decoded->impersonated === true || $decoded->impersonated === 'true' || $decoded->impersonated === 1;
}
// Also check if admin_id is set (indicating impersonation)
if (!$is_impersonated && isset($decoded->admin_id) && !empty($decoded->admin_id)) {
    $is_impersonated = true;
}

$conn = $api->getConnection();
$user_role_lower = strtolower(trim((string) $user_role));

// Why: Acting Admin (including Admin impersonation targets) sees the full catalog.
// Developers browse all when not impersonating; impersonated testers/devs stay membership-scoped.
$is_admin_scope = BaseAPI::hasGlobalDataScope($decoded);
$is_developer_browse = ($user_role_lower === 'developer' && !$is_impersonated);
$includeArchived = $is_admin_scope || $is_developer_browse;
$archivedClause = $includeArchived ? '' : " AND (p.status != 'archived' OR p.status IS NULL)";

// Why: Soft-deleted recycle-bin projects must never appear in the live Projects list/counts.
$hasDeletedAt = false;
try {
    $colStmt = $conn->query("SHOW COLUMNS FROM projects LIKE 'deleted_at'");
    $hasDeletedAt = $colStmt && $colStmt->rowCount() > 0;
} catch (Throwable $e) {
    $hasDeletedAt = false;
}
$liveClause = $hasDeletedAt ? 'deleted_at IS NULL' : '1=1';
$liveClauseP = $hasDeletedAt ? 'p.deleted_at IS NULL' : '1=1';

if ($is_admin_scope || $is_developer_browse) {
    // Admin/developer browse: return live projects; archived hidden on frontend unless filtered/searched
    $query = $includeArchived
        ? "SELECT * FROM projects WHERE {$liveClause} ORDER BY created_at DESC"
        : "SELECT * FROM projects WHERE {$liveClause} AND (status != 'archived' OR status IS NULL) ORDER BY created_at DESC";
    $stmt = $conn->prepare($query);
    $stmt->execute();
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    // Testers, creators, and non-admin impersonation — assigned live projects only
    $query = "SELECT DISTINCT p.* FROM projects p
              INNER JOIN project_members pm ON p.id = pm.project_id
              WHERE pm.user_id = ? AND {$liveClauseP}{$archivedClause}
              ORDER BY p.created_at DESC";
    $stmt = $conn->prepare($query);
    $stmt->execute([$user_id]);
    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Add members + bug/member stats in batch (avoids N+1 API calls from the frontend)
require_once __DIR__ . '/projectStatsHelper.php';
try {
    attachProjectListStats($conn, $projects);
} catch (Throwable $e) {
    // Why: Stats enrichment must never wipe an otherwise valid project catalog.
    error_log('getAll.php attachProjectListStats: ' . $e->getMessage());
}

$api->sendJsonResponse(200, "Projects retrieved successfully", $projects); 