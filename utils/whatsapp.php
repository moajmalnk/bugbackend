<?php
/**
 * WhatsApp utility functions for BugRicer
 */

// Set timezone to IST
date_default_timezone_set('Asia/Kolkata');

// WhatsApp API configuration - BugRicer Notify API
// Prefer env vars if set (e.g. in .env), fallback to defaults
$envDir = dirname(__DIR__);
$envFile = $envDir . DIRECTORY_SEPARATOR . '.env';
if (file_exists($envFile) && is_readable($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        if (preg_match('/^WHATSAPP_API_KEY=(.+)$/', $line, $m)) {
            define('WHATSAPP_API_KEY', trim($m[1], " \t\n\r\0\x0B\"'"));
        }
        if (preg_match('/^WHATSAPP_ADMIN_NUMBERS=(.+)$/', $line, $m)) {
            define('WHATSAPP_ADMIN_NUMBERS', trim($m[1], " \t\n\r\0\x0B\"'"));
        }
    }
}
if (!defined('WHATSAPP_API_URL')) define('WHATSAPP_API_URL', 'https://notifyapi.bugricer.com/wapp/api/send');
if (!defined('WHATSAPP_API_KEY')) define('WHATSAPP_API_KEY', 'dfedcb5f0d514809f40f26b078eba6b8');
if (!defined('WHATSAPP_ADMIN_NUMBERS')) define('WHATSAPP_ADMIN_NUMBERS', '919497792540,918848676627');

/**
 * Why: Multi-format retries used to queue duplicate Notify campaigns when the first
 * attempt returned Pending (treated as failure). One canonical E.164 digit string
 * prevents Pending piles and "No valid Mobile Found" from concatenated numbers.
 *
 * @param string $phone Phone number to normalize
 * @return array Array with at most one international format (digits only, no +)
 */
function getPhoneFormatsForWhatsApp($phone) {
    $canonical = br_whatsapp_canonical_number($phone);
    if ($canonical === null) {
        error_log("📱 Phone normalization failed for: '$phone'");
        return [];
    }
    error_log("📱 Phone normalization: '$phone' -> canonical: '$canonical'");
    return [$canonical];
}

/**
 * @return string|null Digits-only international number, or null if invalid
 */
function br_whatsapp_canonical_number($phone) {
    $digits = preg_replace('/\D/', '', (string) $phone);
    if ($digits === null || $digits === '') {
        return null;
    }

    // Reject concatenated / garbage numbers (E.164 max 15 digits)
    if (strlen($digits) > 15 || strlen($digits) < 8) {
        error_log("📱 Rejecting invalid phone length " . strlen($digits) . ": $digits");
        return null;
    }

    // India local 10-digit (starts 6–9)
    if (strlen($digits) === 10 && preg_match('/^[6-9]/', $digits)) {
        return '91' . $digits;
    }

    // India with leading 0: 0XXXXXXXXXX
    if (strlen($digits) === 11 && $digits[0] === '0' && preg_match('/^0[6-9]/', $digits)) {
        return '91' . substr($digits, 1);
    }

    // Qatar local 8-digit
    if (strlen($digits) === 8) {
        return '974' . $digits;
    }

    // Already international (91… / 974… / other)
    return $digits;
}

/**
 * Serialize Notify sends across PHP workers so bursts do not leave campaigns Pending.
 *
 * @template T
 * @param callable():T $fn
 * @return T
 */
function br_whatsapp_with_send_lock(callable $fn, int $minGapMs = 900) {
    $lockPath = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'bugricer_whatsapp_send.lock';
    $fp = @fopen($lockPath, 'c+');
    if ($fp) {
        @flock($fp, LOCK_EX);
        rewind($fp);
        $lastMs = (int) trim((string) stream_get_contents($fp));
        $nowMs = (int) floor(microtime(true) * 1000);
        $waitMs = $minGapMs - ($nowMs - $lastMs);
        if ($waitMs > 0 && $waitMs <= 8000) {
            usleep($waitMs * 1000);
        }
        try {
            return $fn();
        } finally {
            $doneMs = (int) floor(microtime(true) * 1000);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) $doneMs);
            fflush($fp);
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    usleep($minGapMs * 1000);
    return $fn();
}

/**
 * Parse BugRicer Notify / legacy gateway JSON into a delivery outcome.
 *
 * Why: Pending/Queued means Notify accepted the campaign. Treating that as failure
 * caused alternate-format retries and duplicate stuck Pending rows.
 *
 * @return array{accepted:bool,delivered:bool,pending:bool,error:?string,status:string}
 */
function br_whatsapp_parse_notify_response(int $httpCode, string $response): array {
    $out = [
        'accepted' => false,
        'delivered' => false,
        'pending' => false,
        'error' => null,
        'status' => '',
    ];

    $json = json_decode($response, true);
    if (!is_array($json)) {
        $lower = strtolower($response);
        if ($httpCode === 200 && (
            strpos($lower, 'success') !== false
            || strpos($lower, 'sent') !== false
            || strpos($lower, 'finished') !== false
            || trim($response) === ''
        )) {
            $out['accepted'] = true;
            $out['delivered'] = true;
            $out['status'] = 'finished';
            return $out;
        }
        if ($httpCode >= 400 || $httpCode === 0) {
            $out['error'] = substr($response !== '' ? $response : 'HTTP ' . $httpCode, 0, 300);
        }
        return $out;
    }

    $status = strtolower(trim((string) ($json['status'] ?? '')));
    $out['status'] = $status;
    $err = $json['error'] ?? $json['errormsg'] ?? null;
    if (is_string($err) && $err !== '') {
        $errLower = strtolower($err);
        // Legacy gateway used status=success with errormsg "1 saved sucessfully"
        $isLegacySaved = strpos($errLower, 'saved') !== false || strpos($errLower, 'sucess') !== false;
        if (!$isLegacySaved && ($httpCode >= 400 || $status === 'error' || $status === 'failed')) {
            $out['error'] = substr($err, 0, 300);
            return $out;
        }
    }

    if ($httpCode >= 400 || $status === 'error' || $status === 'failed') {
        $out['error'] = substr(
            is_string($err) && $err !== '' ? $err : ('HTTP ' . $httpCode . ' ' . $status),
            0,
            300
        );
        return $out;
    }

    $details = $json['details'] ?? null;
    $detailsHay = is_array($details) ? strtolower(implode(' ', $details)) : '';

    if (in_array($status, ['finished', 'success', 'sent', 'delivered', 'ok'], true)
        || strpos($detailsHay, 'sent') !== false
    ) {
        $out['accepted'] = true;
        $out['delivered'] = true;
        return $out;
    }

    if (in_array($status, ['pending', 'queued', 'processing', 'accepted'], true)) {
        $out['accepted'] = true;
        $out['pending'] = true;
        return $out;
    }

    // Legacy: status=success / empty status with HTTP 200 and no hard error
    if ($httpCode === 200 && ($status === '' || $status === 'success') && empty($json['error'])) {
        $out['accepted'] = true;
        $out['delivered'] = ($status === 'success' || $status === '');
        return $out;
    }

    return $out;
}

/**
 * Send WhatsApp message using the API (single attempt).
 *
 * Why: Put number/msg in POST body (not query string) so long bug texts are not
 * truncated by URL limits, and wait long enough for Notify to return Finished.
 *
 * @param string $mobile Phone number in exact format
 * @param string $message The message to send
 * @return array{success:bool,accepted:bool,pending:bool,response:string,httpCode:int,format?:string,error?:string}
 */
function sendWhatsAppMessageSingle($mobile, $message) {
    try {
        $mobile = preg_replace('/\D/', '', (string) $mobile);
        if ($mobile === null || $mobile === '') {
            error_log('📱 Invalid/empty phone number');
            return ['success' => false, 'accepted' => false, 'pending' => false, 'response' => 'Invalid phone', 'httpCode' => 0, 'error' => 'invalid_phone'];
        }

        return br_whatsapp_with_send_lock(function () use ($mobile, $message) {
            // Why: Notify historically reads query params; long bug texts blow URL limits.
            // Send number/msg in POST body always, and mirror short msgs into the query
            // so older GET-only gateways keep working.
            $url = WHATSAPP_API_URL . '?apikey=' . urlencode(WHATSAPP_API_KEY)
                . '&number=' . urlencode($mobile);
            $encodedMsg = urlencode($message);
            if (strlen($encodedMsg) <= 1800) {
                $url .= '&msg=' . $encodedMsg;
            }
            $postFields = http_build_query([
                'number' => $mobile,
                'msg' => $message,
            ]);

            error_log("📱 Sending WhatsApp to: $mobile (POST+query, msg_len=" . strlen((string) $message) . ')');

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 45);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

            $response = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                error_log("❌ WhatsApp API cURL error for $mobile: $curlError");
                return ['success' => false, 'accepted' => false, 'pending' => false, 'response' => $curlError, 'httpCode' => 0, 'error' => 'curl_error', 'format' => $mobile];
            }

            $response = (string) $response;
            error_log("📱 WhatsApp API Response for $mobile (HTTP $httpCode): " . substr($response, 0, 500));

            $parsed = br_whatsapp_parse_notify_response($httpCode, $response);

            if ($parsed['pending']) {
                error_log("⏳ WhatsApp accepted but still Pending for $mobile — not retrying other formats");
            }

            return [
                'success' => $parsed['accepted'],
                'accepted' => $parsed['accepted'],
                'pending' => $parsed['pending'],
                'delivered' => $parsed['delivered'],
                'response' => $response,
                'httpCode' => $httpCode,
                'format' => $mobile,
                'error' => $parsed['error'],
                'notify_status' => $parsed['status'],
            ];
        }, 900);
    } catch (Exception $e) {
        error_log('❌ WhatsApp exception for ' . $mobile . ': ' . $e->getMessage());
        return ['success' => false, 'accepted' => false, 'pending' => false, 'response' => $e->getMessage(), 'httpCode' => 0, 'error' => 'exception'];
    }
}

/**
 * Why: Resend must replay the same text. The body stays in the delivery log,
 * capped so a huge payload cannot blow the TEXT column.
 */
function br_whatsapp_message_meta(string $message, array $extra = []): array
{
    $max = 12000;
    $length = mb_strlen($message);
    return array_merge($extra, [
        'body' => mb_substr($message, 0, $max),
        'body_truncated' => $length > $max,
        'body_hash' => substr(hash('sha256', $message), 0, 24),
    ]);
}

function br_whatsapp_error_is_campaign_busy(?string $error): bool
{
    $text = strtolower((string) $error);
    return strpos($text, 'already sending') !== false
        || strpos($text, 'wait until it finishes') !== false;
}

/**
 * Send one WhatsApp message and log the outcome, including the text needed for a later resend.
 *
 * @param string $mobile Phone number
 * @param string $message The message to send
 * @return bool True when Notify accepted the message (Finished or Pending)
 */
function sendWhatsAppMessage($mobile, $message) {
    require_once __DIR__ . '/notification_delivery_log.php';
    require_once __DIR__ . '/inactive_account_channels.php';

    if (br_phone_blocked_for_inactive_account((string) $mobile)) {
        br_log_notification_delivery(
            'whatsapp',
            'failed',
            (string) $mobile,
            'account_inactive',
            null,
            null,
            br_whatsapp_message_meta((string) $message)
        );
        return false;
    }

    $formats = getPhoneFormatsForWhatsApp($mobile);
    if ($formats === []) {
        error_log("❌ Invalid WhatsApp phone number: $mobile");
        br_log_notification_delivery(
            'whatsapp',
            'failed',
            (string) $mobile,
            'invalid_phone',
            null,
            null,
            br_whatsapp_message_meta((string) $message)
        );
        return false;
    }

    $format = $formats[0];
    error_log("📱 sendWhatsAppMessage called - Original: $mobile, canonical: $format");

    $result = sendWhatsAppMessageSingle($format, $message);

    if (!empty($result['success'])) {
        $state = !empty($result['pending']) ? 'pending' : 'sent';
        error_log("✅ WhatsApp message accepted ($state) using format: $format");
        br_log_notification_delivery(
            'whatsapp',
            'sent',
            (string) $mobile,
            !empty($result['pending']) ? 'notify_status_pending' : null,
            null,
            null,
            br_whatsapp_message_meta((string) $message, [
                'format' => $format,
                'httpCode' => $result['httpCode'] ?? null,
                'notify_status' => $result['notify_status'] ?? null,
                'pending' => !empty($result['pending']),
            ])
        );
        return true;
    }

    $lastError = substr((string) ($result['error'] ?? $result['response'] ?? 'failed'), 0, 200);
    error_log("❌ WhatsApp send failed for $mobile (HTTP " . ($result['httpCode'] ?? 0) . "): $lastError");
    br_log_notification_delivery(
        'whatsapp',
        'failed',
        (string) $mobile,
        $lastError,
        null,
        null,
        br_whatsapp_message_meta((string) $message, [
            'format' => $format,
            'httpCode' => $result['httpCode'] ?? null,
        ])
    );
    return false;
}

