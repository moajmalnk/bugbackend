<?php
// Start output buffering to catch any premature output
ob_start();

// Set error reporting
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// Log that we're starting
error_log("🚀 check_in.php - Script started");

require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/../../utils/work_period.php';
require_once __DIR__ . '/../../utils/leave_attendance.php';
require_once __DIR__ . '/../../utils/checkin_policy.php';
require_once __DIR__ . '/../../utils/user_onboarding.php';
require_once __DIR__ . '/../../utils/work_submission_ot.php';
require_once __DIR__ . '/../../utils/workforce_access.php';

error_log("🚀 check_in.php - BaseAPI.php loaded");

class CheckInController extends BaseAPI {
    public function __construct() {
        parent::__construct();
    }

    public function checkIn() {
        error_log("🔍 CheckInController::checkIn - Method: " . $_SERVER['REQUEST_METHOD']);
        
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->sendJsonResponse(405, "Method not allowed");
            return;
        }

        try {
            if (!$this->conn) {
                throw new Exception("Database connection not available");
            }
            
            $decoded = $this->validateToken();
            if (!$decoded || !isset($decoded->user_id)) {
                error_log("❌ CheckInController - Invalid token or user_id missing");
                $this->sendJsonResponse(401, "Invalid token or user_id missing");
                return;
            }

            if (!br_require_workforce($this, $this->conn, $decoded)) {
                return;
            }

            $userId = $decoded->user_id;
            $rawInput = file_get_contents('php://input');
            error_log("🔍 CheckInController - Raw input: " . $rawInput);
            
            $input = json_decode($rawInput, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                error_log("❌ CheckInController - JSON decode error: " . json_last_error_msg());
                throw new Exception("Invalid JSON input: " . json_last_error_msg());
            }
            
            $submissionDate = $input['submission_date'] ?? date('Y-m-d');
            $plannedProjects = $input['planned_projects'] ?? [];
            $plannedWork = $input['planned_work'] ?? '';
            $plannedWorkStatus = $input['planned_work_status'] ?? 'not_started';
            $plannedProjectPlansRaw = $input['planned_project_plans'] ?? [];
            $workMode = br_normalize_work_mode($input['work_mode'] ?? null);

            if ($workMode === null) {
                $this->sendJsonResponse(400, 'Please select Office or WFH before checking in.');
                return;
            }

            $isAdmin = strtolower((string)($decoded->role ?? '')) === 'admin';
            $attendanceValidation = br_validate_attendance_date(
                $this->conn,
                (int)$userId,
                (string)$submissionDate,
                'check_in',
                $isAdmin
            );
            if (!$attendanceValidation['ok']) {
                $this->sendJsonResponse(400, $attendanceValidation['message'] ?? 'Invalid check-in date.');
                return;
            }
            $submissionDate = $attendanceValidation['date'];

            $leaveGate = br_assert_attendance_allowed($this->conn, (string)$userId, (string)$submissionDate, 'check_in');
            if (empty($leaveGate['ok'])) {
                $this->sendJsonResponse(400, $leaveGate['message'] ?? 'Check-in not allowed for this date.');
                return;
            }

            $onboardingGate = br_assert_onboarding_allows_attendance($this->conn, (string)$userId);
            if (empty($onboardingGate['ok'])) {
                $this->sendJsonResponse(403, $onboardingGate['message'] ?? 'Check-in blocked until onboarding is verified.');
                return;
            }

            // Why: Never allow check-in from 12:00 AM–6:00 AM IST for any user.
            $quietHoursGate = br_assert_checkin_time_allowed();
            if (empty($quietHoursGate['ok'])) {
                $this->sendJsonResponse(
                    403,
                    $quietHoursGate['message'] ?? 'Check-in is not allowed between 12:00 AM and 6:00 AM IST.',
                    [
                        'checkin_window_blocked' => true,
                        'checkin_window_opens_at' => $quietHoursGate['opens_at'] ?? '06:00:00',
                        'checkin_window_opens_at_label' => $quietHoursGate['opens_at_label'] ?? '6:00 AM IST',
                    ]
                );
                return;
            }

            br_ensure_checkin_policy_schema($this->conn);

            $dayException = br_day_exception($this->conn, $userId, $submissionDate);
            $allowWfhToday = !empty($dayException['allow_wfh']);
            $forgiveLateToday = !empty($dayException['forgive_late']);
            $wfhRequest = br_wfh_request_for_day($this->conn, $userId, $submissionDate);
            if (($wfhRequest['status'] ?? '') === 'approved') {
                $allowWfhToday = true;
            }

            // Why: WFH is only allowed when an Attendance exception day (or approved request) exists.
            if ($workMode === 'wfh' && !$allowWfhToday) {
                $this->sendJsonResponse(
                    403,
                    'WFH check-in requires an admin Attendance exception for today. Check in as Office, or request WFH for admin approval.',
                    [
                        'work_mode_locked_to' => 'office',
                        'allow_wfh_today' => false,
                    ]
                );
                return;
            }
            if (!$allowWfhToday) {
                $workMode = 'office';
            }

            $officeRestriction = br_active_office_restriction($this->conn, $userId, $submissionDate);
            if ($officeRestriction && $workMode === 'wfh' && !$allowWfhToday) {
                $this->sendJsonResponse(
                    403,
                    sprintf(
                        'Office only this week (%s – %s). WFH is not allowed after 3 late check-ins.',
                        $officeRestriction['week_start'],
                        $officeRestriction['week_end']
                    ),
                    [
                        'office_only' => true,
                        'office_only_week_start' => $officeRestriction['week_start'],
                        'office_only_week_end' => $officeRestriction['week_end'],
                        'work_mode_locked_to' => 'office',
                    ]
                );
                return;
            }
            if ($officeRestriction && !$allowWfhToday) {
                $workMode = 'office';
            }

            // Office geofence — require GPS within 500 m of Wired In Coworks
            $checkInLat = null;
            $checkInLng = null;
            $checkInAccuracy = null;
            $checkInDistance = null;
            if ($workMode === 'office') {
                $latRaw = $input['latitude'] ?? $input['lat'] ?? null;
                $lngRaw = $input['longitude'] ?? $input['lng'] ?? null;
                $accuracyRaw = $input['accuracy'] ?? $input['accuracy_m'] ?? null;
                $geo = br_validate_office_location($latRaw, $lngRaw, $this->conn);
                if (empty($geo['ok'])) {
                    $this->sendJsonResponse(
                        403,
                        $geo['message'] ?? 'Office check-in requires location at Wired In Coworks.',
                        [
                            'office_label' => br_office_label($this->conn),
                            'office_radius_m' => br_office_radius_m($this->conn),
                            'distance_m' => $geo['distance_m'] ?? null,
                            'office_lat' => br_office_coords($this->conn)['lat'],
                            'office_lng' => br_office_coords($this->conn)['lng'],
                        ]
                    );
                    return;
                }
                $checkInLat = round((float)$latRaw, 7);
                $checkInLng = round((float)$lngRaw, 7);
                $checkInDistance = $geo['distance_m'];
                if (is_numeric($accuracyRaw) && (float)$accuracyRaw >= 0) {
                    $checkInAccuracy = round((float)$accuracyRaw, 2);
                }
            }
            
            error_log("🔍 CheckInController - User ID: $userId, Submission Date: $submissionDate");
            error_log("🔍 CheckInController - Planned Projects: " . json_encode($plannedProjects));
            error_log("🔍 CheckInController - Planned Work: " . substr($plannedWork, 0, 100));
            
            // Validate planned_projects is an array
            if (!is_array($plannedProjects)) {
                $plannedProjects = [];
            }
            $plannedProjects = array_values(array_filter(array_map(static function ($id) {
                return trim((string)$id);
            }, $plannedProjects), static function ($id) {
                return $id !== '';
            }));

            // Why: Store a concrete plan per selected project for admin/user history.
            $plannedProjectPlans = [];
            if (is_array($plannedProjectPlansRaw)) {
                foreach ($plannedProjectPlansRaw as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $pid = trim((string)($row['project_id'] ?? ''));
                    $pname = trim((string)($row['project_name'] ?? ''));
                    $plan = trim((string)($row['plan'] ?? ''));
                    if ($pid === '' || $plan === '') {
                        continue;
                    }
                    if (mb_strlen($plan) > 500) {
                        $plan = mb_substr($plan, 0, 500);
                    }
                    $plannedProjectPlans[] = [
                        'project_id' => $pid,
                        'project_name' => $pname !== '' ? $pname : $pid,
                        'plan' => $plan,
                    ];
                }
            }

            if (!empty($plannedProjects)) {
                $planById = [];
                foreach ($plannedProjectPlans as $row) {
                    $planById[$row['project_id']] = $row['plan'];
                }
                foreach ($plannedProjects as $pid) {
                    if (!isset($planById[$pid]) || mb_strlen(trim((string)$planById[$pid])) < 3) {
                        $this->sendJsonResponse(
                            400,
                            'Add a short plan for each selected project before checking in.'
                        );
                        return;
                    }
                }
            } elseif (trim((string)$plannedWork) === '') {
                $this->sendJsonResponse(
                    400,
                    'Select projects with plans, or describe planned work for today.'
                );
                return;
            }

            // Convert planned_projects array to JSON
            $plannedProjectsJson = !empty($plannedProjects) ? json_encode($plannedProjects) : null;
            $plannedProjectPlansJson = !empty($plannedProjectPlans)
                ? json_encode($plannedProjectPlans, JSON_UNESCAPED_UNICODE)
                : null;

            // Keep planned_work readable for older email/WhatsApp consumers.
            if (!empty($plannedProjectPlans)) {
                $composedParts = [];
                foreach ($plannedProjectPlans as $row) {
                    $composedParts[] = '• ' . $row['project_name'] . "\n  " . $row['plan'];
                }
                $notes = trim((string)$plannedWork);
                if ($notes !== '') {
                    $composedParts[] = "Other notes:\n" . $notes;
                }
                $plannedWork = implode("\n\n", $composedParts);
            }

            // Auto-migrate: add check_in_time column if missing
            try {
                $check = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'check_in_time'");
                if ($check->rowCount() === 0) {
                    error_log("🔧 CheckInController - Adding check_in_time column to work_submissions table");
                    $alterResult = $this->conn->exec("ALTER TABLE work_submissions ADD COLUMN check_in_time TIMESTAMP NULL DEFAULT NULL AFTER start_time");
                    if ($alterResult === false) {
                        $errorInfo = $this->conn->errorInfo();
                        error_log("❌ CheckInController - Failed to add column: " . implode(", ", $errorInfo));
                        throw new Exception("Failed to add check_in_time column. Please run the SQL migration manually: " . implode(", ", $errorInfo));
                    }
                    error_log("✅ CheckInController - Successfully added check_in_time column");
                } else {
                    error_log("✅ CheckInController - check_in_time column already exists");
                }
            } catch (Exception $e) {
                error_log("❌ CheckInController - Column migration error: " . $e->getMessage());
                // Don't ignore - throw the error so user knows they need to run SQL
                throw new Exception("Database migration failed. Please run this SQL manually: ALTER TABLE work_submissions ADD COLUMN check_in_time TIMESTAMP NULL DEFAULT NULL AFTER start_time; Error: " . $e->getMessage());
            }

            // Auto-migrate: add planned_projects column if missing
            try {
                $check = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'planned_projects'");
                if ($check->rowCount() === 0) {
                    error_log("🔧 CheckInController - Adding planned_projects column to work_submissions table");
                    $alterResult = $this->conn->exec("ALTER TABLE work_submissions ADD COLUMN planned_projects JSON NULL DEFAULT NULL AFTER check_in_time");
                    if ($alterResult === false) {
                        $errorInfo = $this->conn->errorInfo();
                        error_log("❌ CheckInController - Failed to add planned_projects column: " . implode(", ", $errorInfo));
                    } else {
                        error_log("✅ CheckInController - Successfully added planned_projects column");
                    }
                }
            } catch (Exception $e) {
                error_log("⚠️ CheckInController - planned_projects column migration error (non-fatal): " . $e->getMessage());
            }

            // Auto-migrate: add planned_work column if missing
            try {
                $check = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'planned_work'");
                if ($check->rowCount() === 0) {
                    error_log("🔧 CheckInController - Adding planned_work column to work_submissions table");
                    $alterResult = $this->conn->exec("ALTER TABLE work_submissions ADD COLUMN planned_work TEXT NULL DEFAULT NULL AFTER planned_projects");
                    if ($alterResult === false) {
                        $errorInfo = $this->conn->errorInfo();
                        error_log("❌ CheckInController - Failed to add planned_work column: " . implode(", ", $errorInfo));
                    } else {
                        error_log("✅ CheckInController - Successfully added planned_work column");
                    }
                }
            } catch (Exception $e) {
                error_log("⚠️ CheckInController - planned_work column migration error (non-fatal): " . $e->getMessage());
            }

            // Auto-migrate: add planned_work_status column if missing
            try {
                $check = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'planned_work_status'");
                if ($check->rowCount() === 0) {
                    error_log("🔧 CheckInController - Adding planned_work_status column to work_submissions table");
                    $alterResult = $this->conn->exec("ALTER TABLE work_submissions ADD COLUMN planned_work_status ENUM('not_started', 'in_progress', 'completed', 'blocked', 'cancelled') NULL DEFAULT 'not_started' AFTER planned_work");
                    if ($alterResult === false) {
                        $errorInfo = $this->conn->errorInfo();
                        error_log("❌ CheckInController - Failed to add planned_work_status column: " . implode(", ", $errorInfo));
                    } else {
                        error_log("✅ CheckInController - Successfully added planned_work_status column");
                    }
                }
            } catch (Exception $e) {
                error_log("⚠️ CheckInController - planned_work_status column migration error (non-fatal): " . $e->getMessage());
            }

            // Auto-migrate: structured per-project plans
            $hasPlannedProjectPlansCol = false;
            try {
                $check = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'planned_project_plans'");
                if ($check->rowCount() === 0) {
                    $alterResult = $this->conn->exec(
                        "ALTER TABLE work_submissions ADD COLUMN planned_project_plans JSON NULL DEFAULT NULL AFTER planned_projects"
                    );
                    if ($alterResult !== false) {
                        $hasPlannedProjectPlansCol = true;
                    }
                } else {
                    $hasPlannedProjectPlansCol = true;
                }
            } catch (Exception $e) {
                error_log("⚠️ CheckInController - planned_project_plans column migration error (non-fatal): " . $e->getMessage());
            }

            $checkInTime = date('Y-m-d H:i:s');
            $tz = new DateTimeZone('Asia/Kolkata');
            $nowIst = new DateTime('now', $tz);
            $computedLate = br_is_late_checkin($nowIst, $submissionDate, $this->conn) ? 1 : 0;
            if ($forgiveLateToday) {
                $computedLate = 0;
            }
            $isSunday = br_is_sunday($submissionDate);
            $isHoliday = br_checkin_is_holiday($submissionDate, $this->conn);
            $justMarkedLate = false;

            // Use check-then-update/insert pattern for better compatibility
            error_log("🔍 CheckInController - Checking for existing record...");
            $deletedSelect = br_work_submission_deleted_at_supported($this->conn) ? ', deleted_at' : '';
            $checkStmt = $this->conn->prepare(
                "SELECT id, check_in_time, work_mode, is_late, check_in_lat, check_in_lng, check_in_accuracy_m, check_in_distance_m{$deletedSelect}
                 FROM work_submissions WHERE user_id = ? AND submission_date = ?"
            );
            if (!$checkStmt) {
                throw new Exception("Failed to prepare check statement: " . implode(", ", $this->conn->errorInfo()));
            }

            $checkResult = $checkStmt->execute([$userId, $submissionDate]);
            if (!$checkResult) {
                throw new Exception("Failed to execute check statement: " . implode(", ", $checkStmt->errorInfo()));
            }

            $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);
            if ($existing && br_work_submission_is_soft_deleted($existing)) {
                br_work_submission_revive($this->conn, (string)$existing['id']);
                // Soft-deleted check-in should not count as a prior live check-in.
                $existing['check_in_time'] = null;
                $existing['deleted_at'] = null;
            }
            $hadPriorCheckIn = $existing && !empty($existing['check_in_time']);

