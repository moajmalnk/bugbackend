<?php
/**
 * Why: Admin/Super Admin publish, inspect, or revoke Experience Certificate
 * verification links. Payload snapshot is what the public page rebuilds as PDF.
 *
 * GET    ?user_id=  → active link meta (if any)
 * POST   { user_id, ...payload } → publish (revokes previous active)
 * DELETE { user_id } or ?user_id= → revoke active
 */
require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/../../utils/experience_certificates.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$api = new BaseAPI();
$decoded = $api->validateToken();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$conn = $api->getConnection();

if (!BaseAPI::hasGlobalDataScope($decoded)) {
    $api->sendJsonResponse(403, 'Admin access required');
    exit;
}

$actorId = isset($decoded->user_id) ? (string) $decoded->user_id : '';

try {
    experienceCertificatesEnsureSchema($conn);

    if ($method === 'GET') {
        $userId = isset($_GET['user_id']) ? trim((string) $_GET['user_id']) : '';
        if ($userId === '') {
            $api->sendJsonResponse(400, 'user_id is required');
            exit;
        }

        $exists = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $exists->execute([$userId]);
        if (!$exists->fetchColumn()) {
            $api->sendJsonResponse(404, 'User not found');
            exit;
        }

        $active = experienceCertificatesFindActiveForUser($conn, $userId);
        $api->sendJsonResponse(200, 'OK', [
            'user_id' => $userId,
            'active' => $active ? experienceCertificatesStaffMeta($active) : null,
        ]);
        exit;
    }

    $data = $api->getRequestData();
    if (!is_array($data)) {
        $data = [];
    }

    $userId = isset($data['user_id'])
        ? trim((string) $data['user_id'])
        : (isset($_GET['user_id']) ? trim((string) $_GET['user_id']) : '');

    if ($userId === '') {
        $api->sendJsonResponse(400, 'user_id is required');
        exit;
    }

    $exists = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $exists->execute([$userId]);
    if (!$exists->fetchColumn()) {
        $api->sendJsonResponse(404, 'User not found');
        exit;
    }

    if ($method === 'DELETE') {
        $revoked = experienceCertificatesRevokeActiveForUser($conn, $userId);
        error_log(json_encode([
            'event' => 'experience_certificate.revoke',
            'user_id' => $userId,
            'actor_id' => $actorId,
            'revoked_count' => $revoked,
            'outcome' => 'ok',
        ]));
        $api->sendJsonResponse(200, 'Verification link revoked', [
            'user_id' => $userId,
            'revoked' => $revoked > 0,
        ]);
        exit;
    }

    if ($method !== 'POST') {
        $api->sendJsonResponse(405, 'Method not allowed');
        exit;
    }

    $normalized = experienceCertificatesNormalizePayload($data);
    if (!$normalized['ok']) {
        $api->sendJsonResponse(422, $normalized['error'] ?? 'Invalid certificate payload');
        exit;
    }

    /** @var array<string,mixed> $payload */
    $payload = $normalized['payload'];
    $row = experienceCertificatesPublish($conn, $userId, $payload, $actorId !== '' ? $actorId : null);
    $meta = experienceCertificatesStaffMeta($row);

    error_log(json_encode([
        'event' => 'experience_certificate.publish',
        'user_id' => $userId,
        'actor_id' => $actorId,
        'reference_no' => $meta['reference_no'] ?? '',
        'outcome' => 'ok',
    ]));

    $api->sendJsonResponse(200, 'Verification link published', [
        'user_id' => $userId,
        'token' => $meta['token'],
        'reference_no' => $meta['reference_no'],
        'public_path' => $meta['public_path'],
        'created_at' => $meta['created_at'],
        'status' => $meta['status'],
    ]);
} catch (Throwable $e) {
    error_log(json_encode([
        'event' => 'experience_certificate.api.failed',
        'actor_id' => $actorId,
        'error' => $e->getMessage(),
    ]));
    $api->sendJsonResponse(500, 'Could not manage experience certificate link');
}