/**
 * Why: Retrying a failed row in place stops a second click from queuing another
 * campaign, and skips the send when a later success already covered that text.
 *
 * @return array{http:int,payload:array<string,mixed>}
 */
function br_resend_failed_whatsapp(PDO $conn, int $logId): array
{
    require_once __DIR__ . '/notification_delivery_log.php';
    br_ensure_notification_delivery_log($conn);

    if ($logId <= 0) {
        return ['http' => 400, 'payload' => ['success' => false, 'message' => 'log_id is required']];
    }

    $conn->beginTransaction();
    try {
        $stmt = $conn->prepare(
            'SELECT id, channel, status, recipient, error_message, meta, created_at
             FROM notification_delivery_log WHERE id = ? LIMIT 1 FOR UPDATE'
        );
        $stmt->execute([$logId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $conn->rollBack();
            return ['http' => 404, 'payload' => ['success' => false, 'message' => 'Delivery log not found']];
        }
        if (($row['channel'] ?? '') !== 'whatsapp' || ($row['status'] ?? '') !== 'failed') {
            $conn->rollBack();
            return [
                'http' => 409,
                'payload' => ['success' => false, 'message' => 'Only a failed WhatsApp message can be resent'],
            ];
        }

        $meta = json_decode((string) ($row['meta'] ?? ''), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $lockUntil = (int) ($meta['retry_lock'] ?? 0);
        if ($lockUntil > time()) {
            $conn->rollBack();
            return [
                'http' => 409,
                'payload' => [
                    'success' => false,
                    'code' => 'in_progress',
                    'message' => 'A resend for this message is already running.',
                ],
            ];
        }

        $body = (string) ($meta['body'] ?? '');
        if (trim($body) === '' || !empty($meta['body_truncated'])) {
            $conn->rollBack();
            return [
                'http' => 422,
                'payload' => [
                    'success' => false,
                    'code' => 'missing_body',
                    'message' => 'This failure was logged without the full message text, so it cannot be resent.',
                ],
            ];
        }

        $lastAttempt = (int) ($meta['last_attempt_at'] ?? 0);
        if ($lastAttempt <= 0) {
            $created = strtotime((string) ($row['created_at'] ?? ''));
            $lastAttempt = $created ?: 0;
        }
        if (
            br_whatsapp_error_is_campaign_busy($row['error_message'] ?? null)
            && $lastAttempt > 0
            && (time() - $lastAttempt) < 45
        ) {
            $conn->rollBack();
            return [
                'http' => 409,
                'payload' => [
                    'success' => false,
                    'code' => 'campaign_busy',
                    'message' => 'A WhatsApp campaign is still sending. Wait until it finishes, then resend.',
                ],
            ];
        }

        $hash = (string) ($meta['body_hash'] ?? '');
        $coveredBy = $hash !== '' ? br_whatsapp_later_delivery_id($conn, $row, $hash) : null;
        if ($coveredBy) {
            $meta['resolved_reason'] = 'later_delivery';
            $meta['resolved_by'] = $coveredBy;
            $meta['retry_lock'] = 0;
            br_write_whatsapp_delivery_state($conn, $logId, 'sent', null, $meta);
            $conn->commit();
            return [
                'http' => 200,
                'payload' => [
                    'success' => true,
                    'message' => 'Already delivered in a later send. Marked as sent.',
                    'data' => ['id' => $logId, 'status' => 'sent', 'already_delivered' => true],
                ],
            ];
        }

        $meta['retry_lock'] = time() + 90;
        br_write_whatsapp_delivery_state(
            $conn,
            $logId,
            'failed',
            (string) ($row['error_message'] ?? ''),
            $meta
        );
        $conn->commit();
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        throw $e;
    }

    try {
        $formats = getPhoneFormatsForWhatsApp((string) $row['recipient']);
        if ($formats === []) {
            br_finish_whatsapp_resend($conn, $logId, false, 'invalid_phone');
            return [
                'http' => 422,
                'payload' => ['success' => false, 'message' => 'Phone number is not valid for WhatsApp.'],
            ];
        }

        $result = sendWhatsAppMessageSingle($formats[0], $body);
        $ok = !empty($result['success']);
        $error = $ok
            ? null
            : substr((string) ($result['error'] ?? $result['response'] ?? 'failed'), 0, 200);
        br_finish_whatsapp_resend($conn, $logId, $ok, $error, [
            'format' => $formats[0],
            'httpCode' => $result['httpCode'] ?? null,
            'notify_status' => $result['notify_status'] ?? null,
            'pending' => !empty($result['pending']),
        ]);

        if ($ok) {
            return [
                'http' => 200,
                'payload' => [
                    'success' => true,
                    'message' => !empty($result['pending'])
                        ? 'WhatsApp accepted the message and is still delivering it.'
                        : 'WhatsApp message resent.',
                    'data' => ['id' => $logId, 'status' => 'sent', 'already_delivered' => false],
                ],
            ];
        }

        $busy = br_whatsapp_error_is_campaign_busy($error);
        return [
            'http' => $busy ? 409 : 502,
            'payload' => [
                'success' => false,
                'code' => $busy ? 'campaign_busy' : 'send_failed',
                'message' => $busy
                    ? 'A WhatsApp campaign is still sending. Wait until it finishes, then resend.'
                    : ('WhatsApp did not accept the resend.' . ($error ? ' ' . $error : '')),
            ],
        ];
    } catch (Throwable $e) {
        br_finish_whatsapp_resend($conn, $logId, false, 'resend_exception');
        throw $e;
    }
}

function br_whatsapp_later_delivery_id(PDO $conn, array $failedRow, string $hash): ?int
{
    $stmt = $conn->prepare(
        "SELECT id, recipient, meta
         FROM notification_delivery_log
         WHERE channel = 'whatsapp' AND status = 'sent' AND id <> ? AND created_at >= ?
         ORDER BY id DESC
         LIMIT 200"
    );
    $stmt->execute([(int) $failedRow['id'], $failedRow['created_at']]);
    $digits = preg_replace('/\D/', '', (string) ($failedRow['recipient'] ?? ''));
    while ($sent = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $sentDigits = preg_replace('/\D/', '', (string) ($sent['recipient'] ?? ''));
        if ($digits === '' || $sentDigits !== $digits) {
            continue;
        }
        $sentMeta = json_decode((string) ($sent['meta'] ?? ''), true);
        if (is_array($sentMeta) && (string) ($sentMeta['body_hash'] ?? '') === $hash) {
            return (int) $sent['id'];
        }
    }
    return null;
}

function br_write_whatsapp_delivery_state(PDO $conn, int $id, string $status, ?string $error, array $meta): void
{
    require_once __DIR__ . '/notification_delivery_log.php';
    $status = $status === 'sent' ? 'sent' : 'failed';
    $stmt = $conn->prepare(
        'UPDATE notification_delivery_log SET status = ?, error_message = ?, meta = ? WHERE id = ?'
    );
    $stmt->execute([
        $status,
        $status === 'sent' ? null : ($error !== null ? mb_substr($error, 0, 500) : null),
        br_notification_delivery_meta_json($meta),
        $id,
    ]);
}

function br_finish_whatsapp_resend(PDO $conn, int $logId, bool $ok, ?string $error, array $extra = []): void
{
    $stmt = $conn->prepare('SELECT meta FROM notification_delivery_log WHERE id = ? LIMIT 1');
    $stmt->execute([$logId]);
    $meta = json_decode((string) $stmt->fetchColumn(), true);
    if (!is_array($meta)) {
        $meta = [];
    }
    $meta['retry_lock'] = 0;
    $meta['last_attempt_at'] = time();
    $meta['retry_count'] = (int) ($meta['retry_count'] ?? 0) + 1;
    if ($ok) {
        $meta['resent_at'] = time();
    }
    foreach ($extra as $key => $value) {
        $meta[$key] = $value;
    }
    br_write_whatsapp_delivery_state($conn, $logId, $ok ? 'sent' : 'failed', $ok ? null : $error, $meta);
}

/**
 * Format task text into WhatsApp bullet lines (truncated).
 */
function br_format_whatsapp_task_block($text, $limit = 400): string {
    $text = trim((string)$text);
    if ($text === '') {
        return '';
    }
    $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $text) ?: []), function ($line) {
        return $line !== '';
    }));
    if (empty($lines)) {
        return '';
    }
    $out = '';
    foreach ($lines as $line) {
        $clean = ltrim($line, "•\t -");
        $out .= '• ' . $clean . "\n";
    }
    $out = rtrim($out);
    if (strlen($out) > $limit) {
        $out = substr($out, 0, $limit - 3) . '...';
    }
    return $out;
}

/**
 * Format work update data into WhatsApp-friendly message
 *
 * @param string $userName User's name
 * @param string $userEmail User's email
 * @param array $submissionData Submission data
 * @return string Formatted WhatsApp message
 */