            if ($existing) {
                // Re-check-in: keep first is_late / work_mode / geo; update planned fields + check_in_time only
                $persistedLate = $hadPriorCheckIn
                    ? (int)($existing['is_late'] ?? 0)
                    : $computedLate;
                $persistedMode = $hadPriorCheckIn && !empty($existing['work_mode'])
                    ? br_normalize_work_mode($existing['work_mode'])
                    : $workMode;
                if ($persistedMode === null) {
                    $persistedMode = $workMode;
                }
                if ($officeRestriction) {
                    $persistedMode = 'office';
                }

                // First check-in on an existing empty row counts as a new late strike
                if (!$hadPriorCheckIn && $computedLate === 1) {
                    $justMarkedLate = true;
                }

                $isLate = $persistedLate;
                $workMode = $persistedMode;

                // Keep first geo proof if already checked in as Office
                if ($hadPriorCheckIn && $existing['check_in_lat'] !== null && $existing['check_in_lng'] !== null) {
                    $checkInLat = $existing['check_in_lat'] !== null ? (float)$existing['check_in_lat'] : null;
                    $checkInLng = $existing['check_in_lng'] !== null ? (float)$existing['check_in_lng'] : null;
                    $checkInAccuracy = $existing['check_in_accuracy_m'] !== null ? (float)$existing['check_in_accuracy_m'] : null;
                    $checkInDistance = $existing['check_in_distance_m'] !== null ? (float)$existing['check_in_distance_m'] : null;
                } elseif ($workMode !== 'office') {
                    $checkInLat = null;
                    $checkInLng = null;
                    $checkInAccuracy = null;
                    $checkInDistance = null;
                }

                error_log("🔍 CheckInController - Updating existing record (ID: " . $existing['id'] . ")");

                if ($hasPlannedProjectPlansCol) {
                    $updateStmt = $this->conn->prepare(
                        'UPDATE work_submissions
                         SET check_in_time = ?, planned_projects = ?, planned_project_plans = ?, planned_work = ?, planned_work_status = ?,
                             work_mode = ?, is_late = ?,
                             check_in_lat = ?, check_in_lng = ?, check_in_accuracy_m = ?, check_in_distance_m = ?
                         WHERE user_id = ? AND submission_date = ?'
                    );
                    if (!$updateStmt) {
                        throw new Exception("Failed to prepare update statement: " . implode(", ", $this->conn->errorInfo()));
                    }
                    $updateResult = $updateStmt->execute([
                        $checkInTime,
                        $plannedProjectsJson,
                        $plannedProjectPlansJson,
                        $plannedWork,
                        $plannedWorkStatus,
                        $workMode,
                        $isLate,
                        $checkInLat,
                        $checkInLng,
                        $checkInAccuracy,
                        $checkInDistance,
                        $userId,
                        $submissionDate,
                    ]);
                } else {
                    $updateStmt = $this->conn->prepare(
                        'UPDATE work_submissions
                         SET check_in_time = ?, planned_projects = ?, planned_work = ?, planned_work_status = ?,
                             work_mode = ?, is_late = ?,
                             check_in_lat = ?, check_in_lng = ?, check_in_accuracy_m = ?, check_in_distance_m = ?
                         WHERE user_id = ? AND submission_date = ?'
                    );
                    if (!$updateStmt) {
                        throw new Exception("Failed to prepare update statement: " . implode(", ", $this->conn->errorInfo()));
                    }
                    $updateResult = $updateStmt->execute([
                        $checkInTime,
                        $plannedProjectsJson,
                        $plannedWork,
                        $plannedWorkStatus,
                        $workMode,
                        $isLate,
                        $checkInLat,
                        $checkInLng,
                        $checkInAccuracy,
                        $checkInDistance,
                        $userId,
                        $submissionDate,
                    ]);
                }

                if (!$updateResult) {
                    throw new Exception("Failed to update: " . implode(", ", $updateStmt->errorInfo()));
                }
                error_log("✅ CheckInController - Successfully updated check_in_time and planned data");
            } else {
                $isLate = $computedLate;
                if ($isLate === 1) {
                    $justMarkedLate = true;
                }

                error_log("🔍 CheckInController - Inserting new record");

                // hours_today always starts at 0 (Sunday included — never auto-add 8h)
                if ($hasPlannedProjectPlansCol) {
                    $insertStmt = $this->conn->prepare(
                        'INSERT INTO work_submissions
                            (user_id, submission_date, check_in_time, planned_projects, planned_project_plans, planned_work, planned_work_status,
                             work_mode, is_late, late_strike_consumed, hours_today,
                             check_in_lat, check_in_lng, check_in_accuracy_m, check_in_distance_m)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?)'
                    );
                    if (!$insertStmt) {
                        throw new Exception("Failed to prepare insert statement: " . implode(", ", $this->conn->errorInfo()));
                    }
                    $insertResult = $insertStmt->execute([
                        $userId,
                        $submissionDate,
                        $checkInTime,
                        $plannedProjectsJson,
                        $plannedProjectPlansJson,
                        $plannedWork,
                        $plannedWorkStatus,
                        $workMode,
                        $isLate,
                        $checkInLat,
                        $checkInLng,
                        $checkInAccuracy,
                        $checkInDistance,
                    ]);
                } else {
                    $insertStmt = $this->conn->prepare(
                        'INSERT INTO work_submissions
                            (user_id, submission_date, check_in_time, planned_projects, planned_work, planned_work_status,
                             work_mode, is_late, late_strike_consumed, hours_today,
                             check_in_lat, check_in_lng, check_in_accuracy_m, check_in_distance_m)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?)'
                    );
                    if (!$insertStmt) {
                        throw new Exception("Failed to prepare insert statement: " . implode(", ", $this->conn->errorInfo()));
                    }
                    $insertResult = $insertStmt->execute([
                        $userId,
                        $submissionDate,
                        $checkInTime,
                        $plannedProjectsJson,
                        $plannedWork,
                        $plannedWorkStatus,
                        $workMode,
                        $isLate,
                        $checkInLat,
                        $checkInLng,
                        $checkInAccuracy,
                        $checkInDistance,
                    ]);
                }

                if (!$insertResult) {
                    throw new Exception("Failed to insert: " . implode(", ", $insertStmt->errorInfo()));
                }
                error_log("✅ CheckInController - Successfully inserted new record with planned data");
            }

            $strikeResult = br_apply_late_strike_and_maybe_restrict(
                $this->conn,
                $userId,
                $submissionDate,
                $justMarkedLate
            );
            $policyStatus = br_checkin_policy_status($this->conn, $userId, $submissionDate);

            error_log("✅ Check-in recorded for user: $userId on date: $submissionDate at time: $checkInTime mode=$workMode late=$isLate");

            // Send email and WhatsApp notifications to admin
            try {
                // Get user details
                $userStmt = $this->conn->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
                $userStmt->execute([$userId]);
                $user = $userStmt->fetch(PDO::FETCH_ASSOC);
                $username = $user['username'] ?? 'User';
                
                // Get project names if planned_projects contains IDs
                $projectNames = [];
                if (!empty($plannedProjects) && is_array($plannedProjects)) {
                    try {
                        $placeholders = str_repeat('?,', count($plannedProjects) - 1) . '?';
                        $projectStmt = $this->conn->prepare("SELECT id, name FROM projects WHERE id IN ($placeholders)");
                        $projectStmt->execute($plannedProjects);
                        $projectRows = $projectStmt->fetchAll(PDO::FETCH_ASSOC);
                        
                        // Create a map of id => name
                        $projectMap = [];
                        foreach ($projectRows as $row) {
                            $projectMap[$row['id']] = $row['name'];
                        }
                        
                        // Replace IDs with names, keep IDs if name not found
                        foreach ($plannedProjects as $projectId) {
                            if (isset($projectMap[$projectId])) {
                                $projectNames[] = $projectMap[$projectId];
                            } else {
                                $projectNames[] = $projectId;
                            }
                        }
                    } catch (Exception $e) {
                        error_log("⚠️ Could not fetch project names: " . $e->getMessage());
                        $projectNames = $plannedProjects; // Fallback to IDs
                    }
                }
            } catch (Exception $e) {
                // Don't fail check-in if project name lookup fails
                error_log("⚠️ Error fetching project names: " . $e->getMessage());
            }

            $responseData = [
                'check_in_time' => $checkInTime,
                'submission_date' => $submissionDate,
                'planned_projects' => $plannedProjects,
                'planned_project_plans' => $plannedProjectPlans,
                'planned_work' => $plannedWork,
                'planned_work_status' => $plannedWorkStatus,
                'work_mode' => $workMode,
                'is_late' => (bool)$isLate,
                'is_sunday' => $isSunday,
                'is_office_closed' => $isHoliday,
                'is_holiday' => $isHoliday,
                'late_count' => (int)($strikeResult['late_count'] ?? $policyStatus['late_count'] ?? 0),
                'late_limit' => (int)($strikeResult['late_limit'] ?? br_checkin_late_limit()),
                'office_only' => !empty($policyStatus['office_only']),
                'office_only_week_start' => $policyStatus['office_only_week_start'] ?? null,
                'office_only_week_end' => $policyStatus['office_only_week_end'] ?? null,
                'upcoming_office_only_week' => $policyStatus['upcoming_office_only_week']
                    ?? ($strikeResult['office_only_week'] ?? null),
                'warning' => $strikeResult['warning'] ?? null,
                'restriction_created' => !empty($strikeResult['restriction_created']),
                'check_in_lat' => $checkInLat,
                'check_in_lng' => $checkInLng,
                'check_in_distance_m' => $checkInDistance,
                'office_label' => br_office_label($this->conn),
                'office_radius_m' => br_office_radius_m($this->conn),
            ];

            // Why: Return check-in success immediately; push / email / WhatsApp run after response.
            error_log("🔍 CheckInController - Sending success response: " . json_encode($responseData));
            $conn = $this->conn;
            $notifyUsername = $username ?? 'User';
            $notifyProjectNames = isset($projectNames) && is_array($projectNames) ? $projectNames : [];
            $yesterdayDate = date('Y-m-d', strtotime($submissionDate . ' -1 day'));
            $this->sendJsonThen(
                function () use (
                    $conn,
                    $userId,
                    $notifyUsername,
                    $checkInTime,
                    $submissionDate,
                    $plannedWork,
                    $notifyProjectNames,
                    $workMode,
                    $isLate,
                    $isSunday,
                    $strikeResult,
                    $policyStatus,
                    $checkInDistance,
                    $yesterdayDate
                ) {
                    try {
                        $username = $notifyUsername;
                        $projectNames = $notifyProjectNames;

                        $yesterdaySummary = null;
                        try {
                            $yStmt = $conn->prepare(
                                "SELECT * FROM work_submissions WHERE user_id = ? AND submission_date = ? LIMIT 1"
                            );
                            $yStmt->execute([$userId, $yesterdayDate]);
                            $yRow = $yStmt->fetch(PDO::FETCH_ASSOC);
                            if ($yRow) {
                                $hoursToday = isset($yRow['hours_today']) ? (float)$yRow['hours_today'] : null;
                                $checkOutTime = null;
                                if (!empty($yRow['updated_at']) && $hoursToday !== null && $hoursToday > 0) {
                                    $updatedAt = strtotime($yRow['updated_at']);
                                    $checkInAt = !empty($yRow['check_in_time'])
                                        ? strtotime($yRow['check_in_time'])
                                        : (!empty($yRow['start_time']) ? strtotime($yesterdayDate . ' ' . $yRow['start_time']) : null);
                                    if ($updatedAt && (!$checkInAt || $updatedAt > $checkInAt)) {
                                        $checkOutTime = $yRow['updated_at'];
                                    }
                                }
                                $yesterdaySummary = [
                                    'has_record' => true,
                                    'date' => $yRow['submission_date'] ?? $yesterdayDate,
                                    'check_in_time' => $yRow['check_in_time']
                                        ?? (!empty($yRow['start_time']) ? ($yesterdayDate . ' ' . $yRow['start_time']) : null),
                                    'check_out_time' => $checkOutTime,
                                    'hours_today' => $hoursToday,
                                    'overtime_hours' => br_effective_overtime_hours_for_stats($yRow),
                                    'work_mode' => $yRow['work_mode'] ?? null,
                                    'is_late' => !empty($yRow['is_late']),
                                ];
                            }
                        } catch (Exception $e) {
                            error_log("⚠️ Deferred yesterday attendance for check-in notice: " . $e->getMessage());
                        }

                        // planned_work already includes per-project plan composition when present.
                        $plannedSummary = trim((string)$plannedWork);
                        if ($plannedSummary === '' && !empty($projectNames)) {
                            $plannedSummary = implode(', ', $projectNames);
                        }

                        try {
                            require_once __DIR__ . '/../NotificationManager.php';
                            $nm = NotificationManager::getInstance();
                            $modeLabel = $workMode === 'wfh' ? 'WFH' : 'Office';
                            $latePrefix = $isLate ? 'LATE · ' : '';
                            $plannedWithMode = trim($latePrefix . $modeLabel . ($plannedSummary ? ' — ' . $plannedSummary : ''));
                            $nm->notifyWorkCheckIn($userId, $checkInTime, $submissionDate, $plannedWithMode);

                            if (!empty($strikeResult['restriction_created']) && !empty($strikeResult['office_only_week'])) {
                                $nm->notifyOfficeOnlyWeek(
                                    $userId,
                                    $strikeResult['office_only_week']['week_start'],
                                    $strikeResult['office_only_week']['week_end']
                                );
                            }
                        } catch (Exception $e) {
                            error_log("⚠️ Failed in-app/push check-in notification: " . $e->getMessage());
                        }

                        $adminStmt = $conn->prepare(
                            "SELECT email, phone FROM users WHERE account_active = 1 AND (role = 'admin' OR role_id = 1) AND (email IS NOT NULL OR phone IS NOT NULL)"
                        );
                        $adminStmt->execute();
                        $adminRows = $adminStmt->fetchAll(PDO::FETCH_ASSOC);
                        $adminEmails = array_values(array_filter(array_column($adminRows, 'email')));
                        $adminPhones = array_values(array_filter(array_column($adminRows, 'phone')));

                        $attendanceMeta = [
                            'work_mode' => $workMode,
                            'is_late' => (bool)$isLate,
                            'is_sunday' => (bool)$isSunday,
                            'is_office_closed' => (bool)$isHoliday,
                            'is_holiday' => (bool)$isHoliday,
                            'late_count' => (int)($strikeResult['late_count'] ?? $policyStatus['late_count'] ?? 0),
                            'late_limit' => (int)($strikeResult['late_limit'] ?? br_checkin_late_limit()),
                            'check_in_distance_m' => $checkInDistance,
                            'office_label' => br_office_label($conn),
                            'office_only' => !empty($policyStatus['office_only']),
                            'office_only_week_start' => $policyStatus['office_only_week_start'] ?? null,
                            'office_only_week_end' => $policyStatus['office_only_week_end'] ?? null,
                            'upcoming_office_only_week' => $policyStatus['upcoming_office_only_week']
                                ?? ($strikeResult['office_only_week'] ?? null),
                            'restriction_created' => !empty($strikeResult['restriction_created']),
                            'warning' => $strikeResult['warning'] ?? null,
                        ];

                        try {
                            require_once __DIR__ . '/../../utils/email.php';
                            foreach ($adminEmails as $adminEmail) {
                                sendCheckInNotificationEmail(
                                    $adminEmail,
                                    $username,
                                    $checkInTime,
                                    $submissionDate,
                                    !empty($projectNames) ? $projectNames : null,
                                    $plannedWork,
                                    $yesterdaySummary,
                                    $attendanceMeta
                                );
                            }
                        } catch (Exception $e) {
                            error_log("⚠️ Failed to send check-in email notification: " . $e->getMessage());
                        }

                        try {
                            require_once __DIR__ . '/../../utils/whatsapp.php';
                            foreach ($adminPhones as $adminPhone) {
                                sendCheckInNotificationWhatsApp(
                                    $adminPhone,
                                    $username,
                                    $checkInTime,
                                    $submissionDate,
                                    !empty($projectNames) ? $projectNames : null,
                                    $plannedWork,
                                    $yesterdaySummary,
                                    $attendanceMeta
                                );
                            }
                        } catch (Exception $e) {
                            error_log("⚠️ Failed to send check-in WhatsApp notification: " . $e->getMessage());
                        }
                    } catch (Exception $e) {
                        error_log("⚠️ Error sending deferred check-in notifications: " . $e->getMessage());
                    }
                },
                200,
                "Checked in successfully",
                $responseData
            );

            return;

        } catch (PDOException $e) {
            $errorMsg = "PDO Error in check-in: " . $e->getMessage();
            $errorTrace = $e->getTraceAsString();
            error_log($errorMsg);
            error_log("PDO Error trace: " . $errorTrace);
            error_log("PDO Error code: " . $e->getCode());
            error_log("PDO Error info: " . json_encode($e->errorInfo ?? []));
            
            // Ensure we send a proper error response
            try {
                $this->sendJsonResponse(500, "Database error: " . $e->getMessage());
            } catch (Exception $responseError) {
                error_log("Failed to send error response: " . $responseError->getMessage());
                // Last resort - send raw JSON
                http_response_code(500);
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Database error occurred']);
            }
        } catch (Exception $e) {
            $errorMsg = "Error in check-in: " . $e->getMessage();
            $errorTrace = $e->getTraceAsString();
            error_log($errorMsg);
            error_log("Error trace: " . $errorTrace);
            
            // Ensure we send a proper error response
            try {
                $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
            } catch (Exception $responseError) {
                error_log("Failed to send error response: " . $responseError->getMessage());
                // Last resort - send raw JSON
                http_response_code(500);
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Server error occurred']);
            }
        }
    }
}

