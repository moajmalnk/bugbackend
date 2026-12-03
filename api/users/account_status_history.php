<?php
/**
 * GET ?id=<user_uuid> — activate/deactivate history for one user (admin / USERS_EDIT).
 */
require_once __DIR__ . '/../../config/cors.php';
header('Content-Type: application/json');
require_once __DIR__ . '/UserController.php';
require_once __DIR__ . '/../../utils/user_account_status_history.php';
require_once __DIR__ . '/../../utils/PermissionManager.php';

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        throw new Exception('Method not allowed', 405);
    }

    $controller = new UserController();
    $actor = $controller->validateToken();
    $pm = PermissionManager::getInstance();
    $isAdmin = isset($actor->role) && strtolower((string) $actor->role) === 'admin';
    if (
        !$isAdmin
        && !$pm->hasPermissionOrAdmin($actor->user_id ?? '', 'USERS_EDIT', $actor->role ?? null)
    ) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }

    $userId = isset($_GET['id']) ? trim((string) $_GET['id']) : '';
    if ($userId === '' || !preg_match('/^[0-9a-fA-F-]{36}$/', $userId)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid user ID']);
        exit;
    }

    $conn = $controller->getConnection();
    if (!$conn) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Database connection failed']);
        exit;
    }

    $exists = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $exists->execute([$userId]);
    if (!$exists->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'User not found']);
        exit;
    }

    $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 100;
    $history = br_list_user_account_status_history($conn, $userId, $limit);

    echo json_encode([
        'success' => true,
        'data' => [
            'user_id' => $userId,
            'history' => $history,
        ],
    ]);
} catch (Exception $e) {
    $code = (int) ($e->getCode() ?: 500);
    if ($code < 400 || $code > 599) {
        $code = 500;
    }
    error_log('account_status_history.php: ' . $e->getMessage());
    http_response_code($code);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage() ?: 'An unexpected error occurred',
    ]);
}