function formatWorkUpdateForWhatsApp($userName, $userEmail, $submissionData) {
    require_once __DIR__ . '/attendance_messages.php';

    $date = $submissionData['submission_date'] ?? date('Y-m-d');
    $dateLabel = date('D, M j, Y', strtotime($date));

    $checkInTime = $submissionData['check_in_time'] ?? null;
    $startTime = $submissionData['start_time'] ?? null;
    $checkOutTime = $submissionData['check_out_time'] ?? date('Y-m-d H:i:s');

    $checkInLabel = '—';
    if (!empty($checkInTime)) {
        $checkInLabel = br_format_whatsapp_time($checkInTime);
    } elseif (!empty($startTime)) {
        $ts = strtotime((string)$startTime);
        if ($ts === false && preg_match('/^\d{1,2}:\d{2}/', (string)$startTime)) {
            $ts = strtotime($date . ' ' . $startTime);
        }
        $checkInLabel = $ts ? date('h:i A', $ts) : '—';
    }

    $checkOutLabel = br_format_whatsapp_time($checkOutTime);
    $hoursRaw = (float)($submissionData['hours_today'] ?? 0);
    $otRaw = (float)($submissionData['overtime_hours'] ?? 0);
    $regularRaw = max(0, min($hoursRaw, 8));
    $hoursLabel = br_format_whatsapp_hours($hoursRaw);
    $otLabel = br_format_whatsapp_hours($otRaw);
    $regularLabel = br_format_whatsapp_hours($regularRaw);
    $breakMinutes = (int)($submissionData['total_break_minutes'] ?? 0);

    $plannedProjects = $submissionData['planned_projects'] ?? null;
    $plannedWork = trim((string)($submissionData['planned_work'] ?? ''));
    $plannedWorkStatus = $submissionData['planned_work_status'] ?? null;
    $plannedWorkNotes = trim((string)($submissionData['planned_work_notes'] ?? ''));

    $completedTasks = trim((string)($submissionData['completed_tasks'] ?? ''));
    $pendingTasks = trim((string)($submissionData['pending_tasks'] ?? ''));
    $ongoingTasks = trim((string)($submissionData['ongoing_tasks'] ?? ''));
    $upcomingTasks = trim((string)($submissionData['notes'] ?? ''));

    $countItems = static function ($txt) {
        if ($txt === '') {
            return 0;
        }
        $lines = array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $txt) ?: []), function ($x) {
            return $x !== '';
        });
        return count($lines);
    };

    $completedCount = $countItems($completedTasks);
    $pendingCount = $countItems($pendingTasks);
    $ongoingCount = $countItems($ongoingTasks);
    $upcomingCount = $countItems($upcomingTasks);

    $isUpdate = !empty($submissionData['is_update']);
    $actionText = $isUpdate ? 'Revised checkout' : 'Checked out';

    $attendanceMeta = [
        'work_mode' => $submissionData['work_mode'] ?? null,
        'is_late' => !empty($submissionData['is_late']),
        'is_sunday' => !empty($submissionData['is_sunday']),
        'late_count' => $submissionData['late_count'] ?? null,
        'late_limit' => $submissionData['late_limit'] ?? null,
        'check_in_distance_m' => $submissionData['check_in_distance_m'] ?? null,
        'office_label' => $submissionData['office_label'] ?? null,
    ];

    $message = "🧾 *DAILY CHECKOUT*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "*" . $userName . "* · " . $actionText . "\n";
    if (!empty($userEmail)) {
        $message .= "📧 " . $userEmail . "\n";
    }

    $message .= "\n📅 *Work day* — " . $dateLabel . "\n";
    $message .= "🕘 Check-in: *" . $checkInLabel . "*\n";
    $message .= "🕕 Check-out: *" . $checkOutLabel . "*\n";
    $message .= "⏱ Hours logged: *" . $hoursLabel . "*\n";

    $metaBlock = br_attendance_whatsapp_meta_block($attendanceMeta);
    if ($metaBlock !== '') {
        $message .= $metaBlock . "\n";
    }

    if ($otRaw > 0) {
        $message .= "📊 Regular: *" . $regularLabel . "*\n";
        $message .= "⚡ Overtime: *" . $otLabel . "*\n";
    }

    if ($breakMinutes > 0) {
        $message .= "☕ Breaks: *" . $breakMinutes . " min*\n";
    }

    $requestedExtra = (float)($submissionData['requested_extra_hours'] ?? 0);
    if ($requestedExtra > 0) {
        $message .= "📝 OT approval requested: *" . br_format_whatsapp_hours($requestedExtra) . "*\n";
        $reason = trim((string)($submissionData['approval_reason'] ?? ''));
        if ($reason !== '') {
            $preview = strlen($reason) > 200 ? substr($reason, 0, 197) . '...' : $reason;
            $message .= "_Reason:_ " . $preview . "\n";
        }
    }

    $projectNames = [];
    if (!empty($plannedProjects) && is_array($plannedProjects)) {
        if (isset($submissionData['_db_conn']) && $submissionData['_db_conn']) {
            try {
                $conn = $submissionData['_db_conn'];
                $ids = array_values(array_filter(array_map(function ($p) {
                    return is_array($p) ? ($p['id'] ?? null) : $p;
                }, $plannedProjects)));
                if (!empty($ids)) {
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $projectStmt = $conn->prepare("SELECT id, name FROM projects WHERE id IN ($placeholders)");
                    $projectStmt->execute($ids);
                    $projectRows = $projectStmt->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($projectRows as $row) {
                        $projectNames[] = $row['name'];
                    }
                }
            } catch (Exception $e) {
                error_log('⚠️ Could not fetch project names: ' . $e->getMessage());
            }
        }
        if (empty($projectNames)) {
            $projectNames = br_normalize_planned_project_names($plannedProjects);
        }
    }

    if (!empty($projectNames) || $plannedWork !== '' || $plannedWorkNotes !== '' || (!empty($plannedWorkStatus) && $plannedWorkStatus !== 'not_started')) {
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "📂 *Plan & Projects*\n";
        if (!empty($projectNames)) {
            foreach ($projectNames as $name) {
                $message .= '• ' . $name . "\n";
            }
        }
        if ($plannedWork !== '') {
            $preview = strlen($plannedWork) > 300 ? substr($plannedWork, 0, 297) . '...' : $plannedWork;
            $message .= "\n*Work focus*\n" . $preview . "\n";
        }
        if (!empty($plannedWorkStatus) && $plannedWorkStatus !== 'not_started') {
            $statusLabels = [
                'not_started' => 'Not Started',
                'in_progress' => 'In Progress',
                'completed' => 'Completed',
                'on_hold' => 'On Hold',
                'blocked' => 'Blocked',
                'cancelled' => 'Cancelled',
            ];
            $statusLabel = $statusLabels[$plannedWorkStatus] ?? ucfirst(str_replace('_', ' ', (string)$plannedWorkStatus));
            $message .= "\n📊 Plan status: *" . $statusLabel . "*\n";
        }
        if ($plannedWorkNotes !== '') {
            $notesPreview = strlen($plannedWorkNotes) > 300 ? substr($plannedWorkNotes, 0, 297) . '...' : $plannedWorkNotes;
            $message .= "\n*Notes*\n" . $notesPreview . "\n";
        }
    }

    // Optional project progress updates from checkout
    $projectUpdates = $submissionData['project_updates'] ?? null;
    if (is_string($projectUpdates)) {
        $decoded = json_decode($projectUpdates, true);
        $projectUpdates = is_array($decoded) ? $decoded : null;
    }
    if (is_array($projectUpdates) && !empty($projectUpdates)) {
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "📈 *Project progress*\n";
        $shown = 0;
        foreach ($projectUpdates as $upd) {
            if (!is_array($upd) || $shown >= 8) {
                break;
            }
            $pname = trim((string)($upd['project_name'] ?? $upd['name'] ?? $upd['project_id'] ?? 'Project'));
            $status = trim((string)($upd['status'] ?? ''));
            $progress = isset($upd['progress_percentage']) ? (int)$upd['progress_percentage'] : null;
            $projectHours = isset($upd['hours']) ? (float)$upd['hours'] : null;
            $line = '• ' . $pname;
            if ($status !== '') {
                $line .= ' · ' . str_replace('_', ' ', $status);
            }
            if ($progress !== null) {
                $line .= ' · ' . $progress . '%';
            }
            if ($projectHours !== null && $projectHours > 0) {
                $line .= ' · ' . br_format_whatsapp_hours($projectHours) . 'h';
            }
            $message .= $line . "\n";
            $shown++;
        }
    }

    if ($completedCount + $pendingCount + $ongoingCount + $upcomingCount > 0) {
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "✅ *Tasks*\n";

        if ($completedCount > 0) {
            $message .= "\n*Completed (" . $completedCount . ")*\n";
            $message .= br_format_whatsapp_task_block($completedTasks) . "\n";
        }
        if ($pendingCount > 0) {
            $message .= "\n*Pending (" . $pendingCount . ")*\n";
            $message .= br_format_whatsapp_task_block($pendingTasks) . "\n";
        }
        if ($ongoingCount > 0) {
            $message .= "\n*Ongoing (" . $ongoingCount . ")*\n";
            $message .= br_format_whatsapp_task_block($ongoingTasks) . "\n";
        }
        if ($upcomingCount > 0) {
            $message .= "\n*Upcoming (" . $upcomingCount . ")*\n";
            $message .= br_format_whatsapp_task_block($upcomingTasks) . "\n";
        }
    }

    $totalDays = (int)($submissionData['total_working_days'] ?? 0);
    $totalHours = (float)($submissionData['total_hours_cumulative'] ?? 0);
    if ($totalDays > 0 || $totalHours > 0) {
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "📈 *Month totals*\n";
        if ($totalDays > 0) {
            $message .= "Working days: *" . $totalDays . "*\n";
        }
        if ($totalHours > 0) {
            $message .= "Hours completed: *" . br_format_whatsapp_hours($totalHours) . "*\n";
        }
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "_Logged " . date('M j, Y · h:i A') . " IST_\n";
    $message .= "🐞 _BugRicer · Attendance_";

    return $message;
}

/**
 * Send daily work update WhatsApp notification to admins
 *
 * @param string $userName User's name
 * @param string $userEmail User's email
 * @param array $submissionData Submission data
 * @return array Results for each phone number
 */
function sendDailyWorkUpdateWhatsAppToAdmins($userName, $userEmail, $submissionData) {
    try {
        error_log("📱 sendDailyWorkUpdateWhatsAppToAdmins called");
        error_log("📱 User: $userName ($userEmail)");

        // Format the message
        $message = formatWorkUpdateForWhatsApp($userName, $userEmail, $submissionData);

        error_log("📱 Formatted WhatsApp message length: " . strlen($message) . " characters");
        error_log("📱 WhatsApp message preview: " . substr($message, 0, 200) . "...");

        // Split phone numbers and send individually
        $phoneNumbers = explode(',', WHATSAPP_ADMIN_NUMBERS);
        $results = [];

        foreach ($phoneNumbers as $phoneNumber) {
            $phoneNumber = trim($phoneNumber);
            if (empty($phoneNumber)) {
                error_log("⚠️ Skipping empty phone number");
                continue;
            }

            error_log("📱 Processing phone number: '$phoneNumber'");

            $result = sendWhatsAppMessage($phoneNumber, $message);
            $results[$phoneNumber] = $result;

            if ($result) {
                error_log("✅ Successfully sent daily work update WhatsApp to: $phoneNumber");
            } else {
                error_log("❌ Failed to send daily work update WhatsApp to: $phoneNumber (tried multiple formats)");
            }

            // Add a small delay between messages to avoid rate limiting
            if (count($phoneNumbers) > 1) {
                usleep(500000); // 0.5 second delay
            }
        }

        // Return true if at least one message was sent successfully
        $success = in_array(true, $results);

        if ($success) {
            error_log("✅ At least one WhatsApp message sent successfully to admins");
        } else {
            error_log("❌ Failed to send WhatsApp messages to all admin numbers");
        }

        return $success;

    } catch (Exception $e) {
        // Don't fail the submission if WhatsApp fails
        error_log("⚠️ Exception in sendDailyWorkUpdateWhatsAppToAdmins: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Get project developers for a project
 *
 * @param PDO $conn Database connection
 * @param string $projectId Project ID
 * @return array Array of developer user IDs
 */
function getProjectDevelopers($conn, $projectId) {
    if (empty($projectId)) {
        return [];
    }

    try {
        $query = "SELECT pm.user_id
                  FROM project_members pm
                  JOIN users u ON pm.user_id = u.id
                  WHERE pm.project_id = ? AND u.role = 'developer' AND u.account_active = 1";
        $stmt = $conn->prepare($query);
        $stmt->execute([$projectId]);
        $developers = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_map('strval', $developers); // Convert to strings
    } catch (Exception $e) {
        error_log("❌ Error getting project developers: " . $e->getMessage());
        return [];
    }
}

/**
 * Get all admin user IDs
 *
 * @param PDO $conn Database connection
 * @return array Array of admin user IDs
 */
function getAllAdmins($conn) {
    try {
        $query = "SELECT id FROM users WHERE role = 'admin' AND account_active = 1";
        $stmt = $conn->prepare($query);
        $stmt->execute();
        $admins = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return array_map('strval', $admins); // Convert to strings
    } catch (Exception $e) {
        error_log("❌ Error getting all admins: " . $e->getMessage());
        return [];
    }
}

/**
 * Get project name by ID
 *
 * @param PDO $conn Database connection
 * @param string $projectId Project ID
 * @return string|null Project name
 */
function getProjectName($conn, $projectId) {
    if (empty($projectId)) {
        return null;
    }

    try {
        $stmt = $conn->prepare("SELECT name FROM projects WHERE id = ? LIMIT 1");
        $stmt->execute([$projectId]);
        $project = $stmt->fetch(PDO::FETCH_ASSOC);
        return $project ? $project['name'] : null;
    } catch (Exception $e) {
        error_log("❌ Error getting project name: " . $e->getMessage());
        return null;
    }
}

/**
 * Get frontend base URL for generating shareable links
 *
 * @return string Frontend base URL
 */
function getFrontendBaseUrl() {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';

    // Determine if we're in development or production
    $isLocal = false;
    $localHosts = ['localhost', '127.0.0.1', '::1'];
    foreach ($localHosts as $localHost) {
        if (strpos($host, $localHost) !== false) {
            $isLocal = true;
            break;
        }
    }

    if ($isLocal) {
        // Development - use localhost
        return 'http://localhost:8080';
    } else {
        // Production - use the bug tracker domain
        return 'https://bugs.bugricer.com';
    }
}

/**
 * Get phone numbers for user IDs from database
 *
 * @param PDO $conn Database connection
 * @param array $userIds Array of user IDs
 * @return array Associative array of userId => phone (only users with phones)
 */
function getUserPhoneNumbers($conn, $userIds) {
    if (empty($userIds)) {
        return [];
    }

    // Remove duplicates and empty values
    $userIds = array_values(array_unique(array_filter($userIds)));

    if (empty($userIds)) {
        return [];
    }

    try {
        // Create placeholders for IN clause
        $placeholders = str_repeat('?,', count($userIds) - 1) . '?';
        $stmt = $conn->prepare("SELECT id, phone FROM users WHERE id IN ($placeholders) AND account_active = 1 AND phone IS NOT NULL AND phone != ''");
        $stmt->execute($userIds);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($row['phone'])) {
                $result[$row['id']] = $row['phone'];
            }
        }

        error_log("📱 Retrieved " . count($result) . " phone numbers for " . count($userIds) . " users");
        return $result;
    } catch (Exception $e) {
        error_log("❌ Error getting user phone numbers: " . $e->getMessage());
        return [];
    }
}

/**
 * Get user phone numbers and roles from database
 *
 * @param PDO $conn Database connection
 * @param array $userIds Array of user IDs
 * @return array Associative array of userId => ['phone' => string, 'role' => string] (only users with phones)
 */
function getUserPhoneNumbersWithRoles($conn, $userIds) {
    if (empty($userIds)) {
        return [];
    }

    // Remove duplicates and empty values
    $userIds = array_values(array_unique(array_filter($userIds)));

    if (empty($userIds)) {
        return [];
    }

    try {
        // Create placeholders for IN clause
        $placeholders = str_repeat('?,', count($userIds) - 1) . '?';
        $stmt = $conn->prepare("SELECT id, phone, role FROM users WHERE id IN ($placeholders) AND account_active = 1 AND phone IS NOT NULL AND phone != ''");
        $stmt->execute($userIds);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($row['phone'])) {
                $result[$row['id']] = [
                    'phone' => $row['phone'],
                    'role' => $row['role'] ?? 'user'
                ];
            }
        }

        error_log("📱 Retrieved " . count($result) . " users with phone numbers and roles for " . count($userIds) . " users");
        return $result;
    } catch (Exception $e) {
        error_log("❌ Error getting user phone numbers with roles: " . $e->getMessage());
        return [];
    }
}