try {
    error_log("🚀 check_in.php - About to create CheckInController");
    
    // Clear any output that might have been sent
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    $controller = new CheckInController();
    error_log("🚀 check_in.php - CheckInController created");
    
    // Check if constructor failed (database connection error)
    $conn = $controller->getConnection();
    if (!$conn) {
        error_log("❌ check_in.php - Database connection is null");
        throw new Exception("Database connection failed during initialization");
    }
    
    error_log("🚀 check_in.php - Database connection OK, calling checkIn");
    $controller->checkIn();
    error_log("🚀 check_in.php - checkIn completed");
} catch (Throwable $e) {
    // Catch any fatal errors or exceptions
    if (ob_get_level() > 0) {
        ob_clean();
    }
    
    error_log("Fatal error in check_in.php: " . $e->getMessage());
    error_log("Fatal error trace: " . $e->getTraceAsString());
    error_log("Fatal error file: " . $e->getFile() . " line: " . $e->getLine());
    
    // Ensure we send a valid JSON response
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
    }
    
    $errorResponse = [
        'success' => false,
        'message' => 'Internal server error occurred'
    ];
    
    // Only include error details in development
    if (ini_get('display_errors')) {
        $errorResponse['error'] = $e->getMessage();
        $errorResponse['file'] = $e->getFile();
        $errorResponse['line'] = $e->getLine();
    }
    
    echo json_encode($errorResponse);
    exit();
}
?>

