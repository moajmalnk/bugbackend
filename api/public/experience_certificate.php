<?php
/**
 * Why: Public Experience Certificate verification — unguessable token is the
 * access check. Returns only the published snapshot (no bank/address/HR extras).
 */
require_once __DIR__ . '/../../config/cors.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../utils/experience_certificates.php';

header('Content-Type: application/json');
header('Cache-Control: private, no-cache');
header('Vary: Origin');
header('X-Robots-Tag: noindex, nofollow');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$token = isset($_GET['token']) ? strtolower(trim((string) $_GET['token'])) : '';
if (!experienceCertificatesIsToken($token)) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Certificate not found']);
    exit;
}

try {
    $pdo = Database::getInstance()->getConnection();
    experienceCertificatesEnsureSchema($pdo);
    $row = experienceCertificatesFindByToken($pdo, $token);

    if ($row === null) {
        error_log(json_encode([
            'event' => 'experience_certificate.public.miss',
            'reason' => 'not_found',
        ]));
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Certificate not found']);
        exit;
    }

    $status = (string) ($row['status'] ?? '');
    if ($status !== 'active') {
        error_log(json_encode([
            'event' => 'experience_certificate.public.miss',
            'reason' => 'revoked',
            'reference_no' => (string) ($row['reference_no'] ?? ''),
        ]));
        http_response_code(410);
        echo json_encode([
            'success' => false,
            'message' => 'This verification link has been revoked',
        ]);
        exit;
    }

    $payload = experienceCertificatesDecodePayload($row);
    if ($payload === null) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Certificate data is unavailable']);
        exit;
    }

    echo json_encode([
        'success' => true,
        'message' => 'Verified',
        'data' => [
            'verified' => true,
            'issuer' => 'CODO AI Innovations',
            'reference_no' => (string) ($row['reference_no'] ?? $payload['referenceNo']),
            'issued_at' => $row['created_at'] ?? null,
            'status' => 'active',
            'certificate' => $payload,
        ],
    ]);
} catch (Throwable $e) {
    error_log(json_encode([
        'event' => 'experience_certificate.public.failed',
        'error' => $e->getMessage(),
    ]));
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not verify this certificate']);
}