/**
 * Generate role-based task URL
 *
 * @param string $role User role (admin, developer, tester, user)
 * @param int|string $taskId Task ID
 * @return string Role-based task URL
 */
function generateRoleBasedTaskUrl($role, $taskId) {
    $baseUrl = getFrontendBaseUrl();

    // Normalize role to lowercase
    $role = strtolower($role ?? 'user');

    // Map roles to URL paths
    $rolePath = 'user'; // Default fallback
    if (in_array($role, ['admin', 'developer', 'tester', 'user', 'creator'])) {
        $rolePath = $role;
    }

    return $baseUrl . "/" . $rolePath . "/my-tasks?tab=shared-tasks&task=" . $taskId;
}

/**
 * Generate role-based bug URL
 *
 * @param string $role User role (admin, developer, tester, user)
 * @param int|string $bugId Bug ID
 * @return string Role-based bug URL
 */
function generateRoleBasedBugUrl($role, $bugId) {
    $baseUrl = getFrontendBaseUrl();

    // Normalize role to lowercase
    $role = strtolower($role ?? 'user');

    // Map roles to URL paths
    $rolePath = 'user'; // Default fallback
    if (in_array($role, ['admin', 'developer', 'tester', 'user', 'creator'])) {
        $rolePath = $role;
    }

    return $baseUrl . "/" . $rolePath . "/bugs/" . $bugId;
}

/**
 * Format new bug reported message for WhatsApp (for admins / broadcast)
 */
function formatNewBugReportedForWhatsApp($bugTitle, $priority, $projectName = null, $reportedByName = null, $bugLink = null, $description = null, $expectedResult = null, $actualResult = null, $bugLevel = null, $alreadyRaised = null) {
    $message = "🐛 *New Bug Reported*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "📌 *Title:* " . $bugTitle . "\n";
    $message .= "🎯 *Priority:* " . ucfirst(strtolower($priority ?: 'Medium')) . "\n";
    if ($projectName) $message .= "📁 *Project:* " . $projectName . "\n";
    if ($reportedByName) $message .= "👤 *Reported by:* " . $reportedByName . "\n";
    require_once __DIR__ . '/bug_meta.php';
    $message = appendBugMetaToWhatsAppMessage($message, $bugLevel, $alreadyRaised);
    if ($description && trim($description)) {
        $descText = strlen($description) > 300 ? substr(trim($description), 0, 297) . '...' : trim($description);
        $message .= "\n📝 *Description:*\n" . $descText . "\n";
    }
    if ($expectedResult && trim($expectedResult)) {
        $expText = strlen($expectedResult) > 300 ? substr(trim($expectedResult), 0, 297) . '...' : trim($expectedResult);
        $message .= "\n✅ *Expected Result:*\n" . $expText . "\n";
    }
    if ($actualResult && trim($actualResult)) {
        $actText = strlen($actualResult) > 300 ? substr(trim($actualResult), 0, 297) . '...' : trim($actualResult);
        $message .= "\n❌ *Actual Result:*\n" . $actText . "\n";
    }
    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    if ($bugLink) $message .= "🔗 View Bug:\n" . $bugLink . "\n";
    $message .= "\n🐞 _BugRicer Automated Notification_";
    return $message;
}

/**
 * Format bug assignment message for WhatsApp
 *
 * @param string $bugTitle Bug title
 * @param string $priority Bug priority
 * @param string|null $projectName Project name (optional)
 * @param string|null $assignedByName Name of person who assigned
 * @param string|null $bugLink Link to bug
 * @param string|null $description Bug description (optional)
 * @param string|null $expectedResult Expected result (optional)
 * @param string|null $actualResult Actual result (optional)
 * @return string Formatted WhatsApp message
 */
