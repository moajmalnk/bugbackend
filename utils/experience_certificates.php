<?php
/**
 * Why: Persist Experience Certificate snapshots with unguessable public tokens
 * so anyone can verify/download without login; only Admin mints/revokes.
 */

function experienceCertificatesEnsureSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS experience_certificates (
            id VARCHAR(36) NOT NULL PRIMARY KEY,
            user_id VARCHAR(36) NOT NULL,
            token VARCHAR(64) NOT NULL,
            reference_no VARCHAR(80) NOT NULL,
            payload_json LONGTEXT NOT NULL,
            status ENUM('active','revoked') NOT NULL DEFAULT 'active',
            created_by VARCHAR(36) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at DATETIME NULL,
            UNIQUE KEY uq_experience_cert_token (token),
            KEY idx_experience_cert_user (user_id),
            KEY idx_experience_cert_status (status),
            KEY idx_experience_cert_user_status (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function experienceCertificatesIsToken(string $token): bool
{
    return (bool) preg_match('/^[a-f0-9]{32,64}$/', $token);
}

function experienceCertificatesNewToken(): string
{
    return bin2hex(random_bytes(24));
}

function experienceCertificatesNewId(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

/**
 * @return array<string,mixed>|null
 */
function experienceCertificatesFindByToken(PDO $pdo, string $token): ?array
{
    experienceCertificatesEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT * FROM experience_certificates WHERE token = ? LIMIT 1'
    );
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * @return array<string,mixed>|null
 */
function experienceCertificatesFindActiveForUser(PDO $pdo, string $userId): ?array
{
    experienceCertificatesEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        "SELECT * FROM experience_certificates
         WHERE user_id = ? AND status = 'active'
         ORDER BY created_at DESC
         LIMIT 1"
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function experienceCertificatesRevokeActiveForUser(PDO $pdo, string $userId): int
{
    experienceCertificatesEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        "UPDATE experience_certificates
         SET status = 'revoked', revoked_at = NOW()
         WHERE user_id = ? AND status = 'active'"
    );
    $stmt->execute([$userId]);
    return (int) $stmt->rowCount();
}

/**
 * Allowed payload keys for storage + public verify (certificate fields only).
 *
 * @return list<string>
 */
function experienceCertificatesPayloadKeys(): array
{
    return [
        'fullName',
        'salutation',
        'designation',
        'employmentType',
        'startDate',
        'endDate',
        'referenceNo',
        'certificateDate',
        'assessment',
        'technologies',
        'responsibilities',
        'signatoryLabel',
        'signatoryName',
        'signatoryTitle',
        'signatoryCompany',
    ];
}

/**
 * @param array<string,mixed> $input
 * @return array{ok:bool,payload?:array<string,mixed>,error?:string}
 */
function experienceCertificatesNormalizePayload(array $input): array
{
    $salutation = trim((string) ($input['salutation'] ?? 'Mr'));
    if (!in_array($salutation, ['Mr', 'Ms', 'Mx'], true)) {
        return ['ok' => false, 'error' => 'Invalid salutation'];
    }

    $required = [
        'fullName' => 120,
        'designation' => 120,
        'employmentType' => 60,
        'startDate' => 40,
        'endDate' => 40,
        'referenceNo' => 80,
        'certificateDate' => 40,
        'assessment' => 800,
        'responsibilities' => 4000,
        'signatoryLabel' => 80,
        'signatoryName' => 80,
        'signatoryTitle' => 80,
        'signatoryCompany' => 120,
    ];

    $out = [
        'salutation' => $salutation,
        'technologies' => mb_substr(trim((string) ($input['technologies'] ?? '')), 0, 4000),
    ];

    foreach ($required as $key => $max) {
        $value = trim((string) ($input[$key] ?? ''));
        if ($value === '') {
            return ['ok' => false, 'error' => $key . ' is required'];
        }
        $out[$key] = mb_substr($value, 0, $max);
    }

    foreach (['startDate', 'endDate', 'certificateDate'] as $dateKey) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $out[$dateKey])) {
            return ['ok' => false, 'error' => $dateKey . ' must be YYYY-MM-DD'];
        }
    }

    return ['ok' => true, 'payload' => $out];
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>|null
 */
function experienceCertificatesDecodePayload(array $row): ?array
{
    $raw = (string) ($row['payload_json'] ?? '');
    if ($raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return null;
    }
    $normalized = experienceCertificatesNormalizePayload($decoded);
    return $normalized['ok'] ? $normalized['payload'] : null;
}

/**
 * Mint a new active certificate (revokes previous active for the same user).
 *
 * @param array<string,mixed> $payload
 * @return array<string,mixed>
 */
function experienceCertificatesPublish(
    PDO $pdo,
    string $userId,
    array $payload,
    ?string $createdBy
): array {
    experienceCertificatesEnsureSchema($pdo);
    experienceCertificatesRevokeActiveForUser($pdo, $userId);

    $id = experienceCertificatesNewId();
    $token = experienceCertificatesNewToken();
    $referenceNo = (string) ($payload['referenceNo'] ?? '');

    $stmt = $pdo->prepare(
        'INSERT INTO experience_certificates
            (id, user_id, token, reference_no, payload_json, status, created_by, created_at)
         VALUES
            (?, ?, ?, ?, ?, \'active\', ?, NOW())'
    );
    $stmt->execute([
        $id,
        $userId,
        $token,
        $referenceNo,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $createdBy,
    ]);

    $created = experienceCertificatesFindByToken($pdo, $token);
    if (!$created) {
        throw new RuntimeException('Failed to publish experience certificate');
    }
    return $created;
}

/**
 * Staff-facing active link meta (no full payload dump required for list).
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function experienceCertificatesStaffMeta(array $row): array
{
    $payload = experienceCertificatesDecodePayload($row);
    return [
        'id' => (string) ($row['id'] ?? ''),
        'token' => (string) ($row['token'] ?? ''),
        'reference_no' => (string) ($row['reference_no'] ?? ''),
        'status' => (string) ($row['status'] ?? ''),
        'created_at' => $row['created_at'] ?? null,
        'public_path' => '/verify/certificate/' . (string) ($row['token'] ?? ''),
        // Why: Dialog restores last published dates/fields so reopen/update
        // does not reset start/end/certificate dates to "today".
        'certificate' => $payload,
    ];
}