function formatBugAssignmentForWhatsApp($bugTitle, $priority, $projectName = null, $assignedByName = null, $bugLink = null, $description = null, $expectedResult = null, $actualResult = null, $bugLevel = null, $alreadyRaised = null) {
    $message = "🐛 *New Bug Assigned to You*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "📌 *Title:* " . $bugTitle . "\n";
    $message .= "🎯 *Priority:* " . ucfirst(strtolower($priority ?: 'Medium')) . "\n";

    if ($projectName) {
        $message .= "📁 *Project:* " . $projectName . "\n";
    }

    if ($assignedByName) {
        $message .= "👤 *Assigned by:* " . $assignedByName . "\n";
    }

    require_once __DIR__ . '/bug_meta.php';
    $message = appendBugMetaToWhatsAppMessage($message, $bugLevel, $alreadyRaised);

    // Add description if provided
    if ($description && !empty(trim($description))) {
        $message .= "\n📝 *Description:*\n";
        // Truncate if too long (WhatsApp has limits)
        $descText = trim($description);
        if (strlen($descText) > 300) {
            $descText = substr($descText, 0, 297) . '...';
        }
        $message .= $descText . "\n";
    }

    // Add expected result if provided
    if ($expectedResult && !empty(trim($expectedResult))) {
        $message .= "\n✅ *Expected Result:*\n";
        $expText = trim($expectedResult);
        if (strlen($expText) > 300) {
            $expText = substr($expText, 0, 297) . '...';
        }
        $message .= $expText . "\n";
    }

    // Add actual result if provided
    if ($actualResult && !empty(trim($actualResult))) {
        $message .= "\n❌ *Actual Result:*\n";
        $actText = trim($actualResult);
        if (strlen($actText) > 300) {
            $actText = substr($actText, 0, 297) . '...';
        }
        $message .= $actText . "\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($bugLink) {
        $message .= "🔗 View Bug:\n" . $bugLink . "\n";
    }

    $message .= "\n🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Format shared task assignment message for WhatsApp
 *
 * @param string $taskTitle Task title
 * @param string $priority Task priority
 * @param string $dueDate Due date (optional)
 * @param string $assignedByName Name of person who assigned
 * @param string $taskLink Link to task
 * @return string Formatted WhatsApp message
 */
function formatTaskAssignmentForWhatsApp($taskTitle, $priority, $dueDate = null, $assignedByName = null, $taskLink = null) {
    $message = "📋 *New Task Assigned to You*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "📌 *Title:* " . $taskTitle . "\n";
    $message .= "🎯 *Priority:* " . ucfirst(strtolower($priority ?: 'Medium')) . "\n";

    if ($dueDate) {
        $formattedDate = date('d/m/Y', strtotime($dueDate));
        $message .= "📅 *Due Date:* " . $formattedDate . "\n";
    } else {
        $message .= "📅 *Due Date:* Not set\n";
    }

    if ($assignedByName) {
        $message .= "👤 *Assigned by:* " . $assignedByName . "\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($taskLink) {
        $message .= "🔗 View Task:\n" . $taskLink . "\n";
    }

    $message .= "\n🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Send bug assignment WhatsApp notification to assigned users
 *
 * @param PDO $conn Database connection
 * @param array $assignedUserIds Array of user IDs assigned to the bug
 * @param string $bugId Bug ID
 * @param string $bugTitle Bug title
 * @param string $priority Bug priority
 * @param string|null $projectName Project name
 * @param string|null $assignedById User ID who assigned the bug
 * @param string|null $description Bug description (optional)
 * @param string|null $expectedResult Expected result (optional)
 * @param string|null $actualResult Actual result (optional)
 * @return array<int, string> Canonical phone numbers that Notify accepted (for dedupe)
 */
function sendBugAssignmentWhatsApp($conn, $assignedUserIds, $bugId, $bugTitle, $priority = 'medium', $projectName = null, $assignedById = null, $description = null, $expectedResult = null, $actualResult = null, $bugLevel = null, $alreadyRaised = null) {
    $acceptedPhones = [];
    try {
        error_log("📱 sendBugAssignmentWhatsApp called for bug: $bugId");

        if (empty($assignedUserIds)) {
            error_log("⚠️ No assigned users provided, skipping WhatsApp notification");
            return [];
        }

        // Get phone numbers and roles for assigned users
        $usersWithPhones = getUserPhoneNumbersWithRoles($conn, $assignedUserIds);

        if (empty($usersWithPhones)) {
            error_log("⚠️ No phone numbers found for assigned users");
            return [];
        }

        // Get assigner name if provided
        $assignedByName = null;
        if ($assignedById) {
            try {
                $stmt = $conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$assignedById]);
                $assigner = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($assigner) {
                    $assignedByName = $assigner['username'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not get assigner name: " . $e->getMessage());
            }
        }

        error_log("📱 Formatted bug assignment WhatsApp message for " . count($usersWithPhones) . " users");

        foreach ($usersWithPhones as $userId => $userData) {
            $phoneNumber = trim($userData['phone']);
            $userRole = $userData['role'] ?? 'user';

            if (empty($phoneNumber)) {
                continue;
            }

            $canonical = br_whatsapp_canonical_number($phoneNumber);
            if ($canonical !== null && isset($acceptedPhones[$canonical])) {
                continue;
            }

            // Generate role-based bug URL for this user
            $bugLink = generateRoleBasedBugUrl($userRole, $bugId);

            // Format personalized message with role-based URL and bug details
            $message = formatBugAssignmentForWhatsApp($bugTitle, $priority, $projectName, $assignedByName, $bugLink, $description, $expectedResult, $actualResult, $bugLevel, $alreadyRaised);

            error_log("📱 Sending bug assignment WhatsApp to user $userId (role: $userRole): $phoneNumber");
            error_log("📱 Role-based URL: $bugLink");

            $result = sendWhatsAppMessage($phoneNumber, $message);

            if ($result) {
                error_log("✅ Successfully sent bug assignment WhatsApp to user $userId");
                if ($canonical !== null) {
                    $acceptedPhones[$canonical] = $canonical;
                }
            } else {
                error_log("❌ Failed to send bug assignment WhatsApp to user $userId");
            }
        }

        return array_values($acceptedPhones);

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendBugAssignmentWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return array_values($acceptedPhones);
    }
}

/**
 * Send new bug notification to configured admin numbers via BugRicer Notify API
 * Ensures admins always receive WhatsApp notifications even if not in project
 *
 * @param string $bugId Bug ID
 * @param string $bugTitle Bug title
 * @param string $priority Bug priority
 * @param string|null $projectName Project name
 * @param string|null $reportedByName Reporter name
 * @param string|null $description Bug description
 * @param string|null $expectedResult Expected result
 * @param string|null $actualResult Actual result
 * @param array<int, string> $skipPhones Canonical numbers already notified (assignment path)
 * @return bool True if at least one message sent
 */
function sendNewBugToAdminNumbers($bugId, $bugTitle, $priority = 'medium', $projectName = null, $reportedByName = null, $description = null, $expectedResult = null, $actualResult = null, $bugLevel = null, $alreadyRaised = null, $skipPhones = []) {
    $adminNumbers = preg_split('/[\s,;]+/', (string) WHATSAPP_ADMIN_NUMBERS) ?: [];
    $adminNumbers = array_values(array_filter(array_map('trim', $adminNumbers)));
    if (empty($adminNumbers)) {
        error_log("📱 sendNewBugToAdminNumbers: No admin numbers configured");
        return false;
    }
    $skipSet = [];
    foreach ((array) $skipPhones as $p) {
        $c = br_whatsapp_canonical_number($p);
        if ($c !== null) {
            $skipSet[$c] = true;
        }
    }
    $bugLink = getFrontendBaseUrl() . '/bugs/' . $bugId;
    $message = formatNewBugReportedForWhatsApp(
        $bugTitle,
        $priority,
        $projectName,
        $reportedByName ?: 'BugRicer',
        $bugLink,
        $description,
        $expectedResult,
        $actualResult,
        $bugLevel,
        $alreadyRaised
    );
    $sent = 0;
    $attempted = 0;
    foreach ($adminNumbers as $phone) {
        if ($phone === '') {
            continue;
        }
        $canonical = br_whatsapp_canonical_number($phone);
        if ($canonical !== null && isset($skipSet[$canonical])) {
            error_log("📱 sendNewBugToAdminNumbers: skip duplicate $canonical");
            continue;
        }
        $attempted++;
        $result = sendWhatsAppMessage($phone, $message);
        if ($result) {
            $sent++;
            if ($canonical !== null) {
                $skipSet[$canonical] = true;
            }
        }
    }
    error_log("📱 sendNewBugToAdminNumbers: Sent to $sent/$attempted admin numbers");
    return $sent > 0;
}

/**
 * Send shared task assignment WhatsApp notification to assigned users
 *
 * @param PDO $conn Database connection
 * @param array $assignedUserIds Array of user IDs assigned to the task
 * @param int|string $taskId Task ID
 * @param string $taskTitle Task title
 * @param string $priority Task priority
 * @param string|null $dueDate Due date
 * @param string|null $assignedById User ID who assigned/created the task
 * @return bool Success status (true if at least one message sent)
 */
function sendTaskAssignmentWhatsApp($conn, $assignedUserIds, $taskId, $taskTitle, $priority = 'medium', $dueDate = null, $assignedById = null) {
    try {
        error_log("📱 sendTaskAssignmentWhatsApp called for task: $taskId");

        if (empty($assignedUserIds)) {
            error_log("⚠️ No assigned users provided, skipping WhatsApp notification");
            return false;
        }

        // Get phone numbers and roles for assigned users
        $usersWithPhones = getUserPhoneNumbersWithRoles($conn, $assignedUserIds);

        if (empty($usersWithPhones)) {
            error_log("⚠️ No phone numbers found for assigned users");
            return false;
        }

        // Get assigner name if provided
        $assignedByName = null;
        if ($assignedById) {
            try {
                $stmt = $conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$assignedById]);
                $assigner = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($assigner) {
                    $assignedByName = $assigner['username'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not get assigner name: " . $e->getMessage());
            }
        }

        error_log("📱 Formatted task assignment WhatsApp message for " . count($usersWithPhones) . " users");

        // Send to each assigned user with personalized role-based URL
        $results = [];
        foreach ($usersWithPhones as $userId => $userData) {
            $phoneNumber = trim($userData['phone']);
            $userRole = $userData['role'] ?? 'user';

            if (empty($phoneNumber)) {
                continue;
            }

            // Generate role-based task URL for this user
            $taskLink = generateRoleBasedTaskUrl($userRole, $taskId);

            // Format personalized message with role-based URL
            $message = formatTaskAssignmentForWhatsApp($taskTitle, $priority, $dueDate, $assignedByName, $taskLink);

            error_log("📱 Sending task assignment WhatsApp to user $userId (role: $userRole): $phoneNumber");
            error_log("📱 Role-based URL: $taskLink");

            $result = sendWhatsAppMessage($phoneNumber, $message);
            $results[$userId] = $result;

            if ($result) {
                error_log("✅ Successfully sent task assignment WhatsApp to user $userId");
            } else {
                error_log("❌ Failed to send task assignment WhatsApp to user $userId");
            }

            // Add delay between messages
            if (count($usersWithPhones) > 1) {
                usleep(500000); // 0.5 second delay
            }
        }

        // Return true if at least one message was sent successfully
        $success = in_array(true, $results);
        return $success;

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendTaskAssignmentWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Generate role-based update URL
 *
 * @param string $role User role (admin, developer, tester, user)
 * @param int|string $updateId Update ID
 * @return string Role-based update URL
 */
function generateRoleBasedUpdateUrl($role, $updateId) {
    $baseUrl = getFrontendBaseUrl();

    // Normalize role to lowercase
    $role = strtolower($role ?? 'user');

    // Map roles to URL paths
    $rolePath = 'user'; // Default fallback
    if (in_array($role, ['admin', 'developer', 'tester', 'user', 'creator'])) {
        $rolePath = $role;
    }

    return $baseUrl . "/" . $rolePath . "/updates/" . $updateId;
}

/**
 * Format update notification message for WhatsApp
 *
 * @param string $updateTitle Update title
 * @param string $updateType Update type (feature/updation/maintenance)
 * @param string|null $projectName Project name (optional)
 * @param string|null $createdByName Name of person who created
 * @param string|null $updateLink Link to update
 * @return string Formatted WhatsApp message
 */
function formatUpdateForWhatsApp($updateTitle, $updateType, $projectName = null, $createdByName = null, $updateLink = null) {
    $message = "📢 *New Update Posted*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "📌 *Title:* " . $updateTitle . "\n";

    // Format update type with emoji
    $typeEmoji = "🏷️";
    $typeLabel = ucfirst(strtolower($updateType ?: 'Update'));
    $message .= $typeEmoji . " *Type:* " . $typeLabel . "\n";

    if ($projectName) {
        $message .= "📁 *Project:* " . $projectName . "\n";
    }

    if ($createdByName) {
        $message .= "👤 *Created by:* " . $createdByName . "\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($updateLink) {
        $message .= "🔗 View Update:\n" . $updateLink . "\n";
    }

    $message .= "\n🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Send update creation WhatsApp notification to developers and admins
 *
 * @param PDO $conn Database connection
 * @param string $updateId Update ID
 * @param string $updateTitle Update title
 * @param string $updateType Update type
 * @param string $projectId Project ID
 * @param string|null $createdById User ID who created the update
 * @return bool Success status (true if at least one message sent)
 */
function sendUpdateCreationWhatsApp($conn, $updateId, $updateTitle, $updateType, $projectId, $createdById = null) {
    try {
        error_log("📱 sendUpdateCreationWhatsApp called for update: $updateId");

        // Get project developers and admins (same logic as NotificationManager)
        $developers = getProjectDevelopers($conn, $projectId);
        $admins = getAllAdmins($conn);

        // Combine and remove duplicates, exclude creator
        $userIds = array_unique(array_merge($developers, $admins));
        if ($createdById) {
            $userIds = array_filter($userIds, function($userId) use ($createdById) {
                return (string)$userId !== (string)$createdById;
            });
        }

        // Fallback to admins if no users
        if (empty($userIds)) {
            $allAdmins = getAllAdmins($conn);
            $userIds = array_filter($allAdmins, function($userId) use ($createdById) {
                return $createdById ? (string)$userId !== (string)$createdById : true;
            });
            if (empty($userIds) && $createdById) {
                $userIds = [$createdById]; // Notify creator as fallback
            }
        }

        if (empty($userIds)) {
            error_log("⚠️ No users to notify for update creation");
            return false;
        }

        // Get phone numbers and roles for users
        $usersWithPhones = getUserPhoneNumbersWithRoles($conn, array_values($userIds));

        if (empty($usersWithPhones)) {
            error_log("⚠️ No phone numbers found for users");
            return false;
        }

        // Get creator name if provided
        $createdByName = null;
        if ($createdById) {
            try {
                $stmt = $conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $stmt->execute([$createdById]);
                $creator = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($creator) {
                    $createdByName = $creator['username'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not get creator name: " . $e->getMessage());
            }
        }

        // Get project name
        $projectName = getProjectName($conn, $projectId);

        error_log("📱 Sending WhatsApp notifications for update creation to " . count($usersWithPhones) . " users");

        // Send to each user with personalized role-based URL
        $results = [];
        foreach ($usersWithPhones as $userId => $userData) {
            $phoneNumber = trim($userData['phone']);
            $userRole = $userData['role'] ?? 'user';

            if (empty($phoneNumber)) {
                continue;
            }

            // Generate role-based update URL for this user
            $updateLink = generateRoleBasedUpdateUrl($userRole, $updateId);

            // Format personalized message with role-based URL
            $message = formatUpdateForWhatsApp($updateTitle, $updateType, $projectName, $createdByName, $updateLink);

            error_log("📱 Sending update creation WhatsApp to user $userId (role: $userRole): $phoneNumber");
            error_log("📱 Role-based URL: $updateLink");

            $result = sendWhatsAppMessage($phoneNumber, $message);
            $results[$userId] = $result;

            if ($result) {
                error_log("✅ Successfully sent update creation WhatsApp to user $userId");
            } else {
                error_log("❌ Failed to send update creation WhatsApp to user $userId");
            }

            // Add delay between messages
            if (count($usersWithPhones) > 1) {
                usleep(500000); // 0.5 second delay
            }
        }

        // Return true if at least one message was sent successfully
        $success = in_array(true, $results);
        return $success;

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendUpdateCreationWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Format welcome message for WhatsApp
 *
 * @param string $username User's username
 * @param string|null $loginLink Login link (optional)
 * @param string|null $email User's email (optional)
 * @param string|null $password User's password (optional, for new accounts)
 * @param string|null $role User's role (optional)
 * @return string Formatted WhatsApp message
 */
function formatWelcomeForWhatsApp($username, $loginLink = null, $email = null, $password = null, $role = null, $testerType = null, ?bool $needsOnboarding = null) {
    require_once __DIR__ . '/user_onboarding.php';
    $needsOnboarding = $needsOnboarding ?? br_role_requires_onboarding($role, null, $testerType);

    $message = "🎉 *Welcome to BugRicer!*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "👋 Hello *$username*,\n\n";
    $message .= "Welcome to BugRicer! Your account has been created.\n\n";

    if ($needsOnboarding) {
        $message .= "Tap the secure link below to sign in instantly (no password typing). Then complete the mandatory onboarding wizard.\n\n";
    } else {
        $message .= "Tap the secure link below to sign in instantly (no password typing). You can change your password later from Profile.\n\n";
    }

    // Add login credentials if provided
    if ($email || $password || $role) {
        $message .= "━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "🔑 *Login Details:*\n\n";

        if ($email) {
            $message .= "📧 *Email:* $email\n";
        }

        if ($password) {
            $pwdLabel = $needsOnboarding ? 'Temporary password' : 'Password';
            $message .= "🔒 *$pwdLabel:* $password\n";
            if ($needsOnboarding) {
                $message .= "_(Set your own password during onboarding)_\n";
            }
        }

        if ($role) {
            $message .= "👤 *Role:* " . ucfirst($role) . "\n";
        }

        $message .= "\n";
    }

    $message .= "━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "🎯 *What's Next?*\n\n";
    if ($needsOnboarding) {
        $message .= "1️⃣ Login and complete workspace onboarding\n";
        $message .= "2️⃣ Accept Terms & Privacy Policy\n";
        $message .= "3️⃣ Start reporting bugs and collaborating\n\n";
    } else {
        $message .= "1️⃣ Login with the credentials above\n";
        $message .= "2️⃣ Open your role dashboard\n";
        $message .= "3️⃣ Start collaborating with the team\n\n";
    }
    if ($loginLink) {
        $message .= "━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "🔗 *One-click sign-in:*\n";
        $message .= "$loginLink\n\n";
        if ($needsOnboarding) {
            $message .= "💡 *Note:* This link signs you in automatically, then opens onboarding.\n";
        } else {
            $message .= "💡 *Note:* This link signs you in automatically. Password above is a backup.\n";
        }
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "💬 If you have any questions or need assistance, please don't hesitate to contact our support team.\n\n";
    $message .= "Best regards,\n";
    $message .= "The BugRicer Team\n\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Send welcome WhatsApp notification to new user
 *
 * @param string $phoneNumber User's phone number
 * @param string $username User's username
 * @param string|null $loginLink Login link (optional)
 * @param string|null $email User's email (optional)
 * @param string|null $password User's password (optional, for new accounts)
 * @param string|null $role User's role (optional)
 * @return bool Success status
 */
function sendWelcomeWhatsApp($phoneNumber, $username, $loginLink = null, $email = null, $password = null, $role = null, $testerType = null, ?bool $needsOnboarding = null) {
    try {
        error_log("📱 sendWelcomeWhatsApp called for user: $username ($phoneNumber)");

        if (empty(trim($phoneNumber))) {
            error_log("⚠️ No phone number provided for welcome WhatsApp");
            return false;
        }

        // Format welcome message
        $message = formatWelcomeForWhatsApp($username, $loginLink, $email, $password, $role, $testerType, $needsOnboarding);

        error_log("📱 Formatted welcome WhatsApp message length: " . strlen($message) . " characters");

        // Send WhatsApp message
        $result = sendWhatsAppMessage($phoneNumber, $message);

        if ($result) {
            error_log("✅ Successfully sent welcome WhatsApp to $username");
        } else {
            error_log("❌ Failed to send welcome WhatsApp to $username");
        }

        return $result;

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendWelcomeWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Generate role-based project URL
 *
 * @param string $role User role (admin, developer, tester, user)
 * @param int|string $projectId Project ID
 * @return string Role-based project URL
 */
function generateRoleBasedProjectUrl($role, $projectId) {
    $baseUrl = getFrontendBaseUrl();

    // Normalize role to lowercase
    $role = strtolower($role ?? 'user');

    // Map roles to URL paths
    $rolePath = 'user'; // Default fallback
    if (in_array($role, ['admin', 'developer', 'tester', 'user', 'creator'])) {
        $rolePath = $role;
    }

    return $baseUrl . "/" . $rolePath . "/projects/" . $projectId;
}

/**
 * Format project member added message for WhatsApp
 *
 * @param string $projectName Project name
 * @param string $projectRole Member's role in the project
 * @param string|null $addedByName Name of person who added them
 * @param string|null $projectLink Link to project
 * @return string Formatted WhatsApp message
 */
function formatProjectMemberAddedForWhatsApp($projectName, $projectRole, $addedByName = null, $projectLink = null) {
    $message = "🎉 *Added to Project!*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "Hello! Great news! You've been added to a project on BugRicer.\n\n";
    $message .= "🏢 *Project:* " . $projectName . "\n";
    $message .= "👤 *Your Role:* " . ucfirst(strtolower($projectRole ?: 'Member')) . "\n";

    if ($addedByName) {
        $message .= "✍️ *Added by:* " . $addedByName . "\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "🎯 *What You Can Do:*\n\n";
    $message .= "✅ View and manage project bugs\n";
    $message .= "📋 Access shared tasks and updates\n";
    $message .= "👥 Collaborate with team members\n";
    $message .= "📊 Track project progress\n";

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($projectLink) {
        $message .= "🔗 *View Project:*\n";
        $message .= "$projectLink\n\n";
    }

    $message .= "━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "💬 If you have any questions, please contact our support team.\n\n";
    $message .= "Best regards,\n";
    $message .= "The BugRicer Team\n\n";
    $message .= "🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Send project member added WhatsApp notification to the newly added member
 *
 * @param PDO $conn Database connection
 * @param string $userId User ID of the newly added member
 * @param string $projectId Project ID
 * @param string $projectRole Member's role in the project
 * @param string|null $addedById User ID who added the member
 * @return bool Success status
 */
function sendProjectMemberAddedWhatsApp($conn, $userId, $projectId, $projectRole, $addedById = null) {
    try {
        error_log("📱 sendProjectMemberAddedWhatsApp called for user: $userId, project: $projectId");

        // Get user details (phone and role) — skip deactivated accounts
        $userStmt = $conn->prepare("SELECT username, phone, role FROM users WHERE id = ? AND account_active = 1 LIMIT 1");
        $userStmt->execute([$userId]);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || empty($user['phone'])) {
            error_log("⚠️ User $userId is inactive or has no phone number for WhatsApp notification");
            return false;
        }

        $phoneNumber = trim($user['phone']);
        $userRole = $user['role'] ?? 'user';
        $username = $user['username'] ?? 'User';

        // Get project name
        $projectName = getProjectName($conn, $projectId);
        if (!$projectName) {
            error_log("⚠️ Could not get project name for project: $projectId");
            $projectName = 'Project';
        }

        // Get admin name who added the member
        $addedByName = null;
        if ($addedById) {
            try {
                $adminStmt = $conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $adminStmt->execute([$addedById]);
                $admin = $adminStmt->fetch(PDO::FETCH_ASSOC);
                if ($admin) {
                    $addedByName = $admin['username'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not get admin name: " . $e->getMessage());
            }
        }

        // Generate role-based project URL
        $projectLink = generateRoleBasedProjectUrl($userRole, $projectId);

        // Format message
        $message = formatProjectMemberAddedForWhatsApp($projectName, $projectRole, $addedByName, $projectLink);

        error_log("📱 Sending project member added WhatsApp to user $username (role: $userRole): $phoneNumber");
        error_log("📱 Role-based project URL: $projectLink");

        // Send WhatsApp message
        $result = sendWhatsAppMessage($phoneNumber, $message);

        if ($result) {
            error_log("✅ Successfully sent project member added WhatsApp to user $username");
        } else {
            error_log("❌ Failed to send project member added WhatsApp to user $username");
        }

        return $result;

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendProjectMemberAddedWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Format meeting invitation message for WhatsApp
 *
 * @param string $meetingTitle Meeting title
 * @param string $meetingCode Meeting code
 * @param string|null $meetingUri Meeting URI/link
 * @param string|null $creatorName Name of meeting creator
 * @param string|null $startTime Meeting start time (formatted)
 * @return string Formatted WhatsApp message
 */
function formatMeetingInvitationForWhatsApp($meetingTitle, $meetingCode, $meetingUri = null, $creatorName = null, $startTime = null) {
    $message = "📹 *Meeting Invitation*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "You've been invited to join a meeting on BugMeet!\n\n";
    $message .= "📌 *Meeting:* " . $meetingTitle . "\n";
    $message .= "🔢 *Code:* " . $meetingCode . "\n";

    if ($creatorName) {
        $message .= "👤 *Created by:* " . $creatorName . "\n";
    }

    if ($startTime) {
        $message .= "⏰ *Time:* " . $startTime . "\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($meetingUri) {
        $message .= "🔗 *Join Meeting:*\n";
        $message .= "$meetingUri\n\n";
    } else {
        $message .= "🔗 *Join Meeting:*\n";
        $message .= "https://meet.google.com/" . strtolower($meetingCode) . "\n\n";
    }

    $message .= "━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "💡 You can join using the link above or enter the meeting code manually.\n\n";
    $message .= "Best regards,\n";
    $message .= "The BugRicer Team\n\n";
    $message .= "🐞 _BugRicer Automated Notification_";

    return $message;
}

/**
 * Send meeting invitation WhatsApp notifications to participants
 *
 * @param PDO $conn Database connection
 * @param array $participantEmails Array of participant email addresses
 * @param string $meetingTitle Meeting title
 * @param string $meetingCode Meeting code
 * @param string|null $meetingUri Meeting URI/link
 * @param string|null $creatorId User ID of meeting creator
 * @param string|null $startTime Meeting start time (formatted)
 * @return array Array of results with email => success status
 */
function sendMeetingInvitationWhatsApp($conn, $participantEmails, $meetingTitle, $meetingCode, $meetingUri = null, $creatorId = null, $startTime = null) {
    try {
        error_log("📱 sendMeetingInvitationWhatsApp called for meeting: $meetingTitle");

        if (empty($participantEmails)) {
            error_log("⚠️ No participant emails provided, skipping WhatsApp notification");
            return [];
        }

        // Remove duplicates
        $participantEmails = array_values(array_unique(array_filter($participantEmails)));

        // Get creator name if provided
        $creatorName = null;
        if ($creatorId) {
            try {
                $creatorStmt = $conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $creatorStmt->execute([$creatorId]);
                $creator = $creatorStmt->fetch(PDO::FETCH_ASSOC);
                if ($creator) {
                    $creatorName = $creator['username'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not get creator name: " . $e->getMessage());
            }
        }

        // Get phone numbers for participant emails (active accounts only)
        $placeholders = str_repeat('?,', count($participantEmails) - 1) . '?';
        $phoneStmt = $conn->prepare("SELECT email, phone FROM users WHERE email IN ($placeholders) AND account_active = 1 AND phone IS NOT NULL AND phone != ''");
        $phoneStmt->execute($participantEmails);
        $usersWithPhones = $phoneStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($usersWithPhones)) {
            error_log("⚠️ No phone numbers found for participant emails");
            return [];
        }

        error_log("📱 Sending meeting invitation WhatsApp to " . count($usersWithPhones) . " participants");

        // Send to each participant
        $results = [];
        foreach ($usersWithPhones as $user) {
            $email = $user['email'];
            $phoneNumber = trim($user['phone']);

            if (empty($phoneNumber)) {
                continue;
            }

            // Format message
            $message = formatMeetingInvitationForWhatsApp($meetingTitle, $meetingCode, $meetingUri, $creatorName, $startTime);

            error_log("📱 Sending meeting invitation WhatsApp to: $email ($phoneNumber)");

            $result = sendWhatsAppMessage($phoneNumber, $message);
            $results[$email] = $result;

            if ($result) {
                error_log("✅ Successfully sent meeting invitation WhatsApp to: $email");
            } else {
                error_log("❌ Failed to send meeting invitation WhatsApp to: $email");
            }

            // Add delay between messages
            if (count($usersWithPhones) > 1) {
                usleep(500000); // 0.5 second delay
            }
        }

        return $results;

    } catch (Exception $e) {
        error_log("⚠️ Exception in sendMeetingInvitationWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return [];
    }
}

/**
 * Format a clock time for WhatsApp (h:i A), or em dash when missing.
 */
function br_format_whatsapp_time($value): string {
    if ($value === null) {
        return '—';
    }
    $raw = trim((string)$value);
    if ($raw === '' || $raw === '0000-00-00 00:00:00' || $raw === '0000-00-00') {
        return '—';
    }
    // JS ISO → parseable
    $raw = str_replace('T', ' ', $raw);
    $raw = preg_replace('/\.\d+Z?$/', '', $raw) ?? $raw;
    $raw = preg_replace('/Z$/', '', $raw) ?? $raw;
    $ts = strtotime($raw);
    if ($ts === false || $ts <= 0) {
        return '—';
    }
    return date('h:i A', $ts);
}

/**
 * Format decimal hours for WhatsApp (e.g. 8, 8.5).
 */
function br_format_whatsapp_hours($hours): string {
    $h = round((float)$hours, 2);
    if (abs($h - (int)$h) < 0.001) {
        return (string)(int)$h;
    }
    return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.');
}

/**
 * Normalize planned project names for WhatsApp bullets.
 *
 * @param mixed $plannedProjects
 * @return string[]
 */
function br_normalize_planned_project_names($plannedProjects): array {
    if (empty($plannedProjects)) {
        return [];
    }
    if (!is_array($plannedProjects)) {
        $name = trim((string)$plannedProjects);
        return $name !== '' ? [$name] : [];
    }

    $names = [];
    foreach ($plannedProjects as $project) {
        if (is_array($project)) {
            $name = trim((string)($project['name'] ?? $project['id'] ?? ''));
        } else {
            $name = trim((string)$project);
        }
        if ($name !== '') {
            $names[] = $name;
        }
    }
    return $names;
}

/**
 * Format check-in notification message for WhatsApp
 *
 * @param string $username User's username
 * @param string $checkInTime Check-in time (datetime format)
 * @param string $date Check-in date
 * @param array|null $plannedProjects Array of planned project names or IDs
 * @param string|null $plannedWork Planned work description
 * @param array|null $yesterdaySummary Optional yesterday attendance:
 *        date, check_in_time, check_out_time, hours_today, overtime_hours, has_record
 * @return string Formatted WhatsApp message
 */
function formatCheckInNotificationForWhatsApp(
    $username,
    $checkInTime,
    $date,
    $plannedProjects = null,
    $plannedWork = null,
    $yesterdaySummary = null,
    $attendanceMeta = null
) {
    require_once __DIR__ . '/attendance_messages.php';

    $todayLabel = date('D, M j, Y', strtotime($date));
    $checkInLabel = br_format_whatsapp_time($checkInTime);
    $projectNames = br_normalize_planned_project_names($plannedProjects);
    $meta = is_array($attendanceMeta) ? $attendanceMeta : [];

    $modeShort = br_attendance_work_mode_short($meta['work_mode'] ?? null);
    $isLate = !empty($meta['is_late']);
    $headline = $isLate ? 'LATE CHECK-IN' : 'CHECK-IN';

    $message = "✅ *" . $headline . "*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "*" . $username . "* started the work day.\n\n";

    $message .= "📅 *Today* — " . $todayLabel . "\n";
    $message .= "🕘 Check-in: *" . $checkInLabel . "*\n";

    $metaBlock = br_attendance_whatsapp_meta_block($meta);
    if ($metaBlock !== '') {
        $message .= $metaBlock . "\n";
    } elseif ($modeShort !== '—') {
        $message .= "📍 Location: *" . $modeShort . "*\n";
    }

    if (!empty($projectNames) || (!empty($plannedWork) && trim((string)$plannedWork) !== '')) {
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "📂 *Today's Plan*\n";

        if (!empty($projectNames)) {
            $message .= "*Projects*\n";
            foreach ($projectNames as $name) {
                $message .= "• " . $name . "\n";
            }
        }

        if (!empty($plannedWork) && trim((string)$plannedWork) !== '') {
            $workText = trim((string)$plannedWork);
            if (strlen($workText) > 500) {
                $workText = substr($workText, 0, 497) . '...';
            }
            if (!empty($projectNames)) {
                $message .= "\n";
            }
            $message .= "*Work focus*\n";
            $message .= $workText . "\n";
        }
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "📊 *Yesterday's Summary*";

    if (is_array($yesterdaySummary) && !empty($yesterdaySummary['has_record'])) {
        $yDate = $yesterdaySummary['date'] ?? null;
        $yDateLabel = $yDate ? date('D, M j, Y', strtotime((string)$yDate)) : 'Previous day';
        $yIn = br_format_whatsapp_time($yesterdaySummary['check_in_time'] ?? null);
        $yOut = br_format_whatsapp_time($yesterdaySummary['check_out_time'] ?? null);
        $yHours = br_format_whatsapp_hours($yesterdaySummary['hours_today'] ?? 0);
        $yOt = br_format_whatsapp_hours($yesterdaySummary['overtime_hours'] ?? 0);
        $yMode = br_attendance_work_mode_short($yesterdaySummary['work_mode'] ?? null);

        $message .= " — " . $yDateLabel . "\n";
        $message .= "🕘 In: *" . $yIn . "*\n";
        $message .= "🕕 Out: *" . $yOut . "*\n";
        if ($yMode !== '—') {
            $message .= "📍 Location: *" . $yMode . "*\n";
        }
        $message .= "⏱ Hours worked: *" . $yHours . "*\n";
        $message .= "⚡ Overtime: *" . $yOt . "*\n";
    } else {
        $message .= "\n";
        $message .= "_No attendance record for yesterday._\n";
    }

    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
    $message .= "🐞 _BugRicer · Attendance · Asia/Kolkata_";

    return $message;
}

/**
 * Send check-in notification WhatsApp to admin
 *
 * @param string $adminPhone Admin phone number
 * @param string $username User's username
 * @param string $checkInTime Check-in time (datetime format)
 * @param string $date Check-in date
 * @param array|null $plannedProjects Array of planned project names or IDs
 * @param string|null $plannedWork Planned work description
 * @param array|null $yesterdaySummary Optional yesterday attendance summary
 * @return bool Success status
 */
function sendCheckInNotificationWhatsApp(
    $adminPhone,
    $username,
    $checkInTime,
    $date,
    $plannedProjects = null,
    $plannedWork = null,
    $yesterdaySummary = null,
    $attendanceMeta = null
) {
    try {
        error_log("📱 sendCheckInNotificationWhatsApp called for user: $username");

        if (empty(trim($adminPhone))) {
            error_log("⚠️ Admin phone number is empty, skipping WhatsApp notification");
            return false;
        }

        $message = formatCheckInNotificationForWhatsApp(
            $username,
            $checkInTime,
            $date,
            $plannedProjects,
            $plannedWork,
            $yesterdaySummary,
            $attendanceMeta
        );

        error_log("📱 Sending check-in notification WhatsApp to admin: $adminPhone");

        $result = sendWhatsAppMessage($adminPhone, $message);

        if ($result) {
            error_log("✅ Successfully sent check-in notification WhatsApp to admin");
        } else {
            error_log("❌ Failed to send check-in notification WhatsApp to admin");
        }

        return $result;
    } catch (Exception $e) {
        error_log("⚠️ Exception in sendCheckInNotificationWhatsApp: " . $e->getMessage());
        error_log("⚠️ Exception trace: " . $e->getTraceAsString());
        return false;
    }
}

/**
 * Send Common CODO rule status WhatsApp notification to configured admin numbers.
 */
function sendCodoRuleStatusWhatsAppToAdmins(
    $username,
    $ruleTitle,
    $ruleKey,
    $phase,
    $status,
    $codoUrl = null
) {
    try {
        $statusLabels = [
            'acknowledged' => 'Acknowledged',
            'doubt' => 'Doubt',
            'not_required' => 'Not Required',
        ];
        $statusKey = strtolower(trim((string) $status));
        $statusLabel = $statusLabels[$statusKey] ?? ucwords(str_replace('_', ' ', $statusKey));
        $phaseLabel = ucfirst(strtolower(trim((string) $phase))) ?: 'Team';
        $titleDisplay = trim((string) $ruleTitle) !== '' ? trim((string) $ruleTitle) : (string) $ruleKey;
        $url = $codoUrl ?: 'https://bugs.bugricer.com/admin/common-codo';
        // Why: always deep-link the specific rule when callers pass only the list URL.
        if (trim((string) $ruleKey) !== '' && strpos($url, 'focus=') === false) {
            $sep = strpos($url, '?') !== false ? '&' : '?';
            $url .= $sep . http_build_query([
                'tab' => 'all',
                'focus' => (string) $ruleKey,
            ]);
        }

        $message = "📋 *CODO Rule Response*\n\n";
        $message .= "*" . trim((string) $username) . "* marked a rule as *{$statusLabel}*\n\n";
        $message .= "• Rule: {$titleDisplay}\n";
        if (trim((string) $ruleKey) !== '') {
            $message .= "• Key: {$ruleKey}\n";
        }
        $message .= "• Phase: {$phaseLabel}\n";
        $message .= "• Status: {$statusLabel}\n";
        $message .= "\n🔗 Open: {$url}\n";
        $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";
        $message .= "_BugRicer · BugRicer Rules_";

        $phoneNumbers = explode(',', WHATSAPP_ADMIN_NUMBERS);
        $results = [];
        foreach ($phoneNumbers as $phoneNumber) {
            $phoneNumber = trim($phoneNumber);
            if ($phoneNumber === '') {
                continue;
            }
            $ok = sendWhatsAppMessage($phoneNumber, $message);
            $results[$phoneNumber] = $ok;
            if (count($phoneNumbers) > 1) {
                usleep(400000);
            }
        }
        return in_array(true, $results, true);
    } catch (Exception $e) {
        error_log('⚠️ Exception in sendCodoRuleStatusWhatsAppToAdmins: ' . $e->getMessage());
        return false;
    }
}

/**
 * Format a professional project timeline / deadline reminder for WhatsApp.
 *
 * @param string $projectName
 * @param string $milestoneLabel
 * @param string $milestoneDate Y-m-d
 * @param int $reminderOffset Days relative to milestone (7,3,1,0,-1)
 * @param string|null $projectLink
 * @return string
 */
function formatProjectDeadlineReminderForWhatsApp(
    $projectName,
    $milestoneLabel,
    $milestoneDate,
    $reminderOffset,
    $projectLink = null
) {
    $offset = (int) $reminderOffset;
    $dateTs = strtotime((string) $milestoneDate);
    $dateLabel = $dateTs ? date('d M Y (D)', $dateTs) : (string) $milestoneDate;

    if ($offset > 0) {
        $headline = $offset === 1 ? 'Milestone Tomorrow' : "Milestone in {$offset} Days";
        $urgency = $offset === 1
            ? 'This milestone is tomorrow — please confirm the team is on track.'
            : "This milestone is coming up in {$offset} days.";
    } elseif ($offset === 0) {
        $headline = 'Milestone Due Today';
        $urgency = 'This milestone is due today. Please review progress and next steps.';
    } else {
        $overdueDays = abs($offset);
        $headline = 'Milestone Overdue';
        $urgency = 'This milestone is ' . $overdueDays . ' day' . ($overdueDays === 1 ? '' : 's') . ' overdue.';
    }

    $message = "*{$headline}*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= $urgency . "\n\n";
    $message .= "Project: *" . $projectName . "*\n";
    $message .= "Milestone: *" . $milestoneLabel . "*\n";
    $message .= "Date: " . $dateLabel . "\n";
    $message .= "\n━━━━━━━━━━━━━━━━━━━━\n";

    if ($projectLink) {
        $message .= "Open project:\n" . $projectLink . "\n\n";
    }

    $message .= "_BugRicer timeline reminder_";

    return $message;
}

/**
 * Send deadline reminder WhatsApp to recipients that have a phone number.
 *
 * @param array<int, array{id?: string, phone?: string|null}> $recipients
 * @param string $projectName
 * @param string $milestoneLabel
 * @param string $milestoneDate
 * @param int $reminderOffset
 * @param string|null $projectLink Role-neutral project URL
 * @return int Number of successfully delivered messages
 */
function sendProjectDeadlineReminderWhatsApp(
    $recipients,
    $projectName,
    $milestoneLabel,
    $milestoneDate,
    $reminderOffset,
    $projectLink = null
) {
    if (empty($recipients) || !is_array($recipients)) {
        return 0;
    }

    $message = formatProjectDeadlineReminderForWhatsApp(
        $projectName,
        $milestoneLabel,
        $milestoneDate,
        $reminderOffset,
        $projectLink
    );

    $sent = 0;
    $seenPhones = [];
    foreach ($recipients as $row) {
        $phone = trim((string) ($row['phone'] ?? ''));
        if ($phone === '') {
            continue;
        }
        $digits = preg_replace('/\D/', '', $phone);
        if ($digits === '' || isset($seenPhones[$digits])) {
            continue;
        }
        $seenPhones[$digits] = true;

        $ok = sendWhatsAppMessage($phone, $message);
        if ($ok) {
            $sent++;
        }
        if (count($seenPhones) > 1) {
            usleep(350000);
        }
    }

    return $sent;
}

/**
 * Why: Alert admins on WhatsApp when someone requests same-day WFH.
 */
function sendWfhRequestNotificationWhatsApp($adminPhone, $username, $date, $userNote = null)
{
    $dateFormatted = date('D, M j', strtotime($date));
    $note = $userNote ? "\nNote: " . trim((string)$userNote) : '';
    $base = function_exists('getFrontendBaseUrl')
        ? rtrim(getFrontendBaseUrl(), '/')
        : 'https://bugs.bugricer.com';
    $reviewUrl = $base . '/admin/attendance-exceptions';
    $message = "🏠 *WFH request*\n\n"
        . "*{$username}* requested work-from-home for *{$dateFormatted}*."
        . $note
        . "\n\nOpen Attendance exceptions in BugRicer to approve or reject.\n\n"
        . "{$reviewUrl}";
    return sendWhatsAppMessage($adminPhone, $message);
}

/**
 * Why: Company Official Leave (8h) — WhatsApp companion to push/email.
 */
function sendOfficialLeaveWhatsApp($userPhone, $username, $leaveTitle, $startDate, $endDate = null)
{
    $username = trim((string)$username) !== '' ? (string)$username : 'teammate';
    $leaveTitle = trim((string)$leaveTitle) !== '' ? (string)$leaveTitle : 'Official Leave';
    $startDate = (string)$startDate;
    $endDate = $endDate !== null && $endDate !== '' ? (string)$endDate : $startDate;
    $rangeLabel = $startDate === $endDate
        ? date('D, M j, Y', strtotime($startDate))
        : date('D, M j, Y', strtotime($startDate)) . ' – ' . date('D, M j, Y', strtotime($endDate));

    $base = function_exists('getFrontendBaseUrl')
        ? rtrim(getFrontendBaseUrl(), '/')
        : 'https://bugs.bugricer.com';
    $url = $base . '/daily-update';

    $message = "🏖 *OFFICIAL LEAVE*\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "Hi {$username},\n\n"
        . "📅 *{$rangeLabel}*\n"
        . "🏷 *{$leaveTitle}*\n"
        . "✅ *8 work hours* credited per day\n\n"
        . "No check-in needed. Your Daily Update will show Official Leave.\n\n"
        . "{$url}\n\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🐞 BugRicer · Attendance · Asia/Kolkata";

    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: Notify the requester on WhatsApp after approve/reject.
 */
function sendWfhRequestDecisionWhatsApp($userPhone, $username, $date, $status, $adminNote = null)
{
    $dateFormatted = date('D, M j', strtotime($date));
    $approved = strtolower((string)$status) === 'approved';
    $headline = $approved ? '✅ *WFH approved*' : '❌ *WFH rejected*';
    $body = $approved
        ? 'You can check in as WFH for this day on BugUpdate.'
        : 'Office check-in still applies unless an admin grants an exception.';
    $note = $adminNote ? "\nAdmin note: " . trim((string)$adminNote) : '';
    $message = "{$headline}\n\nHi {$username},\nDate: *{$dateFormatted}*\n{$body}{$note}";
    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: Notify the employee on WhatsApp when an admin unmarks a late check-in.
 *
 * @param list<string>|string $dateOrDates
 */
function sendLateForgivenWhatsApp($userPhone, $username, $dateOrDates, $adminNote = null, $adminName = null)
{
    require_once __DIR__ . '/attendance_messages.php';
    $dates = is_array($dateOrDates) ? $dateOrDates : [(string)$dateOrDates];
    $copy = br_late_forgiven_copy(
        (string)$username,
        $dates,
        $adminNote !== null ? (string)$adminNote : null,
        $adminName !== null ? (string)$adminName : null
    );

    $note = !empty($copy['note']) ? "\nAdmin note: " . $copy['note'] : '';
    $by = !empty($copy['admin_name']) ? "\nUnmarked by: *" . $copy['admin_name'] . "*" : '';
    $message = "✅ *LATE UNMARKED*\n"
        . "━━━━━━━━━━━━━━━━━━━━\n\n"
        . "Hi {$copy['username']},\n\n"
        . "📅 *{$copy['date_label']}*\n"
        . $copy['summary']
        . $note
        . $by
        . "\n\n━━━━━━━━━━━━━━━━━━━━\n"
        . "🐞 BugRicer · Attendance · Asia/Kolkata";

    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: Alert admins on WhatsApp when onboarding docs await verification.
 */
function sendOnboardingSubmittedAdminWhatsApp($adminPhone, $username)
{
    $base = function_exists('getFrontendBaseUrl')
        ? rtrim(getFrontendBaseUrl(), '/')
        : 'https://bugs.bugricer.com';
    $reviewUrl = $base . '/admin/users?tab=pending';
    $message = "📋 *Onboarding pending review*\n\n"
        . "*{$username}* submitted onboarding documents for verification.\n\n"
        . "Open their profile in BugRicer → *Review & decide* to verify or reject.\n\n"
        . "{$reviewUrl}";
    return sendWhatsAppMessage($adminPhone, $message);
}

/**
 * Why: Notify the employee on WhatsApp after verify/reject.
 *
 * @param 'verified'|'rejected'|string $status
 * @param string|null $reasonLabel
 * @param string|null $reasonAction
 */
function sendOnboardingVerificationDecisionWhatsApp(
    $userPhone,
    $username,
    $status,
    $adminUsername = null,
    $reasonLabel = null,
    $reasonAction = null
) {
    $verified = strtolower((string) $status) === 'verified';
    $headline = $verified ? '✅ *Onboarding verified*' : '❌ *Onboarding rejected*';
    $body = $verified
        ? 'HR verified your documents. You are all set in BugRicer.'
        : 'HR rejected your onboarding documents.';
    $reasonBlock = '';
    if (!$verified) {
        $label = trim((string) $reasonLabel);
        $action = trim((string) $reasonAction);
        if ($label !== '') {
            $reasonBlock .= "\n\n*Reason:* {$label}";
        }
        if ($action !== '') {
            $reasonBlock .= "\n*Next step:* {$action}";
        }
    }
    $note = $adminUsername ? "\nReviewed by: *{$adminUsername}*" : '';
    $message = "{$headline}\n\nHi {$username},\n{$body}{$reasonBlock}{$note}\n\nOpen BugRicer → Profile to update.";
    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: WhatsApp receipt for the employee after onboarding submit (masked details).
 *
 * @param array<string, string> $summary Label => already-masked value
 */
function sendOnboardingSubmittedEmployeeWhatsApp($userPhone, $username, array $summary, $isUpdate = false)
{
    $headline = $isUpdate ? '📝 *Onboarding update received*' : '✅ *Onboarding submitted*';
    $lines = [];
    foreach ($summary as $label => $value) {
        if ($value !== '') {
            $lines[] = "• {$label}: {$value}";
        }
    }
    $message = "{$headline}\n\nHi {$username},\n"
        . ($isUpdate
            ? 'Your updated details were sent to HR for verification.'
            : 'Thanks! Your details were received and are pending HR verification.')
        . "\n\n" . implode("\n", $lines)
        . "\n\n_Sensitive numbers are masked._\nSomething wrong? Update it in BugRicer → Profile.\n\n🐞 _BugRicer_";
    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: WhatsApp nudge when HR asks an employee to complete or resubmit onboarding.
 *
 * @param string $mode complete|update
 */
function sendOnboardingRequestWhatsApp($userPhone, $username, $mode, $link, $note = null)
{
    $isUpdate = $mode === 'update';
    $headline = $isUpdate ? '📝 *Please update your employee profile*' : '🪪 *Complete your onboarding profile*';
    $body = $isUpdate
        ? 'HR asked you to review your employee profile and resubmit it with any corrections. Your saved details are already filled in.'
        : 'HR asked you to complete your employee onboarding profile (about 5 minutes).';
    $note = trim((string) $note);
    $message = "{$headline}\n\nHi {$username},\n{$body}"
        . ($note !== '' ? "\n\n*Note from HR:* {$note}" : '')
        . "\n\n👉 {$link}\n\n_Secure sign-in link · expires in 7 days._\n\n🐞 _BugRicer_";
    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: WhatsApp checkout receipt so the employee has a record on their phone.
 *
 * @param array<string, string> $summary Label => display value
 */
function sendWorkCheckoutEmployeeWhatsApp($userPhone, $username, array $summary, $isUpdate = false)
{
    $headline = $isUpdate ? '📝 *Work update revised*' : '✅ *Checked out successfully*';
    $lines = [];
    foreach ($summary as $label => $value) {
        if ($value === '') {
            continue;
        }
        $lines[] = strpos($value, "\n") !== false
            ? "• {$label}:\n{$value}"
            : "• {$label}: {$value}";
    }
    $message = "{$headline}\n\nHi {$username},\n"
        . ($isUpdate ? 'Your revised daily work update was saved.' : 'Your daily work update was saved.')
        . "\n\n" . implode("\n", $lines)
        . "\n\nSomething wrong? Edit it in BugRicer → Daily Update.\n\n🐞 _BugRicer_";
    return sendWhatsAppMessage($userPhone, $message);
}

/**
 * Why: Alert admins / project members on WhatsApp when access is needed for bug conversion.
 */
function sendProjectAccessRequestWhatsApp(
    $phone,
    $requesterName,
    $projectName,
    $bugTitle,
    $intentLabel,
    $reviewUrl,
    $userNote = null
) {
    $note = $userNote ? "\nNote: " . trim((string) $userNote) : '';
    $message = "🔐 *Project access request*\n\n"
        . "*{$requesterName}* wants to *{$intentLabel}*:\n"
        . "• Bug: *{$bugTitle}*\n"
        . "• Project: *{$projectName}*"
        . $note
        . "\n\nAdd them to the project in BugRicer, then they can complete the move.\n\n"
        . "{$reviewUrl}";
    return sendWhatsAppMessage($phone, $message);
}

/**
 * Why: Saturday weekly report is a separate professional message sent with checkout.
 */
function br_weekly_report_bullet_block($text): string
{
    $raw = trim((string)$text);
    if ($raw === '') {
        return '- —';
    }
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    $out = [];
    foreach ($lines as $line) {
        $line = trim((string)$line);
        $line = preg_replace('/^[-*•]\s*/u', '', $line) ?? $line;
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $out[] = '- ' . $line;
    }
    return !empty($out) ? implode("\n", $out) : '- —';
}

function formatWeeklyReportForWhatsApp(array $report): string
{
    $name = trim((string)($report['user_name'] ?? 'User'));
    $dateLabel = trim((string)($report['date_label'] ?? ''));
    $weekLabel = trim((string)($report['week_label'] ?? ''));
    $completed = br_weekly_report_bullet_block($report['work_completed'] ?? '');
    $wip = br_weekly_report_bullet_block($report['work_in_progress'] ?? '');
    $blockers = br_weekly_report_bullet_block($report['issues_blockers'] ?? 'No major blockers.');
    $plan = br_weekly_report_bullet_block($report['plan_next_week'] ?? '');
    $attendanceText = trim((string)($report['attendance_text'] ?? ''));

    $message = "📋 *WEEKLY REPORT*\n";
    $message .= "━━━━━━━━━━━━━━━━━━━━\n\n";
    $message .= "*Name:* {$name}\n";
    $message .= "*Date:* {$dateLabel}\n";
    $message .= "*Week:* {$weekLabel}\n";
    if (!empty($report['filed_late'])) {
        $message .= "⏰ *Filed late* on " . trim((string)($report['filed_on_label'] ?? '')) . "\n";
    }
    $message .= "\n*Work Completed This Week*\n{$completed}\n\n";
    $message .= "*Work in Progress*\n{$wip}\n\n";
    $message .= "*Issues / Blockers*\n{$blockers}\n\n";
    $message .= "*Plan for Next Week*\n{$plan}";
    if ($attendanceText !== '') {
        $message .= "\n\n" . $attendanceText;
    }
    return $message;
}

function sendWeeklyReportWhatsAppToAdmins(array $report): bool
{
    try {
        if (!defined('WHATSAPP_ADMIN_NUMBERS') || trim((string)WHATSAPP_ADMIN_NUMBERS) === '') {
            error_log('⚠️ WHATSAPP_ADMIN_NUMBERS empty — skipping weekly report WhatsApp');
            return false;
        }

        $message = formatWeeklyReportForWhatsApp($report);
        $phoneNumbers = explode(',', (string)WHATSAPP_ADMIN_NUMBERS);
        $any = false;

        foreach ($phoneNumbers as $phoneNumber) {
            $phoneNumber = trim($phoneNumber);
            if ($phoneNumber === '') {
                continue;
            }
            $result = sendWhatsAppMessage($phoneNumber, $message);
            if ($result) {
                $any = true;
            }
            if (count($phoneNumbers) > 1) {
                usleep(500000);
            }
        }

        return $any;
    } catch (Throwable $e) {
        error_log('sendWeeklyReportWhatsAppToAdmins: ' . $e->getMessage());
        return false;
    }
}
?>

