<?php
require_once __DIR__ . '/../BaseAPI.php';
require_once __DIR__ . '/../ActivityLogger.php';
require_once __DIR__ . '/../../utils/activity_sessions_schema.php';
require_once __DIR__ . '/../../utils/active_hours.php';
require_once __DIR__ . '/../../utils/user_avatar.php';
require_once __DIR__ . '/../../utils/employee_id.php';
require_once __DIR__ . '/../../utils/workforce_access.php';
require_once __DIR__ . '/../../utils/standards_access.php';
require_once __DIR__ . '/../../utils/user_onboarding.php';
require_once __DIR__ . '/../../utils/super_admin.php';
require_once __DIR__ . '/../../utils/leave_attendance.php';

class UserController extends BaseAPI {
    public function getUsers() {
        try {
            // Validate token first
            try {
                $this->validateToken();
            } catch (Exception $e) {
                error_log("Token validation failed: " . $e->getMessage());
                $this->sendJsonResponse(401, "Authentication failed");
                return;
            }

            if (!$this->conn) {
                error_log("Database connection failed in UserController");
                $this->sendJsonResponse(500, "Database connection failed");
                return;
            }

            br_ensure_tester_type_schema($this->conn);
            br_ensure_standards_schema($this->conn);
            br_ensure_onboarding_mode_schema($this->conn);

            // Check which columns exist (phone, last_active_at)
            $cols = [];
            $res = $this->conn->query("SHOW COLUMNS FROM users");
            if ($res) {
                while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                    $cols[] = $row['Field'];
                }
            }
            $hasPhone = in_array('phone', $cols);
            $hasLastActive = in_array('last_active_at', $cols);
            $hasAccountActive = in_array('account_active', $cols);
            $hasJoiningDate = in_array('joining_date', $cols);
            $hasOnboardingCompleted = in_array('onboarding_completed', $cols, true);
            $hasOnboardingVerification = in_array('onboarding_verification_status', $cols, true);
            $hasOnboardingVerifiedAt = in_array('onboarding_verified_at', $cols, true);
            $hasOnboardingCompletedAt = in_array('onboarding_completed_at', $cols, true);
            $hasRejectionReason = in_array('onboarding_rejection_reason', $cols, true);
            $hasRejectionNote = in_array('onboarding_rejection_note', $cols, true);
            $hasRejectionAction = in_array('onboarding_rejection_action', $cols, true);
            $hasDeletedAt = in_array('deleted_at', $cols, true);

            $select = ['id', 'username', 'email', 'role', 'role_id', 'created_at', 'updated_at'];
            if (in_array('tester_type', $cols, true)) $select[] = 'tester_type';
            if (in_array('codo_rules_mode', $cols, true)) $select[] = 'codo_rules_mode';
            if (in_array('cursor_tips_mode', $cols, true)) $select[] = 'cursor_tips_mode';
            if (in_array('onboarding_mode', $cols, true)) $select[] = 'onboarding_mode';
            if ($hasPhone) $select[] = 'phone';
            if ($hasAccountActive) $select[] = 'account_active';
            if (in_array('is_super_admin', $cols, true)) $select[] = 'is_super_admin';
            if ($hasJoiningDate) $select[] = 'joining_date';
            if ($hasOnboardingCompleted) $select[] = 'onboarding_completed';
            if ($hasOnboardingVerification) $select[] = 'onboarding_verification_status';
            if ($hasOnboardingVerifiedAt) $select[] = 'onboarding_verified_at';
            if ($hasOnboardingCompletedAt) $select[] = 'onboarding_completed_at';
            if ($hasRejectionReason) $select[] = 'onboarding_rejection_reason';
            if ($hasRejectionNote) $select[] = 'onboarding_rejection_note';
            if ($hasRejectionAction) $select[] = 'onboarding_rejection_action';
            $select = br_user_avatar_select_cols($select, $cols);
            $select = br_user_hr_select_cols($select, $cols);
            if ($hasLastActive) {
                $select[] = 'last_active_at';
                $select[] = "(CASE WHEN last_active_at IS NULL THEN 'offline' WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 120 THEN 'active' WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 900 THEN 'idle' ELSE 'offline' END) as status";
            } else {
                $select[] = "'offline' as status";
            }
            $query = "SELECT " . implode(', ', $select) . " FROM users";
            if ($hasDeletedAt) {
                $query .= " WHERE deleted_at IS NULL";
            }
            if ($hasAccountActive && $hasLastActive) {
                $query .= " ORDER BY (CASE WHEN account_active = 0 THEN 1 ELSE 0 END) ASC,"
                    . " (CASE WHEN last_active_at IS NULL THEN 2"
                    . " WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 120 THEN 0"
                    . " WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 900 THEN 1"
                    . " ELSE 2 END) ASC,"
                    . " username ASC";
            } elseif ($hasAccountActive) {
                $query .= " ORDER BY (CASE WHEN account_active = 0 THEN 1 ELSE 0 END) ASC, username ASC";
            } else {
                $query .= " ORDER BY username ASC";
            }
            
            $stmt = $this->conn->prepare($query);
            
            if (!$stmt) {
                error_log("Failed to prepare statement: " . implode(", ", $this->conn->errorInfo()));
                $this->sendJsonResponse(500, "Database error occurred");
                return;
            }

            if (!$stmt->execute()) {
                error_log("Failed to execute statement: " . implode(", ", $stmt->errorInfo()));
                $this->sendJsonResponse(500, "Database error occurred");
                return;
            }

            $users = array_map(
                static function (array $row): array {
                    $row = br_user_row_with_onboarding_mode(br_user_row_with_standards($row));
                    if (array_key_exists('is_super_admin', $row)) {
                        $row['is_super_admin'] = (int) $row['is_super_admin'];
                    }
                    return $row;
                },
                $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
            );

            // Optional ?date=YYYY-MM-DD lets the Users "Active" tab review any past day's
            // office / WFH attendance; omitted keeps the original "today" behaviour.
            $workDate = null;
            $rawWorkDate = isset($_GET['date']) ? trim((string) $_GET['date']) : '';
            if ($rawWorkDate !== '') {
                $parsed = DateTime::createFromFormat('!Y-m-d', $rawWorkDate, new DateTimeZone('Asia/Kolkata'));
                if (!$parsed || $parsed->format('Y-m-d') !== $rawWorkDate) {
                    $this->sendJsonResponse(422, 'date must be YYYY-MM-DD');
                    return;
                }
                $todayIst = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
                if ($rawWorkDate > $todayIst) {
                    $this->sendJsonResponse(422, 'date cannot be in the future');
                    return;
                }
                $workDate = $rawWorkDate;
            }

            $checkedInToday = [];
            try {
                $wsCheck = $this->conn->query("SHOW COLUMNS FROM work_submissions LIKE 'check_in_time'");
                if ($wsCheck && $wsCheck->fetch(PDO::FETCH_ASSOC)) {
                    $wsColumns = [];
                    $colRes = $this->conn->query("SHOW COLUMNS FROM work_submissions");
                    if ($colRes) {
                        while ($colRow = $colRes->fetch(PDO::FETCH_ASSOC)) {
                            $wsColumns[] = $colRow['Field'];
                        }
                    }
                    $hasTotalBreakMinutes = in_array('total_break_minutes', $wsColumns, true);

                    $selectFields = [
                        'user_id',
                        'check_in_time',
                        'hours_today',
                        'updated_at',
                        'completed_tasks',
                        'pending_tasks',
                        'ongoing_tasks',
                        'notes',
                    ];
                    if ($hasTotalBreakMinutes) {
                        $selectFields[] = 'total_break_minutes';
                    }
                    $hasWorkMode = in_array('work_mode', $wsColumns, true);
                    $hasIsLate = in_array('is_late', $wsColumns, true);
                    if ($hasWorkMode) {
                        $selectFields[] = 'work_mode';
                    }
                    if ($hasIsLate) {
                        $selectFields[] = 'is_late';
                    }

                    $checkInStmt = $this->conn->prepare(
                        'SELECT ' . implode(', ', $selectFields) . '
                         FROM work_submissions
                         WHERE submission_date = ' . ($workDate !== null ? '?' : 'CURDATE()') . '
                           AND check_in_time IS NOT NULL'
                    );
                    if ($checkInStmt && $checkInStmt->execute($workDate !== null ? [$workDate] : [])) {
                        while ($row = $checkInStmt->fetch(PDO::FETCH_ASSOC)) {
                            $hasWorkUpdate = ((float)($row['hours_today'] ?? 0)) > 0
                                || ($hasTotalBreakMinutes && ((int)($row['total_break_minutes'] ?? 0)) > 0)
                                || trim((string)($row['completed_tasks'] ?? '')) !== ''
                                || trim((string)($row['pending_tasks'] ?? '')) !== ''
                                || trim((string)($row['ongoing_tasks'] ?? '')) !== ''
                                || trim((string)($row['notes'] ?? '')) !== '';

                            $checkoutTime = null;
                            if ($hasWorkUpdate && !empty($row['updated_at'])) {
                                $updatedAt = strtotime($row['updated_at']);
                                $checkInAt = !empty($row['check_in_time']) ? strtotime($row['check_in_time']) : null;
                                if ($updatedAt && (!$checkInAt || $updatedAt > ($checkInAt + 60))) {
                                    $checkoutTime = $row['updated_at'];
                                }
                            }

                            $checkedInToday[$row['user_id']] = [
                                'check_in_time' => $row['check_in_time'],
                                'hours_today' => (float)($row['hours_today'] ?? 0),
                                'break_minutes' => $hasTotalBreakMinutes ? (int)($row['total_break_minutes'] ?? 0) : 0,
                                'checkout_time' => $checkoutTime,
                                'work_mode' => $hasWorkMode ? ($row['work_mode'] ?? null) : null,
                                'is_late' => $hasIsLate ? (int)($row['is_late'] ?? 0) === 1 : false,
                            ];
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('getUsers check-in lookup skipped: ' . $e->getMessage());
            }

            // Why: Dashboard / Users Active must show "On Casual Leave" instead of
            // "Not checked in" when approved leave covers the work date.
            $leaveByUser = [];
            try {
                $leaveDate = $workDate
                    ?? (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
                $userIds = array_map(static fn($u) => (string)($u['id'] ?? ''), $users);
                $maps = br_leave_day_maps_for_users($this->conn, $userIds, $leaveDate, $leaveDate);
                foreach ($maps as $uid => $byDate) {
                    if (!empty($byDate[$leaveDate])) {
                        $leaveByUser[$uid] = $byDate[$leaveDate];
                    }
                }
            } catch (Exception $e) {
                error_log('getUsers leave lookup skipped: ' . $e->getMessage());
            }
            
            // Add name field and ensure phone field exists
            foreach ($users as &$user) {
                $user = br_user_with_resolved_avatar($user);
                $user['name'] = $user['username']; // Use username as name
                if (!isset($user['phone'])) {
                    $user['phone'] = null; // Set phone to null if column doesn't exist
                }
                $todayWork = $checkedInToday[$user['id']] ?? null;
                $user['check_in_time'] = $todayWork['check_in_time'] ?? null;
                $user['checked_in_today'] = !empty($user['check_in_time']);
                $user['today_hours_worked'] = $todayWork['hours_today'] ?? 0;
                $user['today_break_minutes'] = $todayWork['break_minutes'] ?? 0;
                $user['checkout_time'] = $todayWork['checkout_time'] ?? null;
                $user['work_mode'] = $todayWork['work_mode'] ?? null;
                $user['is_late'] = !empty($todayWork['is_late']);
                $user['work_date'] = $workDate;
                $leaveInfo = $leaveByUser[(string)$user['id']] ?? null;
                $user['on_leave_today'] = $leaveInfo !== null;
                $user['today_leave_type_name'] = $leaveInfo['leave_type_name'] ?? null;
                $user['today_leave_type_code'] = $leaveInfo['leave_type_code'] ?? null;
                $user['today_leave_reason'] = $leaveInfo['leave_reason'] ?? null;
            }
            unset($user);

            $this->sendJsonResponse(200, "Users retrieved successfully", $users);
        } catch (PDOException $e) {
            error_log("Database error in getUsers: " . $e->getMessage());
            $this->sendJsonResponse(500, "Database error occurred");
        } catch (Exception $e) {
            error_log("Error in getUsers: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    public function getUser($userId) {
        try {
            // Validate token first
            try {
                $decoded = $this->validateToken();
            } catch (Exception $e) {
                error_log("Token validation failed: " . $e->getMessage());
                $this->sendJsonResponse(401, "Authentication failed");
                return;
            }

            if (!$this->conn) {
                error_log("Database connection failed in UserController");
                $this->sendJsonResponse(500, "Database connection failed");
                return;
            }

            // Validate user ID
            if (!$userId || !$this->utils->isValidUUID($userId)) {
                $this->sendJsonResponse(400, "Invalid user ID format");
                return;
            }

            br_ensure_tester_type_schema($this->conn);
            br_ensure_standards_schema($this->conn);
            br_ensure_onboarding_mode_schema($this->conn);
            $cols = [];
            $res = $this->conn->query("SHOW COLUMNS FROM users");
            if ($res) {
                while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                    $cols[] = $row['Field'];
                }
            }
            $select = ['id', 'username', 'email', 'phone', 'role', 'role_id', 'created_at', 'updated_at'];
            if (in_array('tester_type', $cols, true)) {
                $select[] = 'tester_type';
            }
            foreach (['codo_rules_mode', 'cursor_tips_mode', 'onboarding_mode'] as $modeCol) {
                if (in_array($modeCol, $cols, true)) {
                    $select[] = $modeCol;
                }
            }
            if (in_array('account_active', $cols, true)) {
                $select[] = 'account_active';
            }
            if (in_array('is_super_admin', $cols, true)) {
                $select[] = 'is_super_admin';
            }
            if (in_array('joining_date', $cols, true)) {
                $select[] = 'joining_date';
            }
            if (in_array('onboarding_completed', $cols, true)) {
                $select[] = 'onboarding_completed';
            }
            if (in_array('onboarding_verification_status', $cols, true)) {
                $select[] = 'onboarding_verification_status';
            }
            if (in_array('onboarding_verified_at', $cols, true)) {
                $select[] = 'onboarding_verified_at';
            }
            if (in_array('onboarding_rejection_reason', $cols, true)) {
                $select[] = 'onboarding_rejection_reason';
            }
            if (in_array('onboarding_rejection_note', $cols, true)) {
                $select[] = 'onboarding_rejection_note';
            }
            if (in_array('onboarding_rejection_action', $cols, true)) {
                $select[] = 'onboarding_rejection_action';
            }
            $select = br_user_avatar_select_cols($select, $cols);
            $select = br_user_hr_select_cols($select, $cols);

            $query = "SELECT " . implode(', ', $select) . " FROM users WHERE id = ?";
            if (in_array('deleted_at', $cols, true)) {
                $query .= " AND deleted_at IS NULL";
            }
            $stmt = $this->conn->prepare($query);
            
            if (!$stmt) {
                error_log("Failed to prepare statement: " . implode(", ", $this->conn->errorInfo()));
                $this->sendJsonResponse(500, "Database error occurred");
                return;
            }

            if (!$stmt->execute([$userId])) {
                error_log("Failed to execute statement: " . implode(", ", $stmt->errorInfo()));
                $this->sendJsonResponse(500, "Database error occurred");
                return;
            }

            if ($stmt->rowCount() === 0) {
                $this->sendJsonResponse(404, "User not found");
                return;
            }

            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user === false) {
                error_log("Failed to fetch user data after successful query");
                $this->sendJsonResponse(500, "Failed to retrieve user data");
                return;
            }

            // Why: Frontend modals expect `name`; users table has username only.
            if (empty($user['name'])) {
                $user['name'] = $user['username'] ?? '';
            }

            // Why: Surface Employee ID on user details once join date + DOB exist.
            if (in_array('employee_code', $cols, true)) {
                $existingCode = isset($user['employee_code']) ? trim((string) $user['employee_code']) : '';
                if ($existingCode === '') {
                    try {
                        $ensured = br_ensure_employee_code($this->conn, (string) $userId);
                        if ($ensured) {
                            $user['employee_code'] = $ensured;
                        }
                    } catch (Throwable $e) {
                        error_log('getUser ensure employee_code: ' . $e->getMessage());
                    }
                }
            }

            $user = br_user_row_with_onboarding_mode(br_user_row_with_standards($user));
            $user = br_user_with_resolved_avatar($user);
            $user = br_user_with_reports_to_name($this->conn, $user);
            if (array_key_exists('is_super_admin', $user)) {
                $user['is_super_admin'] = (int) $user['is_super_admin'];
            }
            // Why: Admin Edit User needs DOB without a second onboarding fetch; hide from other roles.
            $actorRole = strtolower((string) ($decoded->role ?? ''));
            $actorId = (string) ($decoded->user_id ?? '');
            if ($actorRole === 'admin' || $actorId === (string) $userId) {
                $user['date_of_birth'] = $this->fetchUserDateOfBirth($this->conn, (string) $userId);
            }
            $this->sendJsonResponse(200, "User retrieved successfully", $user);
        } catch (PDOException $e) {
            error_log("Database error in getUser: " . $e->getMessage());
            $this->sendJsonResponse(500, "Database error occurred");
        } catch (Exception $e) {
            error_log("Error in getUser: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    public function getAllUsers($page = 1, $limit = 10) {
        try {
            // Validate pagination parameters
            $page = max(1, intval($page));
            $limit = max(1, min(100, intval($limit)));
            $offset = ($page - 1) * $limit;

            $cols = [];
            $colRes = $this->conn->query('SHOW COLUMNS FROM users');
            if ($colRes) {
                while ($row = $colRes->fetch(PDO::FETCH_ASSOC)) {
                    $cols[] = $row['Field'];
                }
            }
            $hasDeletedAt = in_array('deleted_at', $cols, true);
            $liveWhere = $hasDeletedAt ? ' WHERE deleted_at IS NULL' : '';

            // Get total count
            $countQuery = "SELECT COUNT(*) as total FROM users{$liveWhere}";
            $countStmt = $this->conn->query($countQuery);
            $totalUsers = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];

            // Get users with pagination
            $select = br_user_avatar_select_cols(
                ['id', 'username', 'email', 'phone', 'role', 'role_id', 'created_at', 'updated_at'],
                $cols
            );
            $select = br_user_hr_select_cols($select, $cols);
            if (in_array('tester_type', $cols, true)) {
                $select[] = 'tester_type';
            }
            if (in_array('joining_date', $cols, true) && !in_array('joining_date', $select, true)) {
                $select[] = 'joining_date';
            }
            if (in_array('account_active', $cols, true) && !in_array('account_active', $select, true)) {
                $select[] = 'account_active';
            }
            $query = 'SELECT ' . implode(', ', $select) . '
                     FROM users' . $liveWhere . '
                     ORDER BY created_at DESC
                     LIMIT ? OFFSET ?';
            
            $stmt = $this->conn->prepare($query);
            $stmt->execute([$limit, $offset]);
            $users = array_map(
                'br_user_with_resolved_avatar',
                $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []
            );

            $response = [
                'users' => $users,
                'pagination' => [
                    'currentPage' => $page,
                    'totalPages' => ceil($totalUsers / $limit),
                    'totalUsers' => $totalUsers,
                    'limit' => $limit
                ]
            ];

            $this->sendJsonResponse(200, "Users retrieved successfully", $response);
        } catch (PDOException $e) {
            error_log("Database error in getAllUsers: " . $e->getMessage());
            $this->sendJsonResponse(500, "Failed to retrieve users");
        } catch (Exception $e) {
            error_log("Error in getAllUsers: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    /**
     * Best-effort cleanup of every known user FK before DELETE FROM users.
     * Missing tables/columns are ignored so force-delete works across schema versions.
     */
    private function forceDetachUserReferences(string $userId): void
    {
        $exec = function (string $sql) use ($userId): void {
            try {
                $stmt = $this->conn->prepare($sql);
                $paramCount = substr_count($sql, '?');
                $stmt->execute(array_fill(0, max(1, $paramCount), $userId));
            } catch (Throwable $e) {
                // Table/column may not exist on this host — continue
                error_log('forceDetachUserReferences skip: ' . $e->getMessage());
            }
        };

        // 1) Nullify ownership first (RESTRICT FKs that allow NULL)
        foreach ([
            'UPDATE bugs SET reported_by = NULL WHERE reported_by = ?',
            'UPDATE bugs SET updated_by = NULL WHERE updated_by = ?',
            'UPDATE bugs SET fixed_by = NULL WHERE fixed_by = ?',
            'UPDATE bugs SET tester_verified_by = NULL WHERE tester_verified_by = ?',
            'UPDATE projects SET created_by = NULL WHERE created_by = ?',
            'UPDATE chat_groups SET created_by = NULL WHERE created_by = ?',
            'UPDATE chat_messages SET pinned_by = NULL WHERE pinned_by = ?',
            'UPDATE project_compliance_checks SET verified_by = NULL WHERE verified_by = ?',
            'UPDATE project_compliance SET developer_completed_by = NULL WHERE developer_completed_by = ?',
            'UPDATE project_compliance SET tester_completed_by = NULL WHERE tester_completed_by = ?',
            'UPDATE project_compliance SET emergency_bypass_by = NULL WHERE emergency_bypass_by = ?',
            'UPDATE shared_tasks SET approved_by = NULL WHERE approved_by = ?',
            'UPDATE shared_tasks SET completed_by = NULL WHERE completed_by = ?',
            'UPDATE clients SET created_by = NULL WHERE created_by = ?',
            'UPDATE client_attachments SET uploaded_by = NULL WHERE uploaded_by = ?',
            'UPDATE codo_common_rules SET created_by = NULL WHERE created_by = ?',
            'UPDATE codo_common_rules SET updated_by = NULL WHERE updated_by = ?',
            'UPDATE cursor_tips SET created_by = NULL WHERE created_by = ?',
            'UPDATE cursor_tips SET updated_by = NULL WHERE updated_by = ?',
            'UPDATE project_compliance_custom_rules SET created_by = NULL WHERE created_by = ?',
            'UPDATE disappearing_messages_settings SET enabled_by = NULL WHERE enabled_by = ?',
            'UPDATE leave_requests SET approved_by = NULL WHERE approved_by = ?',
            'UPDATE user_notifications SET actor_id = NULL WHERE actor_id = ?',
        ] as $sql) {
            $exec($sql);
        }

        // 2) Delete dependent rows (order matters for nested FKs)
        foreach ([
            // Memberships / uploads
            'DELETE FROM project_members WHERE user_id = ?',
            'DELETE FROM bug_attachments WHERE uploaded_by = ?',
            'DELETE FROM project_attachments WHERE uploaded_by = ?',
            'DELETE FROM update_attachments WHERE uploaded_by = ?',
            // Attachments on updates this user authored (may be uploaded by others)
            'DELETE ua FROM update_attachments ua INNER JOIN updates u ON ua.update_id = u.id WHERE u.created_by = ?',
            'DELETE FROM updates WHERE created_by = ?',
            // Activity / tokens / notifications
            'DELETE FROM activity_log WHERE user_id = ?',
            'DELETE FROM activities WHERE user_id = ?',
            'DELETE FROM user_fcm_tokens WHERE user_id = ?',
            'DELETE FROM user_notifications WHERE user_id = ?',
            'DELETE FROM codo_rule_acknowledgements WHERE user_id = ?',
            'DELETE FROM cursor_tip_acknowledgements WHERE user_id = ?',
            'DELETE FROM password_resets WHERE user_id = ?',
            'DELETE FROM leave_requests WHERE user_id = ?',
            'DELETE FROM work_sessions WHERE user_id = ?',
            'DELETE FROM activity_sessions WHERE user_id = ?',
            'DELETE FROM user_status WHERE user_id = ?',
            'DELETE FROM typing_indicators WHERE user_id = ?',
            // Chat graph for this user
            'DELETE FROM message_reactions WHERE user_id = ?',
            'DELETE FROM message_read_status WHERE user_id = ?',
            'DELETE FROM message_delivery_status WHERE user_id = ?',
            'DELETE FROM message_mentions WHERE mentioned_user_id = ?',
            'DELETE FROM message_voice_played WHERE user_id = ?',
            'DELETE FROM starred_messages WHERE user_id = ?',
            'DELETE FROM poll_votes WHERE user_id = ?',
            'DELETE pv FROM poll_votes pv INNER JOIN message_polls mp ON pv.poll_id = mp.id WHERE mp.created_by = ?',
            'DELETE FROM message_polls WHERE created_by = ?',
            'DELETE FROM chat_group_members WHERE user_id = ?',
            'DELETE FROM group_admins WHERE user_id = ? OR granted_by = ?',
            'DELETE FROM blocked_users WHERE blocker_id = ? OR blocked_id = ?',
            'DELETE FROM broadcast_recipients WHERE user_id = ?',
            'DELETE FROM status_views WHERE viewer_id = ?',
            'DELETE FROM call_participants WHERE user_id = ?',
            'DELETE FROM call_logs WHERE caller_id = ?',
            'DELETE FROM voice_notes WHERE sent_by = ?',
            'DELETE FROM chat_messages WHERE sender_id = ?',
            'DELETE FROM shorts WHERE created_by = ?',
            'DELETE FROM shared_tasks WHERE created_by = ? OR assigned_to = ?',
            'DELETE FROM broadcast_lists WHERE created_by = ?',
            'DELETE FROM project_activities WHERE user_id = ?',
            'DELETE FROM project_statuses WHERE created_by = ?',
            'DELETE FROM bug_types WHERE created_by = ?',
        ] as $sql) {
            $exec($sql);
        }
    }

    public function delete($userId, $force = false, $permanent = false) {
        try {
            if (!$this->conn) {
                error_log("Database connection failed in delete()");
                $this->sendJsonResponse(500, "Database connection failed");
                return;
            }
            
            if (!$userId || !$this->utils->isValidUUID($userId)) {
                $this->sendJsonResponse(400, "Invalid user ID format");
                return;
            }

            $decoded = $this->validateToken();
            // Why: User directory delete is Super Admin only (same surface as Users CRM).
            if (!br_require_super_admin(
                $this,
                $this->conn,
                $decoded,
                'User management is Super Admin only'
            )) {
                return;
            }
            $targetFlags = br_fetch_user_admin_flags($this->conn, (string) $userId);
            if (!$targetFlags) {
                $this->sendJsonResponse(404, "User not found");
                return;
            }
            $targetIsSuper = (int) ($targetFlags['is_super_admin'] ?? 0) === 1;
            if ($targetIsSuper) {
                if (br_count_super_admins($this->conn) <= 1) {
                    $this->sendJsonResponse(403, 'Cannot delete the last Super Admin');
                    return;
                }
            }

            // Normal delete → recycle bin. Force delete → permanent removal.
            if (!$permanent && !$force) {
                require_once __DIR__ . '/../recycle_bin/RecycleBinService.php';
                $rb = new RecycleBinService($this->conn);
                $rb->ensureSchema('user');

                $hasDeletedAt = $rb->columnExists('users', 'deleted_at');
                $selectCols = 'id, username, email, role';
                if ($hasDeletedAt) {
                    $selectCols .= ', deleted_at';
                }
                $checkStmt = $this->conn->prepare("SELECT {$selectCols} FROM users WHERE id = ?");
                $checkStmt->execute([$userId]);
                $user = $checkStmt->fetch(PDO::FETCH_ASSOC);
                if (!$user) {
                    $this->sendJsonResponse(404, "User not found");
                    return;
                }
                if ($hasDeletedAt && !empty($user['deleted_at'])) {
                    $this->sendJsonResponse(200, "User is already in the recycle bin");
                    return;
                }

                try {
                    $rb->softDelete('user', $userId, $decoded->user_id, [
                        'title' => $user['username'],
                        'subtitle' => $user['email'] ?? $user['role'] ?? null,
                    ]);
                } catch (Throwable $e) {
                    error_log('User soft-delete failed: ' . $e->getMessage());
                    $this->sendJsonResponse(
                        500,
                        'Could not move user to recycle bin. Run migration 081_recycle_bin.sql or contact support.'
                    );
                    return;
                }
                $this->sendJsonResponse(200, "User moved to recycle bin");
                return;
            }

            // Start transaction for permanent deletion
            $this->conn->beginTransaction();

            try {
                // Check if user exists
                $checkStmt = $this->conn->prepare("SELECT id, username FROM users WHERE id = ?");
                $checkStmt->execute([$userId]);
                $user = $checkStmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$user) {
                    $this->conn->rollback();
                    $this->sendJsonResponse(404, "User not found");
                    return;
                }

                // Check for dependencies and handle them
                $dependencies = [];

                // Check projects created by this user
                $projectStmt = $this->conn->prepare("SELECT COUNT(*) as count FROM projects WHERE created_by = ?");
                $projectStmt->execute([$userId]);
                $projectCount = (int)$projectStmt->fetch(PDO::FETCH_ASSOC)['count'];
                if ($projectCount > 0) {
                    $dependencies[] = "$projectCount projects";
                }

                // Check bugs reported by this user
                $bugStmt = $this->conn->prepare("SELECT COUNT(*) as count FROM bugs WHERE reported_by = ?");
                $bugStmt->execute([$userId]);
                $bugCount = (int)$bugStmt->fetch(PDO::FETCH_ASSOC)['count'];
                if ($bugCount > 0) {
                    $dependencies[] = "$bugCount bugs";
                }

                // Check project memberships
                $memberStmt = $this->conn->prepare("SELECT COUNT(*) as count FROM project_members WHERE user_id = ?");
                $memberStmt->execute([$userId]);
                $memberCount = (int)$memberStmt->fetch(PDO::FETCH_ASSOC)['count'];
                if ($memberCount > 0) {
                    $dependencies[] = "$memberCount project memberships";
                }

                // Check bug attachments
                $attachmentStmt = $this->conn->prepare("SELECT COUNT(*) as count FROM bug_attachments WHERE uploaded_by = ?");
                $attachmentStmt->execute([$userId]);
                $attachmentCount = (int)$attachmentStmt->fetch(PDO::FETCH_ASSOC)['count'];
                if ($attachmentCount > 0) {
                    $dependencies[] = "$attachmentCount file uploads";
                }

                // Updates (common force-delete blocker)
                try {
                    $updateStmt = $this->conn->prepare("SELECT COUNT(*) as count FROM updates WHERE created_by = ?");
                    $updateStmt->execute([$userId]);
                    $updateCount = (int)$updateStmt->fetch(PDO::FETCH_ASSOC)['count'];
                    if ($updateCount > 0) {
                        $dependencies[] = "$updateCount updates";
                    }
                } catch (Throwable $e) {
                    /* updates table optional */
                }

                // If there are dependencies and force is not enabled, provide options
                if (!empty($dependencies) && !$force) {
                    $this->conn->rollback();
                    $dependencyText = implode(', ', $dependencies);
                    $this->sendJsonResponse(409, "Cannot delete user '{$user['username']}'. User has associated data: $dependencyText. Please reassign or remove these items first, or use force delete.", ['canForceDelete' => true]);
                    return;
                }

                // Always clear FK refs on force — even when the quick dependency list is empty
                // (chat, FCM, compliance, etc. are not all listed above).
                if ($force || $permanent) {
                    $this->forceDetachUserReferences($userId);
                }

                // Now safe to delete the user. On force, briefly disable FK checks so any
                // leftover RESTRICT refs from newer/unknown tables cannot block deletion.
                $fkChecksDisabled = false;
                if ($force || $permanent) {
                    try {
                        $this->conn->exec('SET FOREIGN_KEY_CHECKS=0');
                        $fkChecksDisabled = true;
                    } catch (Throwable $e) {
                        error_log('Could not disable FOREIGN_KEY_CHECKS: ' . $e->getMessage());
                    }
                }

                try {
                    $deleteStmt = $this->conn->prepare("DELETE FROM users WHERE id = ?");
                    $result = $deleteStmt->execute([$userId]);
                } finally {
                    if ($fkChecksDisabled) {
                        try {
                            $this->conn->exec('SET FOREIGN_KEY_CHECKS=1');
                        } catch (Throwable $e) {
                            error_log('Could not re-enable FOREIGN_KEY_CHECKS: ' . $e->getMessage());
                        }
                    }
                }

                if ($result && $deleteStmt->rowCount() > 0) {
                    $this->conn->commit();
                    $message = $force
                        ? "User '{$user['username']}' and associated data deleted successfully"
                        : "User '{$user['username']}' deleted successfully";
                    $this->sendJsonResponse(200, $message);
                } else {
                    $this->conn->rollback();
                    $this->sendJsonResponse(500, "Failed to delete user");
                }

            } catch (Exception $e) {
                $this->conn->rollback();
                throw $e;
            }

        } catch (PDOException $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollback();
            }
            
            // Check if it's a foreign key constraint error
            if (strpos($e->getMessage(), 'foreign key constraint') !== false || 
                strpos($e->getMessage(), 'FOREIGN KEY') !== false ||
                $e->getCode() == '23000') {
                error_log("Foreign key constraint error in delete(): " . $e->getMessage());
                $this->sendJsonResponse(
                    409,
                    $force
                        ? ("Cannot force-delete user. Remaining linked data: " . $e->getMessage())
                        : "Cannot delete user. User has associated data that must be removed first.",
                    ['canForceDelete' => !$force]
                );
            } else {
                error_log("Database error in delete(): " . $e->getMessage());
                $this->sendJsonResponse(500, "Database error occurred");
            }
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollback();
            }
            error_log("Delete error: " . $e->getMessage());
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }

    public function createUser($data) {
        try {
            // Why: User provisioning is Super Admin only from now on.
            $actorGate = $this->validateToken();
            if (!br_require_super_admin(
                $this,
                $this->conn,
                $actorGate,
                'User management is Super Admin only'
            )) {
                return;
            }

            $username = trim($data['username'] ?? '');
            $email = trim($data['email'] ?? '');
            $password = isset($data['password']) ? trim((string) $data['password']) : '';
            $role = $data['role'] ?? '';
            $roleId = isset($data['role_id']) && !empty($data['role_id']) ? $data['role_id'] : null;
            $phone = isset($data['phone']) && trim($data['phone']) !== '' ? trim($data['phone']) : null;
            $joiningDateRaw = isset($data['joining_date']) ? trim((string)$data['joining_date']) : '';
            $joiningDate = null;
            if ($joiningDateRaw !== '') {
                $actor = $actorGate;
                if (!isset($actor->role) || strtolower((string)$actor->role) !== 'admin') {
                    $this->sendJsonResponse(403, "Only administrators can set joining date");
                    return;
                }
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $joiningDateRaw)) {
                    $this->sendJsonResponse(400, "joining_date must be YYYY-MM-DD");
                    return;
                }
                $joiningDate = $joiningDateRaw;
            }

            // Validate required fields (password is set by the employee during onboarding)
            if (!$username || !$email) {
                $this->sendJsonResponse(400, "Username and email are required.");
                return;
            }

            // Check for duplicate username
            $checkUsername = $this->conn->prepare("SELECT id FROM users WHERE username = ?");
            $checkUsername->execute([$username]);
            if ($checkUsername->rowCount() > 0) {
                $this->sendJsonResponse(400, "Username already exists");
                return;
            }
            
            // Check for duplicate email
            $checkEmail = $this->conn->prepare("SELECT id FROM users WHERE email = ?");
            $checkEmail->execute([$email]);
            if ($checkEmail->rowCount() > 0) {
                $this->sendJsonResponse(400, "Email already exists");
                return;
            }
            
            // Check for duplicate phone (only if provided)
            if ($phone !== null) {
                $checkPhone = $this->conn->prepare("SELECT id FROM users WHERE phone = ?");
                $checkPhone->execute([$phone]);
                if ($checkPhone->rowCount() > 0) {
                    $this->sendJsonResponse(400, "Phone number already exists");
                    return;
                }
            }

            // Generate UUID for id
            $id = $this->utils->generateUUID(); // Make sure you have a UUID generator in your utils

            if ($password === '' || strlen($password) < 6) {
                $password = bin2hex(random_bytes(6)); // 12 hex chars for first login
            }
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            // If role_id not provided, try to map from role string
            if (!$roleId && $role) {
                $mapStmt = $this->conn->prepare("SELECT id, role_name FROM roles WHERE LOWER(role_name) = LOWER(?) LIMIT 1");
                $mapStmt->execute([$role]);
                $mappedRole = $mapStmt->fetch(PDO::FETCH_ASSOC);
                if ($mappedRole) {
                    $roleId = $mappedRole['id'];
                    $role = $mappedRole['role_name']; // Get the actual role name from DB
                }
            }

            // If no role specified, default to user role (tester)
            if (!$roleId) {
                $roleId = 3; // Tester default
                $role = 'tester'; // Set default role for ENUM
            }

            // Normalize role to a valid ENUM value if we have role_id
            // Get the role_name from roles table based on role_id to ensure ENUM compatibility
            if ($roleId) {
                $roleStmt = $this->conn->prepare("SELECT role_name FROM roles WHERE id = ? LIMIT 1");
                $roleStmt->execute([$roleId]);
                $roleData = $roleStmt->fetch(PDO::FETCH_ASSOC);
                if ($roleData) {
                    // Map the role_name to a valid ENUM value
                    $actualRole = strtolower($roleData['role_name']);
                    // Map to valid ENUM values
                    if (in_array($actualRole, ['admin', 'developer', 'tester', 'user', 'creator'])) {
                        $role = $actualRole;
                    } else {
                        // For custom roles, use a default ENUM value ('user')
                        $role = 'user';
                    }
                }
            }

            // Why: Only Super Admin may create Admin accounts; new admins are never Super Admin.
            $actor = $this->validateToken();
            $wantSuper = !empty($data['is_super_admin'])
                && ($data['is_super_admin'] === true
                    || $data['is_super_admin'] === 1
                    || $data['is_super_admin'] === '1');
            $hierarchyErr = br_hierarchy_assign_role_error(
                $this->conn,
                $actor,
                (string) $role,
                $wantSuper
            );
            if ($hierarchyErr !== null) {
                $this->sendJsonResponse(403, $hierarchyErr);
                return;
            }
            // New accounts never inherit Super Admin on create — promote explicitly later.
            $wantSuper = false;

            // Why: Testers must be classified at creation — CODO (in-house workforce)
            // or Client (external, bug reporting only). Other roles never carry a type.
            $testerType = null;
            if ($role === 'tester') {
                $testerType = br_normalize_tester_type($data['tester_type'] ?? null);
                if ($testerType === null) {
                    $this->sendJsonResponse(422, "Please choose a tester type: CODO Tester or Client Tester.", [
                        'errors' => ['tester_type' => ['Tester type is required.']],
                    ]);
                    return;
                }
            }

            // Why: CODO Rules / Cursor Tips modes only apply to configurable roles; NULL keeps the role default.
            // create.php already requires USERS_CREATE, which covers choosing the initial access.
            $standardsModes = ['codo_rules_mode' => null, 'cursor_tips_mode' => null];
            if (br_standards_configurable($role, $testerType)) {
                foreach (array_keys($standardsModes) as $modeKey) {
                    if (!array_key_exists($modeKey, $data) || $data[$modeKey] === null || $data[$modeKey] === '') {
                        continue;
                    }
                    $mode = br_normalize_standards_mode($data[$modeKey]);
                    if ($mode === null) {
                        $this->sendJsonResponse(422, 'Choose Required, Optional or Hidden.', [
                            'errors' => [$modeKey => ['Invalid mode.']],
                        ]);
                        return;
                    }
                    $standardsModes[$modeKey] = $mode;
                }
            }

            /**
             * Why: Employees (developers + CODO testers) must complete statutory onboarding
             * and choose a password. Client testers/admins/creators get emailed credentials.
             */
            require_once __DIR__ . '/../../utils/user_onboarding.php';
            $onboardingModeOverride = null;
            if (br_onboarding_configurable($role, $roleId)
                && array_key_exists('onboarding_mode', $data)
                && $data['onboarding_mode'] !== null
                && $data['onboarding_mode'] !== '') {
                $onboardingModeOverride = br_normalize_onboarding_mode($data['onboarding_mode']);
                if ($onboardingModeOverride === null) {
                    $this->sendJsonResponse(422, 'Choose Required, Optional or Off for onboarding.', [
                        'errors' => ['onboarding_mode' => ['Invalid onboarding mode.']],
                    ]);
                    return;
                }
            }
            $onboardingMode = br_onboarding_resolve_mode($role, $roleId, $testerType, $onboardingModeOverride);
            $requiresOnboarding = $onboardingMode === BR_ONBOARDING_REQUIRED;
            $mustSetPassword = $requiresOnboarding;

            // Insert user
            br_ensure_tester_type_schema($this->conn);
            br_ensure_standards_schema($this->conn);
            br_ensure_onboarding_mode_schema($this->conn);
            $userCols = [];
            $ucRes = $this->conn->query("SHOW COLUMNS FROM users");
            if ($ucRes) {
                while ($row = $ucRes->fetch(PDO::FETCH_ASSOC)) {
                    $userCols[] = $row['Field'];
                }
            }
            $hasJoiningDateCol = in_array('joining_date', $userCols, true);
            $hasMustSetPasswordCol = in_array('must_set_password', $userCols, true);
            $hasOnboardingCompletedCol = in_array('onboarding_completed', $userCols, true);
            $hasSuperAdminCol = in_array('is_super_admin', $userCols, true);

            $insertCols = ['id', 'username', 'email', 'phone', 'password', 'role', 'role_id'];
            $insertVals = [$id, $username, $email, $phone, $hashedPassword, $role, $roleId];
            if ($hasSuperAdminCol) {
                $insertCols[] = 'is_super_admin';
                $insertVals[] = 0;
            }
            if (in_array('tester_type', $userCols, true)) {
                $insertCols[] = 'tester_type';
                $insertVals[] = $testerType;
            }
            if ($hasJoiningDateCol) {
                $insertCols[] = 'joining_date';
                $insertVals[] = $joiningDate;
            }
            foreach ($standardsModes as $modeKey => $modeValue) {
                if ($modeValue !== null && in_array($modeKey, $userCols, true)) {
                    $insertCols[] = $modeKey;
                    $insertVals[] = $modeValue;
                }
            }
            if ($onboardingModeOverride !== null && in_array('onboarding_mode', $userCols, true)) {
                $insertCols[] = 'onboarding_mode';
                $insertVals[] = $onboardingModeOverride;
            }
            if ($hasMustSetPasswordCol) {
                $insertCols[] = 'must_set_password';
                $insertVals[] = $mustSetPassword ? 1 : 0;
            }
            if ($hasOnboardingCompletedCol) {
                $insertCols[] = 'onboarding_completed';
                // Roles without onboarding skip the wizard — mark complete so guards never lock them.
                $insertVals[] = $requiresOnboarding ? 0 : 1;
            }
            $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
            $query = 'INSERT INTO users (' . implode(', ', $insertCols) . ') VALUES (' . $placeholders . ')';
            $stmt = $this->conn->prepare($query);
            $ok = $stmt->execute($insertVals);
            if (!$ok) {
                $errorInfo = $stmt->errorInfo();
                if (strpos($errorInfo[2], 'username') !== false) {
                    $this->sendJsonResponse(409, "Username already exists.");
                } elseif (strpos($errorInfo[2], 'email') !== false) {
                    $this->sendJsonResponse(409, "Email already exists.");
                } else {
                    $this->sendJsonResponse(500, "Failed to create user.");
                }
                return;
            }

            $actorForLog = null;
            try {
                $actorForLog = $this->validateTokenOptional();
            } catch (Throwable $e) {
                $actorForLog = null;
            }
            $actorId = (string) ($actorForLog->user_id ?? $id);
            $hasPhone = $phone !== null && trim((string) $phone) !== '';

            $responsePayload = [
                "id" => $id,
                "username" => $username,
                "email" => $email,
                "phone" => $phone,
                "role" => $role,
                "role_id" => $roleId,
                "tester_type" => $testerType,
                "codo_rules_mode" => br_standards_resolve($role, $testerType, $standardsModes['codo_rules_mode'], 'codo'),
                "cursor_tips_mode" => br_standards_resolve($role, $testerType, $standardsModes['cursor_tips_mode'], 'cursor_tips'),
                "onboarding_mode" => $onboardingMode,
                "onboarding_completed" => $requiresOnboarding ? 0 : 1,
                "joining_date" => $joiningDate,
                "email_status" => "queued",
                "whatsapp_status" => $hasPhone ? "queued" : "skipped",
            ];
            $message = $hasPhone
                ? "User '{$username}' created. Welcome email and WhatsApp are being sent."
                : "User '{$username}' created. Welcome email is being sent.";

            $utilsDir = __DIR__ . '/../../utils';

            /**
             * Why: SMTP, WhatsApp and admin push each take seconds. The account row is
             * already committed, so the admin gets an instant response and the welcome
             * channels run after the response is flushed. Failures are logged; the admin
             * can re-share access via "Generate dashboard link" on the user's page.
             */
            $this->sendJsonThen(function () use (
                $utilsDir, $id, $username, $email, $phone, $password, $role, $testerType, $actorId, $hasPhone,
                $standardsModes, $onboardingMode, $requiresOnboarding
            ) {
                $startedAt = microtime(true);

                try {
                    ActivityLogger::getInstance()->logUserCreated(
                        $actorId,
                        null,
                        $id,
                        $username,
                        [
                            'email' => $email,
                            'role' => $role,
                            'tester_type' => $testerType,
                            'phone' => $phone,
                            'codo_rules_mode' => $standardsModes['codo_rules_mode'],
                            'cursor_tips_mode' => $standardsModes['cursor_tips_mode'],
                            'onboarding_mode' => $onboardingMode,
                        ]
                    );
                } catch (Throwable $e) {
                    error_log("Failed to log user creation activity: " . $e->getMessage());
                }

                try {
                    require_once __DIR__ . '/../NotificationManager.php';
                    NotificationManager::getInstance()->notifyUserRegistered($id, $username, $id);
                } catch (Throwable $e) {
                    error_log("Failed to send new user notification: " . $e->getMessage());
                }

                $loginLink = '';
                try {
                    require_once $utilsDir . '/welcome_invite.php';
                    $loginLink = br_create_welcome_login_url($id, $username, $role);
                } catch (Throwable $e) {
                    error_log("Failed to create welcome login link: " . $e->getMessage());
                }

                $emailSent = false;
                try {
                    require_once $utilsDir . '/email.php';
                    $emailSent = (bool) sendWelcomeEmail($email, $username, $password, $role, $loginLink, $testerType, $requiresOnboarding);
                } catch (Throwable $e) {
                    error_log("Failed to send welcome email: " . $e->getMessage());
                }

                $whatsappSent = null;
                if ($hasPhone) {
                    try {
                        require_once $utilsDir . '/whatsapp.php';
                        $whatsappSent = (bool) sendWelcomeWhatsApp(
                            $phone,
                            $username,
                            $loginLink,
                            $email,
                            $password,
                            $role,
                            $testerType,
                            $requiresOnboarding
                        );
                    } catch (Throwable $e) {
                        $whatsappSent = false;
                        error_log("Failed to send welcome WhatsApp: " . $e->getMessage());
                    }
                }

                error_log(json_encode([
                    'event' => 'user.create.welcome',
                    'user_id' => $id,
                    'actor_id' => $actorId,
                    'email_sent' => $emailSent,
                    'whatsapp_sent' => $whatsappSent,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]));
            }, 201, $message, $responsePayload);        } catch (Exception $e) {
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }

    /**
     * Why: tester_type decides workforce access (BugUpdate, check-in, weekly
     * report, leave), so it follows the role: required when a user is (or
     * becomes) a tester, cleared for every other role, and only changeable by
     * admins / USERS_EDIT holders.
     *
     * @param string|null $newRole Normalised role from this request, or null if unchanged.
     * @return array{value: ?string}|null|false Column update, null for no change, false when a response was sent.
     */
    private function resolveTesterTypeUpdate(PDO $conn, string $userId, ?string $newRole, array $data)
    {
        $stmt = $conn->prepare('SELECT role, tester_type FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            return null;
        }

        $currentRole = strtolower((string) ($current['role'] ?? ''));
        $finalRole = $newRole !== null ? strtolower($newRole) : $currentRole;
        $provided = array_key_exists('tester_type', $data);

        if ($finalRole !== 'tester') {
            return ($current['tester_type'] ?? null) !== null ? ['value' => null] : null;
        }

        $currentType = br_normalize_tester_type($current['tester_type'] ?? null);
        $requestedType = $provided ? br_normalize_tester_type($data['tester_type']) : null;

        if ($provided && $requestedType === null) {
            $this->sendJsonResponse(422, 'Tester type must be CODO Tester or Client Tester.', [
                'errors' => ['tester_type' => ['Invalid tester type.']],
            ]);
            return false;
        }

        if (!$provided) {
            if ($currentRole !== 'tester' || $currentType === null) {
                $this->sendJsonResponse(422, 'Please choose a tester type: CODO Tester or Client Tester.', [
                    'errors' => ['tester_type' => ['Tester type is required.']],
                ]);
                return false;
            }
            return null;
        }

        if ($requestedType === $currentType && $currentRole === 'tester') {
            return null;
        }

        $actor = $this->validateToken();
        $isAdmin = isset($actor->role) && strtolower((string) $actor->role) === 'admin';
        $pm = PermissionManager::getInstance();
        if (!$isAdmin && !$pm->hasPermissionOrAdmin($actor->user_id ?? '', 'USERS_EDIT', $actor->role ?? null)) {
            $this->sendJsonResponse(403, 'USERS_EDIT permission required to change tester type');
            return false;
        }

        return ['value' => $requestedType];
    }

    /**
     * Why: Onboarding follows the role unless an admin overrides it (Required /
     * Optional / Off). A role or tester-type change drops a stale override back
     * to the new role's default. The dashboard lock (onboarding_completed) moves
     * with the effective mode: Required locks only people who never submitted;
     * Optional / Off release anyone waiting in the wizard.
     *
     * @param string|null $newRole Normalised role from this request, or null if unchanged.
     * @param int|null $newRoleId Role id from this request, or null if unchanged.
     * @param string|null|false $newTesterType New tester type, or false if unchanged.
     * @return array<string, mixed>|false Column => value updates, false when a response was sent.
     */
    private function resolveOnboardingModeUpdate(
        PDO $conn,
        string $userId,
        ?string $newRole,
        ?int $newRoleId,
        $newTesterType,
        array $data
    ) {
        $hasTesterType = br_ensure_tester_type_schema($conn);
        $hasModeCol = br_ensure_onboarding_mode_schema($conn);
        $cols = [];
        $res = $conn->query('SHOW COLUMNS FROM users');
        if ($res) {
            while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                $cols[] = $row['Field'];
            }
        }
        if (!in_array('onboarding_completed', $cols, true)) {
            return [];
        }
        $hasCompletedAt = in_array('onboarding_completed_at', $cols, true);
        $stmt = $conn->prepare(
            'SELECT role, role_id, onboarding_completed'
            . ($hasCompletedAt ? ', onboarding_completed_at' : '')
            . ($hasTesterType ? ', tester_type' : '')
            . ($hasModeCol ? ', onboarding_mode' : '')
            . ' FROM users WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$userId]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            return [];
        }

        $currentType = strtolower((string) $current['role']) === 'tester'
            ? (br_normalize_tester_type($current['tester_type'] ?? null) ?? BR_TESTER_TYPE_CLIENT)
            : null;
        $after = [
            'role' => $newRole ?? $current['role'],
            'role_id' => $newRoleId ?? $current['role_id'],
            'tester_type' => $newTesterType !== false ? $newTesterType : $currentType,
            'onboarding_mode' => $current['onboarding_mode'] ?? null,
        ];
        if (strtolower((string) $after['role']) !== 'tester') {
            $after['tester_type'] = null;
        }
        $audienceChanged = strtolower((string) $after['role']) !== strtolower((string) $current['role'])
            || $after['tester_type'] !== $currentType;

        $updates = [];
        if (array_key_exists('onboarding_mode', $data) && $data['onboarding_mode'] !== null && $data['onboarding_mode'] !== '') {
            $requested = br_normalize_onboarding_mode($data['onboarding_mode']);
            if ($requested === null) {
                $this->sendJsonResponse(422, 'Choose Required, Optional or Off for onboarding.', [
                    'errors' => ['onboarding_mode' => ['Invalid onboarding mode.']],
                ]);
                return false;
            }
            $after['onboarding_mode'] = br_onboarding_configurable($after['role'], $after['role_id'])
                ? $requested
                : null;
        } elseif ($audienceChanged) {
            $after['onboarding_mode'] = null;
        }
        if ($hasModeCol && ($after['onboarding_mode'] ?? null) !== ($current['onboarding_mode'] ?? null)) {
            $updates['onboarding_mode'] = $after['onboarding_mode'];
        }

        $previousMode = br_user_onboarding_mode(array_merge($current, ['tester_type' => $currentType]));
        $nextMode = br_user_onboarding_mode($after);
        if ($previousMode === $nextMode) {
            return $updates;
        }
        $submittedAt = $hasCompletedAt ? ($current['onboarding_completed_at'] ?? null) : null;
        if (empty($submittedAt) && $nextMode === BR_ONBOARDING_REQUIRED) {
            // Why: records saved before completed_at was stamped still count as submitted.
            try {
                $detailsStmt = $conn->prepare('SELECT 1 FROM user_onboarding_details WHERE user_id = ? LIMIT 1');
                $detailsStmt->execute([$userId]);
                if ($detailsStmt->fetchColumn()) {
                    $submittedAt = 'details-on-file';
                }
            } catch (Throwable $e) {
                // Table missing on old installs — treat as never submitted.
            }
        }
        $nextCompleted = br_onboarding_completed_after_mode_change(
            $previousMode,
            $nextMode,
            (int) ($current['onboarding_completed'] ?? 0),
            $submittedAt
        );
        if ($nextCompleted !== null) {
            $updates['onboarding_completed'] = $nextCompleted;
        }
        return $updates;
    }

    /**
     * Why: CODO Rules / Cursor Tips modes follow the role. They are kept only
     * for configurable roles (developer, creator, CODO tester) and cleared to
     * NULL (role default) when a user moves to any other role, so a stale
     * override never resurfaces after a later role change.
     *
     * @param string|null $newRole Normalised role from this request, or null if unchanged.
     * @param string|null|false $newTesterType New tester type, or false if unchanged.
     * @return array<string, ?string>|false Column => value updates, false when a response was sent.
     */
    private function resolveStandardsModesUpdate(PDO $conn, string $userId, ?string $newRole, $newTesterType, array $data)
    {
        if (!br_ensure_standards_schema($conn)) {
            return [];
        }
        $stmt = $conn->prepare('SELECT role, tester_type, codo_rules_mode, cursor_tips_mode FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) {
            return [];
        }
        $finalRole = strtolower($newRole ?? (string) $current['role']);
        $finalType = $newTesterType !== false
            ? $newTesterType
            : br_normalize_tester_type($current['tester_type'] ?? null);
        if ($finalRole !== 'tester') {
            $finalType = null;
        }

        $updates = [];
        if (!br_standards_configurable($finalRole, $finalType)) {
            foreach (['codo_rules_mode', 'cursor_tips_mode'] as $col) {
                if (($current[$col] ?? null) !== null) {
                    $updates[$col] = null;
                }
            }
            return $updates;
        }

        $currentType = strtolower((string) $current['role']) === 'tester'
            ? (br_normalize_tester_type($current['tester_type'] ?? null) ?? BR_TESTER_TYPE_CLIENT)
            : null;
        $audienceChanged = $finalRole !== strtolower((string) $current['role']) || $finalType !== $currentType;

        foreach (['codo_rules_mode', 'cursor_tips_mode'] as $col) {
            if (!array_key_exists($col, $data)) {
                // Why: a CODO tester's "required" must not silently follow them to Client Tester.
                if ($audienceChanged && ($current[$col] ?? null) !== null) {
                    $updates[$col] = null;
                }
                continue;
            }
            $mode = br_normalize_standards_mode($data[$col]);
            if ($mode === null) {
                $this->sendJsonResponse(422, 'Choose Required, Optional or Hidden.', [
                    'errors' => [$col => ['Invalid mode.']],
                ]);
                return false;
            }
            if ($mode !== ($current[$col] ?? null)) {
                $updates[$col] = $mode;
            }
        }
        return $updates;
    }

    /**
     * Why: DOB lives on user_onboarding_details (not users). Admins set it from Edit User
     * so Employee ID + BugDates birthdays work without forcing the onboarding wizard.
     */
    private function fetchUserDateOfBirth(PDO $conn, string $userId): ?string
    {
        try {
            $t = $conn->query("SHOW TABLES LIKE 'user_onboarding_details'");
            if (!$t || !$t->fetch(PDO::FETCH_NUM)) {
                return null;
            }
            $c = $conn->query("SHOW COLUMNS FROM user_onboarding_details LIKE 'date_of_birth'");
            if (!$c || !$c->fetch(PDO::FETCH_ASSOC)) {
                return null;
            }
            $stmt = $conn->prepare(
                'SELECT date_of_birth FROM user_onboarding_details WHERE user_id = ? LIMIT 1'
            );
            $stmt->execute([$userId]);
            $dob = $stmt->fetchColumn();
            if (!$dob) {
                return null;
            }
            $dob = substr((string) $dob, 0, 10);
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob) ? $dob : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * @return string|null Canonical YYYY-MM-DD, or null when clearing / empty
     */
    private function sanitizeAdminDateOfBirth($raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $value = trim((string) $raw);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new InvalidArgumentException('date_of_birth must be YYYY-MM-DD');
        }
        $parts = explode('-', $value);
        if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
            throw new InvalidArgumentException('date_of_birth is not a valid calendar date');
        }
        $ts = strtotime($value . ' 12:00:00');
        if ($ts === false) {
            throw new InvalidArgumentException('date_of_birth is not a valid calendar date');
        }
        $age = (int) floor((time() - $ts) / (365.25 * 24 * 60 * 60));
        if ($age < 14 || $age > 100) {
            throw new InvalidArgumentException('Date of birth must be a real past date (age 14–100)');
        }
        return $value;
    }

    /**
     * Upsert date_of_birth on user_onboarding_details (creates a minimal row when needed).
     */
    private function upsertUserDateOfBirth(PDO $conn, string $userId, ?string $dob): void
    {
        $t = $conn->query("SHOW TABLES LIKE 'user_onboarding_details'");
        if (!$t || !$t->fetch(PDO::FETCH_NUM)) {
            throw new RuntimeException('Onboarding details table is not available');
        }
        $c = $conn->query("SHOW COLUMNS FROM user_onboarding_details LIKE 'date_of_birth'");
        if (!$c || !$c->fetch(PDO::FETCH_ASSOC)) {
            throw new RuntimeException('date_of_birth column is not available');
        }
        $exists = $conn->prepare('SELECT 1 FROM user_onboarding_details WHERE user_id = ? LIMIT 1');
        $exists->execute([$userId]);
        if ($exists->fetchColumn()) {
            $stmt = $conn->prepare(
                'UPDATE user_onboarding_details SET date_of_birth = ? WHERE user_id = ?'
            );
            $stmt->execute([$dob, $userId]);
            return;
        }
        $stmt = $conn->prepare(
            'INSERT INTO user_onboarding_details (user_id, date_of_birth) VALUES (?, ?)'
        );
        $stmt->execute([$userId, $dob]);
    }

    public function updateUser($id, $data) {
        try {
            $conn = $this->getConnection();
            br_ensure_tester_type_schema($conn);
            $userCols = [];
            $ucRes = $conn->query("SHOW COLUMNS FROM users");
            if ($ucRes) {
                while ($row = $ucRes->fetch(PDO::FETCH_ASSOC)) {
                    $userCols[] = $row['Field'];
                }
            }
            $hasAccountActiveCol = in_array('account_active', $userCols, true);
            $hasJoiningDateCol = in_array('joining_date', $userCols, true);
            $hasSuperAdminCol = in_array('is_super_admin', $userCols, true);
            $actor = $this->validateToken();
            $touchingPrivileges = array_key_exists('role', $data)
                || array_key_exists('role_id', $data)
                || array_key_exists('tester_type', $data)
                || array_key_exists('codo_rules_mode', $data)
                || array_key_exists('cursor_tips_mode', $data)
                || array_key_exists('onboarding_mode', $data)
                || array_key_exists('is_super_admin', $data)
                || array_key_exists('account_active', $data);
            $manageErr = br_hierarchy_manage_admin_target_error(
                $conn,
                $actor,
                (string) $id,
                $touchingPrivileges
            );
            if ($manageErr !== null) {
                $this->sendJsonResponse(403, $manageErr);
                return;
            }

            $fields = [];
            $params = [];
            $deactivatingAccount = false;
            $reactivatingAccount = false;
            $testerTypeChanged = false;
            $testerTypeResult = null;
            $dobUpdated = false;
            $savedDateOfBirth = null;
            $superAdminFlagChanged = false;
            $nextSuperAdminFlag = null;
            if (isset($data['username'])) {
                $fields[] = "username = ?";
                $params[] = $data['username'];
            }
            if (isset($data['email'])) {
                $fields[] = "email = ?";
                $params[] = $data['email'];
            }
            if (isset($data['role'])) {
                // Map role to a valid ENUM value
                $role = $data['role'];
                $roleId = isset($data['role_id']) ? $data['role_id'] : null;
                
                // If role_id not provided, try to map from role string
                if (!$roleId && $role) {
                    $mapStmt = $conn->prepare("SELECT id, role_name FROM roles WHERE LOWER(role_name) = LOWER(?) LIMIT 1");
                    $mapStmt->execute([$role]);
                    $mappedRole = $mapStmt->fetch(PDO::FETCH_ASSOC);
                    if ($mappedRole) {
                        $roleId = $mappedRole['id'];
                    }
                }
                
                // Normalize role to a valid ENUM value if we have role_id
                if ($roleId) {
                    $roleStmt = $conn->prepare("SELECT role_name FROM roles WHERE id = ? LIMIT 1");
                    $roleStmt->execute([$roleId]);
                    $roleData = $roleStmt->fetch(PDO::FETCH_ASSOC);
                    if ($roleData) {
                        // Map the role_name to a valid ENUM value
                        $actualRole = strtolower($roleData['role_name']);
                        // Map to valid ENUM values
                        if (in_array($actualRole, ['admin', 'developer', 'tester', 'user', 'creator'])) {
                            $role = $actualRole;
                        } else {
                            // For custom roles, use a default ENUM value
                            $role = 'user';
                        }
                    }
                }

                $wantSuperOnRole = array_key_exists('is_super_admin', $data)
                    ? (!empty($data['is_super_admin'])
                        && ($data['is_super_admin'] === true
                            || $data['is_super_admin'] === 1
                            || $data['is_super_admin'] === '1'))
                    : br_user_is_super_admin($conn, (string) $id);
                $assignErr = br_hierarchy_assign_role_error(
                    $conn,
                    $actor,
                    (string) $role,
                    $wantSuperOnRole && br_role_is_admin_enum($role)
                );
                if ($assignErr !== null) {
                    $this->sendJsonResponse(403, $assignErr);
                    return;
                }
                // Demoting the last Super Admin is never allowed.
                if (
                    !br_role_is_admin_enum($role)
                    && br_user_is_super_admin($conn, (string) $id)
                    && br_count_super_admins($conn) <= 1
                ) {
                    $this->sendJsonResponse(403, 'Cannot demote the last Super Admin');
                    return;
                }
                
                $fields[] = "role = ?";
                $params[] = $role;
                
                // Also update role_id if we have it
                if ($roleId) {
                    $fields[] = "role_id = ?";
                    $params[] = $roleId;
                }
                // Clearing admin role clears Super Admin flag.
                if ($hasSuperAdminCol && !br_role_is_admin_enum($role) && !array_key_exists('is_super_admin', $data)) {
                    $fields[] = 'is_super_admin = ?';
                    $params[] = 0;
                    $superAdminFlagChanged = true;
                    $nextSuperAdminFlag = false;
                }
            } else if (isset($data['role_id'])) {
                // If only role_id is provided
                $roleId = $data['role_id'];
                if ($roleId) {
                    $fields[] = "role_id = ?";
                    $params[] = $roleId;
                }
            }

            if ($hasSuperAdminCol && array_key_exists('is_super_admin', $data)) {
                if (!br_actor_is_super_admin($conn, $actor)) {
                    $this->sendJsonResponse(403, 'Only a Super Admin can change Super Admin status');
                    return;
                }
                $v = $data['is_super_admin'];
                $nextFlag = ($v === true || $v === 1 || $v === '1' || $v === 'true') ? 1 : 0;
                $wasSuper = br_user_is_super_admin($conn, (string) $id);
                if ($nextFlag === 0 && $wasSuper && br_count_super_admins($conn) <= 1) {
                    $this->sendJsonResponse(403, 'Cannot remove the last Super Admin');
                    return;
                }
                if ($nextFlag === 1) {
                    $targetFlags = br_fetch_user_admin_flags($conn, (string) $id);
                    $effectiveRole = isset($data['role'])
                        ? strtolower((string) $role)
                        : ($targetFlags['role'] ?? null);
                    if (!br_role_is_admin_enum($effectiveRole)) {
                        $this->sendJsonResponse(400, 'Super Admin requires the Admin role');
                        return;
                    }
                }
                $fields[] = 'is_super_admin = ?';
                $params[] = $nextFlag;
                $superAdminFlagChanged = true;
                $nextSuperAdminFlag = $nextFlag === 1;
            }

            if (in_array('tester_type', $userCols, true)) {
                $testerTypeResult = $this->resolveTesterTypeUpdate(
                    $conn,
                    (string) $id,
                    isset($data['role']) ? (string) $role : null,
                    $data
                );
                if ($testerTypeResult === false) {
                    return;
                }
                if (is_array($testerTypeResult)) {
                    $fields[] = 'tester_type = ?';
                    $params[] = $testerTypeResult['value'];
                    $testerTypeChanged = true;
                }
            }

            $standardsUpdates = $this->resolveStandardsModesUpdate(
                $conn,
                (string) $id,
                isset($data['role']) ? (string) $role : null,
                $testerTypeChanged ? $testerTypeResult['value'] : false,
                $data
            );
            if ($standardsUpdates === false) {
                return;
            }
            foreach ($standardsUpdates as $modeCol => $modeValue) {
                $fields[] = "{$modeCol} = ?";
                $params[] = $modeValue;
            }

            $onboardingUpdates = $this->resolveOnboardingModeUpdate(
                $conn,
                (string) $id,
                isset($data['role']) ? (string) $role : null,
                isset($roleId) && $roleId ? (int) $roleId : null,
                $testerTypeChanged ? $testerTypeResult['value'] : false,
                $data
            );
            if ($onboardingUpdates === false) {
                return;
            }
            foreach ($onboardingUpdates as $onboardingCol => $onboardingValue) {
                $fields[] = "{$onboardingCol} = ?";
                $params[] = $onboardingValue;
            }

            if (isset($data['phone'])) {
                // Check for duplicate phone (exclude current user)
                $stmt = $conn->prepare("SELECT id FROM users WHERE phone = ? AND id != ?");
                $stmt->execute([$data['phone'], $id]);
                if ($stmt->rowCount() > 0) {
                    $this->sendJsonResponse(409, "Phone number already exists for another user.");
                    return;
                }
                $fields[] = "phone = ?";
                $params[] = $data['phone'];
            }

            if (array_key_exists('account_active', $data) && $hasAccountActiveCol) {
                $pm = PermissionManager::getInstance();
                if (!$pm->hasPermissionOrAdmin($actor->user_id ?? '', 'USERS_EDIT', $actor->role ?? null)) {
                    $this->sendJsonResponse(403, "USERS_EDIT permission required to change account status");
                    return;
                }
                if (isset($actor->user_id) && $actor->user_id === $id) {
                    $this->sendJsonResponse(400, "You cannot change your own account status from here");
                    return;
                }
                $targetSelect = $hasSuperAdminCol
                    ? 'SELECT role, account_active, is_super_admin FROM users WHERE id = ? LIMIT 1'
                    : 'SELECT role, account_active, 0 AS is_super_admin FROM users WHERE id = ? LIMIT 1';
                $targetStmt = $conn->prepare($targetSelect);
                $targetStmt->execute([$id]);
                $targetRow = $targetStmt->fetch(PDO::FETCH_ASSOC);
                if (!$targetRow) {
                    $this->sendJsonResponse(404, "User not found");
                    return;
                }
                $v = $data['account_active'];
                $activeVal = ($v === true || $v === 1 || $v === '1' || $v === 'true') ? 1 : 0;
                $targetIsAdmin = isset($targetRow['role']) && strtolower((string) $targetRow['role']) === 'admin';
                $targetIsSuper = (int) ($targetRow['is_super_admin'] ?? 0) === 1;
                $actorIsSuper = br_actor_is_super_admin($conn, $actor);
                if ($activeVal === 0 && $targetIsSuper) {
                    $this->sendJsonResponse(403, 'Cannot deactivate Super Admin accounts');
                    return;
                }
                if ($activeVal === 0 && $targetIsAdmin && !$actorIsSuper) {
                    $this->sendJsonResponse(403, 'Only a Super Admin can deactivate Admin accounts');
                    return;
                }
                $wasActive = !array_key_exists('account_active', $targetRow)
                    || $targetRow['account_active'] === null
                    || (int) $targetRow['account_active'] === 1;
                $fields[] = "account_active = ?";
                $params[] = $activeVal;
                if ($activeVal === 0 && $wasActive) {
                    $deactivatingAccount = true;
                } elseif ($activeVal === 1 && !$wasActive) {
                    $reactivatingAccount = true;
                }
                if (in_array('employment_status', $userCols, true) && !array_key_exists('employment_status', $data)) {
                    $fields[] = 'employment_status = ?';
                    $params[] = $activeVal === 1 ? 'active' : 'inactive';
                }
            }

            if (array_key_exists('joining_date', $data) && $hasJoiningDateCol) {
                $actor = $this->validateToken();
                if (!isset($actor->role) || strtolower((string)$actor->role) !== 'admin') {
                    $this->sendJsonResponse(403, "Only administrators can set joining date");
                    return;
                }
                $jd = $data['joining_date'];
                if ($jd === null || $jd === '') {
                    $fields[] = "joining_date = ?";
                    $params[] = null;
                } else {
                    $jd = trim((string)$jd);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $jd)) {
                        $this->sendJsonResponse(400, "joining_date must be YYYY-MM-DD");
                        return;
                    }
                    $fields[] = "joining_date = ?";
                    $params[] = $jd;
                }
            }

            // Admin HR employment profile fields
            $hrKeys = [
                'employee_code',
                'job_title',
                'job_level',
                'department',
                'reports_to_user_id',
                'contract_type',
                'offer_letter_issued',
                'offer_letter_shared_date',
                'probation_end_date',
                'employment_status',
                'regenerate_employee_code',
                'date_of_birth',
            ];
            $wantsHr = false;
            foreach ($hrKeys as $hk) {
                if (array_key_exists($hk, $data)) {
                    $wantsHr = true;
                    break;
                }
            }
            if ($wantsHr) {
                $actor = $this->validateToken();
                $pm = PermissionManager::getInstance();
                $isAdmin = isset($actor->role) && strtolower((string) $actor->role) === 'admin';
                if (
                    !$isAdmin
                    && !$pm->hasPermissionOrAdmin($actor->user_id ?? '', 'USERS_EDIT', $actor->role ?? null)
                ) {
                    $this->sendJsonResponse(403, "USERS_EDIT permission required to update HR fields");
                    return;
                }
            }

            // Why: Persist DOB before employee_code ensure/regenerate so cipher can use it.
            if (array_key_exists('date_of_birth', $data)) {
                try {
                    $savedDateOfBirth = $this->sanitizeAdminDateOfBirth($data['date_of_birth']);
                    $this->upsertUserDateOfBirth($conn, (string) $id, $savedDateOfBirth);
                    $dobUpdated = true;
                } catch (InvalidArgumentException $e) {
                    $this->sendJsonResponse(400, $e->getMessage());
                    return;
                } catch (Throwable $e) {
                    error_log('updateUser date_of_birth: ' . $e->getMessage());
                    $this->sendJsonResponse(500, 'Failed to save date of birth');
                    return;
                }
            }

            if (array_key_exists('job_title', $data) && in_array('job_title', $userCols, true)) {
                $jt = $data['job_title'];
                $fields[] = 'job_title = ?';
                $params[] = ($jt === null || $jt === '')
                    ? null
                    : substr(strip_tags(trim((string) $jt)), 0, 200);
            }
            if (array_key_exists('job_level', $data) && in_array('job_level', $userCols, true)) {
                $jl = $data['job_level'];
                $fields[] = 'job_level = ?';
                $params[] = ($jl === null || $jl === '')
                    ? null
                    : substr(strip_tags(trim((string) $jl)), 0, 80);
            }
            if (array_key_exists('department', $data) && in_array('department', $userCols, true)) {
                $dep = $data['department'];
                $fields[] = 'department = ?';
                $params[] = ($dep === null || $dep === '')
                    ? null
                    : substr(strip_tags(trim((string) $dep)), 0, 150);
            }
            if (array_key_exists('reports_to_user_id', $data) && in_array('reports_to_user_id', $userCols, true)) {
                $mgr = $data['reports_to_user_id'];
                if ($mgr === null || $mgr === '') {
                    $fields[] = 'reports_to_user_id = ?';
                    $params[] = null;
                } else {
                    $mgr = trim((string) $mgr);
                    if ($mgr === $id) {
                        $this->sendJsonResponse(400, "User cannot report to themselves");
                        return;
                    }
                    $mgrStmt = $conn->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
                    $mgrStmt->execute([$mgr]);
                    if (!$mgrStmt->fetchColumn()) {
                        $this->sendJsonResponse(400, "reports_to_user_id must reference an existing user");
                        return;
                    }
                    $fields[] = 'reports_to_user_id = ?';
                    $params[] = $mgr;
                }
            }
            if (array_key_exists('contract_type', $data) && in_array('contract_type', $userCols, true)) {
                $ct = $data['contract_type'];
                if ($ct === null || $ct === '') {
                    $fields[] = 'contract_type = ?';
                    $params[] = null;
                } else {
                    $ct = strtolower(trim((string) $ct));
                    $allowedCt = ['full_time', 'remote', 'part_time', 'contract', 'intern', 'probation', 'freelancer', 'other'];
                    if (!in_array($ct, $allowedCt, true)) {
                        $this->sendJsonResponse(400, "Invalid contract_type");
                        return;
                    }
                    $fields[] = 'contract_type = ?';
                    $params[] = $ct;
                }
            }
            if (array_key_exists('offer_letter_issued', $data) && in_array('offer_letter_issued', $userCols, true)) {
                $v = $data['offer_letter_issued'];
                $fields[] = 'offer_letter_issued = ?';
                $params[] = ($v === true || $v === 1 || $v === '1' || $v === 'true' || $v === 'yes') ? 1 : 0;
            }
            if (array_key_exists('offer_letter_shared_date', $data) && in_array('offer_letter_shared_date', $userCols, true)) {
                $osd = $data['offer_letter_shared_date'];
                if ($osd === null || $osd === '') {
                    $fields[] = 'offer_letter_shared_date = ?';
                    $params[] = null;
                } else {
                    $osd = trim((string) $osd);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $osd)) {
                        $this->sendJsonResponse(400, "offer_letter_shared_date must be YYYY-MM-DD");
                        return;
                    }
                    $fields[] = 'offer_letter_shared_date = ?';
                    $params[] = $osd;
                }
            }
            if (array_key_exists('probation_end_date', $data) && in_array('probation_end_date', $userCols, true)) {
                $ped = $data['probation_end_date'];
                if ($ped === null || $ped === '') {
                    $fields[] = 'probation_end_date = ?';
                    $params[] = null;
                } else {
                    $ped = trim((string) $ped);
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ped)) {
                        $this->sendJsonResponse(400, "probation_end_date must be YYYY-MM-DD");
                        return;
                    }
                    $fields[] = 'probation_end_date = ?';
                    $params[] = $ped;
                }
            }
            if (array_key_exists('employment_status', $data) && in_array('employment_status', $userCols, true)) {
                $es = strtolower(trim((string) $data['employment_status']));
                if (!in_array($es, ['active', 'inactive'], true)) {
                    $this->sendJsonResponse(400, "employment_status must be active or inactive");
                    return;
                }
                $fields[] = 'employment_status = ?';
                $params[] = $es;
                if ($hasAccountActiveCol && !array_key_exists('account_active', $data)) {
                    $nextActive = $es === 'active' ? 1 : 0;
                    $prevActiveStmt = $conn->prepare('SELECT account_active FROM users WHERE id = ? LIMIT 1');
                    $prevActiveStmt->execute([$id]);
                    $prevActive = $prevActiveStmt->fetchColumn();
                    $wasActive = $prevActive === false || $prevActive === null || (int) $prevActive === 1;
                    $fields[] = 'account_active = ?';
                    $params[] = $nextActive;
                    if ($nextActive === 0 && $wasActive && $prevActive !== false) {
                        $deactivatingAccount = true;
                    } elseif ($nextActive === 1 && $prevActive !== false && (int) $prevActive !== 1) {
                        $reactivatingAccount = true;
                    }
                }
            }
            if (array_key_exists('employee_code', $data) && in_array('employee_code', $userCols, true)) {
                $rawCode = $data['employee_code'];
                if ($rawCode === null || $rawCode === '') {
                    $fields[] = 'employee_code = ?';
                    $params[] = null;
                } else {
                    $norm = br_normalize_employee_code((string) $rawCode);
                    if ($norm === null) {
                        $this->sendJsonResponse(
                            400,
                            "employee_code must look like CODO-XXXX-XXXX (optional -A suffix)"
                        );
                        return;
                    }
                    if (br_employee_code_exists($conn, $norm, $id)) {
                        $this->sendJsonResponse(409, "employee_code already in use");
                        return;
                    }
                    $fields[] = 'employee_code = ?';
                    $params[] = $norm;
                }
            }

            // Why: Admin Edit User uploads a cropped photo; update.php stores the file
            // and passes a relative uploads/ path — never accept absolute / remote URLs.
            if (array_key_exists('avatar', $data) && is_string($data['avatar'])) {
                $avatarPath = trim($data['avatar']);
                if ($avatarPath === '') {
                    $this->sendJsonResponse(400, 'avatar path is empty');
                    return;
                }
                if (!preg_match('#^uploads/profile_pictures/[A-Za-z0-9._-]+$#', $avatarPath)) {
                    $this->sendJsonResponse(400, 'Invalid avatar path');
                    return;
                }
                $writeCols = br_user_avatar_write_cols($userCols);
                if (count($writeCols) === 0) {
                    $this->sendJsonResponse(
                        500,
                        'Avatar column missing — run migration 064_users_avatar.sql'
                    );
                    return;
                }
                foreach ($writeCols as $col) {
                    $fields[] = "`{$col}` = ?";
                    $params[] = $avatarPath;
                }
            }

            $shouldRegenerate = !empty($data['regenerate_employee_code']);

            if (empty($fields) && !$shouldRegenerate && !$dobUpdated) {
                $this->sendJsonResponse(400, "No fields to update");
                return;
            }

            if (!empty($fields)) {
                $params[] = $id;
                $sql = "UPDATE users SET " . implode(", ", $fields) . " WHERE id = ?";
                $stmt = $conn->prepare($sql);
                if (!$stmt->execute($params)) {
                    $this->sendJsonResponse(500, "Failed to update user");
                    return;
                }
                if ($deactivatingAccount || $reactivatingAccount) {
                    require_once __DIR__ . '/../../utils/user_account_status_history.php';
                    require_once __DIR__ . '/../../utils/inactive_account_channels.php';
                    $prevActiveForLog = $deactivatingAccount ? 1 : 0;
                    $nextActiveForLog = $reactivatingAccount ? 1 : 0;
                    br_log_user_account_status_change(
                        $conn,
                        (string) $id,
                        $reactivatingAccount ? 'activate' : 'deactivate',
                        $prevActiveForLog,
                        $nextActiveForLog,
                        isset($actor->user_id) ? (string) $actor->user_id : null
                    );
                    if ($deactivatingAccount) {
                        br_revoke_channels_for_inactive_user($conn, (string) $id);
                    } else {
                        br_restore_push_after_reactivation($conn, (string) $id);
                    }
                }
            }

            if ($superAdminFlagChanged && $nextSuperAdminFlag !== null) {
                br_sync_super_admin_permission($conn, (string) $id, (bool) $nextSuperAdminFlag);
            }

            if ($shouldRegenerate && in_array('employee_code', $userCols, true)) {
                $newCode = br_regenerate_employee_code($conn, $id);
                if ($newCode === null) {
                    $pre = br_employee_code_prerequisites($conn, $id);
                    $this->sendJsonResponse(
                        400,
                        $pre['message'] ?? 'Cannot regenerate employee_code — joining_date and date_of_birth are required'
                    );
                    return;
                }
            } elseif (in_array('employee_code', $userCols, true)) {
                // Auto-fill when empty after joining_date / HR updates
                try {
                    br_ensure_employee_code($conn, $id);
                } catch (Exception $e) {
                    error_log('ensure employee_code: ' . $e->getMessage());
                }
            }

            {

                // Log user update activity
                try {
                    // Get current user info for logging
                    $currentUser = $this->conn->prepare("SELECT username FROM users WHERE id = ?");
                    $currentUser->execute([$id]);
                    $user = $currentUser->fetch(PDO::FETCH_ASSOC);
                    
                    $actorForLog = $this->validateTokenOptional();
                    $logDetails = [
                        'updated_fields' => array_keys($data),
                        'role' => $data['role'] ?? null,
                    ];
                    if ($testerTypeChanged) {
                        $logDetails['tester_type'] = $testerTypeResult['value'];
                    }
                    foreach ($standardsUpdates as $modeCol => $modeValue) {
                        $logDetails[$modeCol] = $modeValue ?? 'role_default';
                    }
                    $logger = ActivityLogger::getInstance();
                    $logger->logUserUpdated(
                        (string) ($actorForLog->user_id ?? $id),
                        null, // No specific project for user updates
                        $id, // The updated user's ID
                        $user['username'],
                        $logDetails
                    );
                } catch (Exception $e) {
                    error_log("Failed to log user update activity: " . $e->getMessage());
                }
                
                // Fetch and return the updated user data
                $selectParts = [
                    'id',
                    'username',
                    'email',
                    'phone',
                    'role',
                    'role_id',
                    'created_at',
                    'updated_at',
                    'last_active_at',
                ];
                if ($hasAccountActiveCol) {
                    $selectParts[] = 'account_active';
                }
                if ($hasSuperAdminCol) {
                    $selectParts[] = 'is_super_admin';
                }
                if ($hasJoiningDateCol) {
                    $selectParts[] = 'joining_date';
                }
                if (in_array('tester_type', $userCols, true)) {
                    $selectParts[] = 'tester_type';
                }
                if (br_ensure_standards_schema($conn)) {
                    $selectParts[] = 'codo_rules_mode';
                    $selectParts[] = 'cursor_tips_mode';
                }
                if (br_ensure_onboarding_mode_schema($conn)) {
                    $selectParts[] = 'onboarding_mode';
                }
                if (in_array('onboarding_completed', $userCols, true)) {
                    $selectParts[] = 'onboarding_completed';
                }
                $selectParts = br_user_avatar_select_cols($selectParts, $userCols);
                $selectParts = br_user_hr_select_cols($selectParts, $userCols);
                $selectSql = implode(",\n                        ", $selectParts) . ",
                        COALESCE(
                            (SELECT username FROM users WHERE id = ?),
                            username
                        ) as name";
                $fetchStmt = $conn->prepare("
                    SELECT 
                        {$selectSql}
                    FROM users 
                    WHERE id = ?
                ");
                $fetchStmt->execute([$id, $id]);
                $updatedUser = $fetchStmt->fetch(PDO::FETCH_ASSOC);
                
                if ($updatedUser) {
                    $updatedUser = br_user_row_with_onboarding_mode(br_user_row_with_standards($updatedUser));
                    if (array_key_exists('onboarding_completed', $updatedUser)) {
                        $updatedUser['onboarding_completed'] = (int) $updatedUser['onboarding_completed'];
                    }
                    if (array_key_exists('is_super_admin', $updatedUser)) {
                        $updatedUser['is_super_admin'] = (int) $updatedUser['is_super_admin'];
                    }
                    $updatedUser = br_user_with_resolved_avatar($updatedUser);
                    $updatedUser = br_user_with_reports_to_name($conn, $updatedUser);
                    // Why: Admins edit DOB here — echo it back so the dialog + User Details stay in sync.
                    $updatedUser['date_of_birth'] = $dobUpdated
                        ? $savedDateOfBirth
                        : $this->fetchUserDateOfBirth($conn, (string) $id);
                    $this->sendJsonResponse(
                        200,
                        "User updated successfully",
                        $updatedUser
                    );
                } else {
                    $this->sendJsonResponse(200, "User updated successfully");
                }
            }
        } catch (Exception $e) {
            $this->sendJsonResponse(500, "Server error: " . $e->getMessage());
        }
    }

    public function getActiveHours($userId, $period = 'daily', $date = null) {
        try {
            if (!$userId || !$this->utils->isValidUUID($userId)) {
                $this->sendJsonResponse(400, "Invalid user ID format");
                return;
            }

            ActivitySessionsSchema::ensureSchema($this->conn);
            $data = ActiveHoursCalculator::compute($this->conn, $userId, $period, $date);

            header('Cache-Control: private, no-cache');
            header('Vary: Authorization');
            $this->sendJsonResponse(200, "Active hours retrieved successfully", $data);
        } catch (Exception $e) {
            error_log("Error in getActiveHours: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    /**
     * Admin-only activity snapshot for a single user (today's work + recent bugs/fixes/updates).
     */
    public function getActivitySnapshot($userId) {
        try {
            try {
                $decoded = $this->validateToken();
            } catch (Exception $e) {
                error_log("Token validation failed: " . $e->getMessage());
                $this->sendJsonResponse(401, "Authentication failed");
                return;
            }

            if (!$decoded || strtolower((string)($decoded->role ?? '')) !== 'admin') {
                $this->sendJsonResponse(403, "Only administrators can view activity snapshots");
                return;
            }

            if (!$this->conn) {
                $this->sendJsonResponse(500, "Database connection failed");
                return;
            }

            if (!$userId || !$this->utils->isValidUUID($userId)) {
                $this->sendJsonResponse(400, "Invalid user ID format");
                return;
            }

            $cols = [];
            $res = $this->conn->query("SHOW COLUMNS FROM users");
            if ($res) {
                while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                    $cols[] = $row['Field'];
                }
            }
            $hasLastActive = in_array('last_active_at', $cols, true);

            $select = ['id', 'username', 'email', 'role', 'role_id'];
            if ($hasLastActive) {
                $select[] = 'last_active_at';
                $select[] = "(CASE WHEN last_active_at IS NULL THEN 'offline' WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 120 THEN 'active' WHEN TIMESTAMPDIFF(SECOND, last_active_at, NOW()) < 900 THEN 'idle' ELSE 'offline' END) as status";
            } else {
                $select[] = "'offline' as status";
            }

            $stmt = $this->conn->prepare("SELECT " . implode(', ', $select) . " FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                $this->sendJsonResponse(404, "User not found");
                return;
            }
            $user['name'] = $user['username'];

            $checkInTime = null;
            $todayHours = 0.0;
            $breakMinutes = 0;
            $checkoutTime = null;
            $work = null;
            $workHistory = [];

            try {
                $wsColumns = [];
                $colRes = $this->conn->query("SHOW COLUMNS FROM work_submissions");
                if ($colRes) {
                    while ($colRow = $colRes->fetch(PDO::FETCH_ASSOC)) {
                        $wsColumns[] = $colRow['Field'];
                    }
                }

                if (!empty($wsColumns)) {
                    $hasTotalBreakMinutes = in_array('total_break_minutes', $wsColumns, true);
                    $hasCheckIn = in_array('check_in_time', $wsColumns, true);
                    $hasPlannedWork = in_array('planned_work', $wsColumns, true);
                    $hasPlannedWorkStatus = in_array('planned_work_status', $wsColumns, true);
                    $hasPlannedWorkNotes = in_array('planned_work_notes', $wsColumns, true);
                    $hasPlannedProjects = in_array('planned_projects', $wsColumns, true);
                    $hasProjectUpdates = in_array('project_updates', $wsColumns, true);

                    $selectFields = [
                        'id',
                        'user_id',
                        'submission_date',
                        'hours_today',
                        'updated_at',
                        'created_at',
                        'completed_tasks',
                        'pending_tasks',
                        'ongoing_tasks',
                        'notes',
                        'start_time',
                    ];
                    if ($hasCheckIn) $selectFields[] = 'check_in_time';
                    if ($hasTotalBreakMinutes) $selectFields[] = 'total_break_minutes';
                    if ($hasPlannedWork) $selectFields[] = 'planned_work';
                    if ($hasPlannedWorkStatus) $selectFields[] = 'planned_work_status';
                    if ($hasPlannedWorkNotes) $selectFields[] = 'planned_work_notes';
                    if ($hasPlannedProjects) $selectFields[] = 'planned_projects';
                    if ($hasProjectUpdates) $selectFields[] = 'project_updates';

                    $splitLines = function ($text) {
                        $lines = [];
                        foreach (explode("\n", (string)$text) as $line) {
                            $line = trim($line);
                            if ($line === '' || preg_match('/^\[BREAK\]/i', $line)) continue;
                            if (stripos($line, '[OVERTIME APPROVAL REQUEST]') === 0) continue;
                            $lines[] = $line;
                        }
                        return $lines;
                    };

                    $parseProjectIds = function ($raw) {
                        if ($raw === null || $raw === '') {
                            return [];
                        }
                        if (is_array($raw)) {
                            return array_values(array_filter(array_map('strval', $raw)));
                        }
                        $decoded = json_decode((string)$raw, true);
                        if (is_array($decoded)) {
                            return array_values(array_filter(array_map('strval', $decoded)));
                        }
                        $trimmed = trim((string)$raw);
                        return $trimmed !== '' ? [$trimmed] : [];
                    };

                    // Today + previous days (newest first). Cap keeps payload reasonable for long tenure.
                    $wsStmt = $this->conn->prepare(
                        'SELECT ' . implode(', ', $selectFields) . '
                         FROM work_submissions
                         WHERE user_id = ?
                         ORDER BY submission_date DESC, id DESC
                         LIMIT 120'
                    );
                    $wsStmt->execute([$userId]);
                    $submissions = $wsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

                    $allProjectIds = [];
                    foreach ($submissions as $row) {
                        if (!$hasPlannedProjects) {
                            break;
                        }
                        foreach ($parseProjectIds($row['planned_projects'] ?? null) as $pid) {
                            $allProjectIds[$pid] = true;
                        }
                    }

                    $projectNameMap = [];
                    if (!empty($allProjectIds)) {
                        $ids = array_keys($allProjectIds);
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        $pStmt = $this->conn->prepare("SELECT id, name FROM projects WHERE id IN ($placeholders)");
                        $pStmt->execute($ids);
                        foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $pRow) {
                            $projectNameMap[(string)$pRow['id']] = $pRow['name'];
                        }
                    }

                    $todayDate = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

                    foreach ($submissions as $submission) {
                        $submissionDate = (string)($submission['submission_date'] ?? '');
                        $projectIds = $hasPlannedProjects
                            ? $parseProjectIds($submission['planned_projects'] ?? null)
                            : [];
                        $projectNames = [];
                        foreach ($projectIds as $pid) {
                            if (isset($projectNameMap[$pid])) {
                                $projectNames[] = $projectNameMap[$pid];
                            }
                        }

                        $completedLines = $splitLines($submission['completed_tasks'] ?? '');
                        $pendingLines = $splitLines($submission['pending_tasks'] ?? '');
                        $ongoingLines = $splitLines($submission['ongoing_tasks'] ?? '');
                        $upcomingLines = $splitLines($submission['notes'] ?? '');

                        $projectUpdates = [];
                        if ($hasProjectUpdates && !empty($submission['project_updates'])) {
                            $decodedUpdates = json_decode($submission['project_updates'], true);
                            if (is_array($decodedUpdates)) {
                                foreach ($decodedUpdates as $pu) {
                                    $pid = (string)($pu['project_id'] ?? $pu['id'] ?? '');
                                    $projectUpdates[] = [
                                        'project_id' => $pid,
                                        'project_name' => $projectNameMap[$pid] ?? ($pu['project_name'] ?? null),
                                        'update' => $pu['update'] ?? $pu['text'] ?? $pu['notes'] ?? '',
                                    ];
                                }
                            }
                        }

                        $rowCheckIn = $hasCheckIn ? ($submission['check_in_time'] ?? null) : null;
                        $rowHours = (float)($submission['hours_today'] ?? 0);
                        $rowBreak = $hasTotalBreakMinutes ? (int)($submission['total_break_minutes'] ?? 0) : 0;
                        $plannedWork = $hasPlannedWork ? ($submission['planned_work'] ?? null) : null;
                        $plannedWorkNotes = $hasPlannedWorkNotes ? ($submission['planned_work_notes'] ?? null) : null;
                        $plannedWorkStatus = $hasPlannedWorkStatus ? ($submission['planned_work_status'] ?? null) : null;

                        $hasPlannedOrNotes = !empty($projectNames)
                            || trim((string)$plannedWork) !== ''
                            || trim((string)$plannedWorkNotes) !== ''
                            || !empty($upcomingLines)
                            || !empty($projectUpdates);

                        // Keep days that have check-in / hours / tasks / planned content
                        $hasAnySignal = $hasPlannedOrNotes
                            || !empty($rowCheckIn)
                            || $rowHours > 0
                            || $rowBreak > 0
                            || !empty($completedLines)
                            || !empty($pendingLines)
                            || !empty($ongoingLines);

                        if (!$hasAnySignal) {
                            continue;
                        }

                        $dayEntry = [
                            'id' => isset($submission['id']) ? (int)$submission['id'] : null,
                            'submission_date' => $submissionDate,
                            'is_today' => ($submissionDate === $todayDate),
                            'check_in_time' => $rowCheckIn,
                            'hours_today' => $rowHours,
                            'break_minutes' => $rowBreak,
                            'start_time' => $submission['start_time'] ?? null,
                            'planned_work' => $plannedWork,
                            'planned_work_status' => $plannedWorkStatus,
                            'planned_work_notes' => $plannedWorkNotes,
                            'planned_projects' => $projectIds,
                            'project_names' => $projectNames,
                            'project_updates' => $projectUpdates,
                            'notes' => $submission['notes'] ?? '',
                            'tasks' => [
                                'completed' => $completedLines,
                                'pending' => $pendingLines,
                                'ongoing' => $ongoingLines,
                                'upcoming' => $upcomingLines,
                            ],
                        ];

                        if ($submissionDate === $todayDate && $work === null) {
                            $checkInTime = $rowCheckIn;
                            $todayHours = $rowHours;
                            $breakMinutes = $rowBreak;

                            $hasWorkUpdate = $todayHours > 0
                                || $breakMinutes > 0
                                || trim((string)($submission['completed_tasks'] ?? '')) !== ''
                                || trim((string)($submission['pending_tasks'] ?? '')) !== ''
                                || trim((string)($submission['ongoing_tasks'] ?? '')) !== ''
                                || trim((string)($submission['notes'] ?? '')) !== '';

                            if ($hasWorkUpdate && !empty($submission['updated_at'])) {
                                $updatedAt = strtotime($submission['updated_at']);
                                $checkInAt = !empty($checkInTime) ? strtotime($checkInTime) : null;
                                if ($updatedAt && (!$checkInAt || $updatedAt > ($checkInAt + 60))) {
                                    $checkoutTime = $submission['updated_at'];
                                }
                            }

                            $work = array_merge($dayEntry, [
                                'checkout_time' => $checkoutTime,
                                'completed_tasks' => $submission['completed_tasks'] ?? '',
                                'pending_tasks' => $submission['pending_tasks'] ?? '',
                                'ongoing_tasks' => $submission['ongoing_tasks'] ?? '',
                            ]);
                        }

                        // History: days that actually have planned projects / notes (today + previous)
                        if ($hasPlannedOrNotes) {
                            $workHistory[] = [
                                'id' => $dayEntry['id'],
                                'submission_date' => $submissionDate,
                                'is_today' => $dayEntry['is_today'],
                                'check_in_time' => $rowCheckIn,
                                'hours_today' => $rowHours,
                                'planned_work' => $plannedWork,
                                'planned_work_status' => $plannedWorkStatus,
                                'planned_work_notes' => $plannedWorkNotes,
                                'planned_projects' => $projectIds,
                                'project_names' => $projectNames,
                                'notes' => $submission['notes'] ?? '',
                                'tasks' => [
                                    'upcoming' => $upcomingLines,
                                ],
                            ];
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('getActivitySnapshot work lookup skipped: ' . $e->getMessage());
            }

            $user['check_in_time'] = $checkInTime;
            $user['checked_in_today'] = !empty($checkInTime);
            $user['today_hours_worked'] = $todayHours;
            $user['today_break_minutes'] = $breakMinutes;
            $user['checkout_time'] = $checkoutTime;

            $bugs = [];
            $fixes = [];
            $updates = [];
            $bugCount = 0;
            $fixCount = 0;
            $updateCount = 0;

            try {
                $countStmt = $this->conn->prepare("SELECT COUNT(id) as total FROM bugs WHERE reported_by = ?");
                $countStmt->execute([$userId]);
                $bugCount = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                $bugsStmt = $this->conn->prepare(
                    "SELECT b.id, b.title, b.status, b.priority, b.created_at, b.updated_at, b.project_id, p.name as project_name
                     FROM bugs b
                     LEFT JOIN projects p ON p.id = b.project_id
                     WHERE b.reported_by = ?
                     ORDER BY b.created_at DESC
                     LIMIT 15"
                );
                $bugsStmt->execute([$userId]);
                $bugs = $bugsStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                error_log('getActivitySnapshot bugs skipped: ' . $e->getMessage());
            }

            try {
                $bugCols = [];
                $bugColRes = $this->conn->query("SHOW COLUMNS FROM bugs");
                if ($bugColRes) {
                    while ($r = $bugColRes->fetch(PDO::FETCH_ASSOC)) {
                        $bugCols[] = $r['Field'];
                    }
                }
                $hasFixedBy = in_array('fixed_by', $bugCols, true);

                if ($hasFixedBy) {
                    $fixCountStmt = $this->conn->prepare(
                        "SELECT COUNT(id) as total FROM bugs
                         WHERE status = 'fixed' AND (fixed_by = ? OR (fixed_by IS NULL AND updated_by = ?))"
                    );
                    $fixCountStmt->execute([$userId, $userId]);
                    $fixCount = (int)($fixCountStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                    $fixesStmt = $this->conn->prepare(
                        "SELECT b.id, b.title, b.status, b.priority, b.created_at, b.updated_at, b.project_id, p.name as project_name,
                                b.fixed_by, b.updated_by
                         FROM bugs b
                         LEFT JOIN projects p ON p.id = b.project_id
                         WHERE b.status = 'fixed' AND (b.fixed_by = ? OR (b.fixed_by IS NULL AND b.updated_by = ?))
                         ORDER BY COALESCE(b.updated_at, b.created_at) DESC
                         LIMIT 15"
                    );
                    $fixesStmt->execute([$userId, $userId]);
                } else {
                    $fixCountStmt = $this->conn->prepare(
                        "SELECT COUNT(id) as total FROM bugs WHERE status = 'fixed' AND updated_by = ?"
                    );
                    $fixCountStmt->execute([$userId]);
                    $fixCount = (int)($fixCountStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                    $fixesStmt = $this->conn->prepare(
                        "SELECT b.id, b.title, b.status, b.priority, b.created_at, b.updated_at, b.project_id, p.name as project_name,
                                b.updated_by
                         FROM bugs b
                         LEFT JOIN projects p ON p.id = b.project_id
                         WHERE b.status = 'fixed' AND b.updated_by = ?
                         ORDER BY COALESCE(b.updated_at, b.created_at) DESC
                         LIMIT 15"
                    );
                    $fixesStmt->execute([$userId]);
                }
                $fixes = $fixesStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                error_log('getActivitySnapshot fixes skipped: ' . $e->getMessage());
            }

            try {
                $updCountStmt = $this->conn->prepare("SELECT COUNT(id) as total FROM updates WHERE created_by = ?");
                $updCountStmt->execute([$userId]);
                $updateCount = (int)($updCountStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

                $updStmt = $this->conn->prepare(
                    "SELECT u.id, u.title, u.type, u.status, u.created_at, u.updated_at, u.project_id, p.name as project_name
                     FROM updates u
                     LEFT JOIN projects p ON p.id = u.project_id
                     WHERE u.created_by = ?
                     ORDER BY u.created_at DESC
                     LIMIT 15"
                );
                $updStmt->execute([$userId]);
                $updates = $updStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                error_log('getActivitySnapshot updates skipped: ' . $e->getMessage());
            }

            $assignedProjects = [];
            try {
                $projCols = [];
                $projColRes = $this->conn->query("SHOW COLUMNS FROM projects");
                if ($projColRes) {
                    while ($r = $projColRes->fetch(PDO::FETCH_ASSOC)) {
                        $projCols[] = $r['Field'];
                    }
                }
                $hasIsActive = in_array('is_active', $projCols, true);
                $hasStatus = in_array('status', $projCols, true);

                $projectSelect = "p.id, p.name, pm.role as member_role";
                if ($hasIsActive) $projectSelect .= ", p.is_active";
                if ($hasStatus) $projectSelect .= ", p.status";

                $assignedStmt = $this->conn->prepare(
                    "SELECT $projectSelect
                     FROM project_members pm
                     INNER JOIN projects p ON p.id = pm.project_id
                     WHERE pm.user_id = ?
                     ORDER BY p.name ASC"
                );
                $assignedStmt->execute([$userId]);
                $assignedProjects = $assignedStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (Exception $e) {
                error_log('getActivitySnapshot assigned projects skipped: ' . $e->getMessage());
            }

            $this->sendJsonResponse(200, "Activity snapshot retrieved successfully", [
                'user' => $user,
                'work' => $work,
                'work_history' => $workHistory,
                'assigned_projects' => $assignedProjects,
                'bugs' => $bugs,
                'fixes' => $fixes,
                'updates' => $updates,
                'counts' => [
                    'bugs' => $bugCount,
                    'fixes' => $fixCount,
                    'updates' => $updateCount,
                    'projects' => count($assignedProjects),
                ],
            ]);
        } catch (PDOException $e) {
            error_log("Database error in getActivitySnapshot: " . $e->getMessage());
            $this->sendJsonResponse(500, "Database error occurred");
        } catch (Exception $e) {
            error_log("Error in getActivitySnapshot: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    /**
     * Profile portfolio: projects with bugs/fixes/updates and status-duration timelines.
     * Developers/testers see assigned projects; admins see all non-archived projects.
     * Accessible by the user themselves or by an admin viewer.
     */
    public function getProfilePortfolio($userId) {
        try {
            try {
                $decoded = $this->validateToken();
            } catch (Exception $e) {
                $this->sendJsonResponse(401, "Authentication failed");
                return;
            }

            if (!$decoded || empty($decoded->user_id)) {
                $this->sendJsonResponse(401, "Authentication failed");
                return;
            }

            if (!$this->conn) {
                $this->sendJsonResponse(500, "Database connection failed");
                return;
            }

            if (!$userId || !$this->utils->isValidUUID($userId)) {
                $this->sendJsonResponse(400, "Invalid user ID format");
                return;
            }

            $viewerId = (string)$decoded->user_id;
            $viewerRole = strtolower((string)($decoded->role ?? ''));
            $isSelf = $viewerId === (string)$userId;
            $isAdmin = $viewerRole === 'admin';

            if (!$isSelf && !$isAdmin) {
                $this->sendJsonResponse(403, "You can only view your own project portfolio");
                return;
            }

            $userStmt = $this->conn->prepare("SELECT id, username, role FROM users WHERE id = ? LIMIT 1");
            $userStmt->execute([$userId]);
            $user = $userStmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                $this->sendJsonResponse(404, "User not found");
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

            $buildTimeline = function (array $events, $currentStatus, $nowTs) use ($parseTs, $formatDuration) {
                usort($events, function ($a, $b) {
                    $ta = $a['at_ts'] ?? 0;
                    $tb = $b['at_ts'] ?? 0;
                    if ($ta === $tb) {
                        return ($a['seq'] ?? 0) <=> ($b['seq'] ?? 0);
                    }
                    return $ta <=> $tb;
                });

                $timeline = [];
                $count = count($events);
                for ($i = 0; $i < $count; $i++) {
                    $enteredAt = $events[$i]['at'] ?? null;
                    $enteredTs = $events[$i]['at_ts'] ?? null;
                    $status = $events[$i]['status'] ?? null;
                    if (!$status || $enteredTs === null) {
                        continue;
                    }

                    $exitedAt = null;
                    $exitedTs = null;
                    $isCurrent = ($i === $count - 1);
                    if (!$isCurrent) {
                        $exitedAt = $events[$i + 1]['at'] ?? null;
                        $exitedTs = $events[$i + 1]['at_ts'] ?? null;
                    } else {
                        $exitedTs = $nowTs;
                    }

                    $duration = ($exitedTs !== null && $enteredTs !== null)
                        ? max(0, $exitedTs - $enteredTs)
                        : null;

                    $timeline[] = [
                        'status' => $status,
                        'from_status' => $events[$i]['from_status'] ?? null,
                        'entered_at' => $enteredAt,
                        'exited_at' => $isCurrent ? null : $exitedAt,
                        'duration_seconds' => $duration,
                        'duration_label' => $duration !== null ? $formatDuration($duration) : null,
                        'is_current' => $isCurrent,
                        'source' => $events[$i]['source'] ?? 'activity',
                    ];
                }

                // Ensure current status is represented
                if (empty($timeline) && $currentStatus) {
                    return [[
                        'status' => $currentStatus,
                        'from_status' => null,
                        'entered_at' => null,
                        'exited_at' => null,
                        'duration_seconds' => null,
                        'duration_label' => null,
                        'is_current' => true,
                        'source' => 'current',
                    ]];
                }

                return $timeline;
            };

            $extractStatusEventsFromActivities = function (array $activities, $entityId, $fallbackStatus, $raisedAt, $updatedAt) use ($parseTs) {
                $events = [];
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
                    ];
                }

                $lastStatus = 'pending';
                foreach ($activities as $activity) {
                    $relatedId = (string)($activity['related_id'] ?? '');
                    if ($relatedId !== (string)$entityId) {
                        continue;
                    }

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

                    if ($type === 'bug_fixed' || $type === 'fix_created') {
                        $toStatus = 'fixed';
                        $fromStatus = $fromStatus ?: $lastStatus;
                    }

                    if ($type === 'bug_created' || $type === 'bug_reported' || $type === 'update_created') {
                        $toStatus = $toStatus ?: 'pending';
                        $fromStatus = null;
                    }

                    if (!$toStatus || $toStatus === $lastStatus) {
                        continue;
                    }

                    $events[] = [
                        'status' => $toStatus,
                        'from_status' => $fromStatus ?: $lastStatus,
                        'at' => $at,
                        'at_ts' => $atTs,
                        'seq' => $seq++,
                        'source' => $type ?: 'activity',
                    ];
                    $lastStatus = $toStatus;
                }

                // If history never reached the current status, append using updated_at
                $current = $fallbackStatus ?: $lastStatus;
                if ($current && $current !== $lastStatus) {
                    $updatedTs = $parseTs($updatedAt) ?: $raisedTs;
                    if ($updatedTs !== null) {
                        $events[] = [
                            'status' => $current,
                            'from_status' => $lastStatus,
                            'at' => $updatedAt ?: $raisedAt,
                            'at_ts' => $updatedTs,
                            'seq' => $seq++,
                            'source' => 'inferred',
                        ];
                    }
                }

                // Deduplicate consecutive same-status events
                $deduped = [];
                foreach ($events as $event) {
                    $prev = end($deduped);
                    if ($prev && ($prev['status'] ?? null) === ($event['status'] ?? null)) {
                        continue;
                    }
                    $deduped[] = $event;
                }

                return $deduped;
            };

            $computeDurations = function (array $timeline, $raisedAt, $currentStatus) use ($parseTs) {
                $nowTs = time();
                $raisedTs = $parseTs($raisedAt);
                $fixedAt = null;
                $fixedTs = null;
                $inProgressAt = null;
                $inProgressTs = null;

                foreach ($timeline as $step) {
                    $status = strtolower((string)($step['status'] ?? ''));
                    $enteredTs = $parseTs($step['entered_at'] ?? null);
                    if ($status === 'in_progress' && $inProgressTs === null) {
                        $inProgressAt = $step['entered_at'] ?? null;
                        $inProgressTs = $enteredTs;
                    }
                    if (in_array($status, ['fixed', 'approved', 'completed', 'declined', 'rejected', 'duplicate'], true)) {
                        $fixedAt = $step['entered_at'] ?? null;
                        $fixedTs = $enteredTs;
                    }
                }

                $isClosed = in_array(strtolower((string)$currentStatus), ['fixed', 'approved', 'completed', 'declined', 'rejected', 'duplicate'], true);
                $endTs = $fixedTs ?: ($isClosed ? $parseTs($timeline[count($timeline) - 1]['entered_at'] ?? null) : $nowTs);

                $riseSeconds = ($raisedTs !== null && $endTs !== null) ? max(0, $endTs - $raisedTs) : null;
                $fixSeconds = null;
                if ($fixedTs !== null) {
                    $startFix = $inProgressTs ?: $raisedTs;
                    if ($startFix !== null) {
                        $fixSeconds = max(0, $fixedTs - $startFix);
                    }
                }

                return [
                    'raised_at' => $raisedAt,
                    'resolved_at' => $fixedAt,
                    'rise_duration_seconds' => $riseSeconds,
                    'fix_duration_seconds' => $fixSeconds,
                    'is_open' => !$isClosed,
                ];
            };

            // ---- Projects ----
            // Developers/testers: assigned via project_members.
            // Admins: implicit access to all projects (not stored in project_members).
            $targetRole = strtolower((string)($user['role'] ?? ''));
            $isTargetAdmin = $targetRole === 'admin';

            $projCols = [];
            $projColRes = $this->conn->query("SHOW COLUMNS FROM projects");
            if ($projColRes) {
                while ($r = $projColRes->fetch(PDO::FETCH_ASSOC)) {
                    $projCols[] = $r['Field'];
                }
            }
            $hasProjectStatus = in_array('status', $projCols, true);
            $hasIsActive = in_array('is_active', $projCols, true);

            $projectSelect = "p.id, p.name, p.created_at as project_created_at, p.created_by";
            if ($hasProjectStatus) $projectSelect .= ", p.status";
            if ($hasIsActive) $projectSelect .= ", p.is_active";

            if ($isTargetAdmin) {
                $archivedWhere = $hasProjectStatus
                    ? " WHERE (p.status IS NULL OR p.status != 'archived')"
                    : "";
                $projectsStmt = $this->conn->prepare(
                    "SELECT $projectSelect, pm.role AS member_role, pm.joined_at
                     FROM projects p
                     LEFT JOIN project_members pm
                       ON pm.project_id = p.id AND pm.user_id = ?
                     $archivedWhere
                     ORDER BY COALESCE(pm.joined_at, p.created_at) DESC, p.name ASC"
                );
                $projectsStmt->execute([$userId]);
            } else {
                // Assigned projects only (same source as Assign Projects / get_user_projects.php)
                $projectsStmt = $this->conn->prepare(
                    "SELECT $projectSelect, pm.role AS member_role, pm.joined_at
                     FROM project_members pm
                     INNER JOIN projects p ON p.id = pm.project_id
                     WHERE pm.user_id = ?
                     ORDER BY pm.joined_at DESC, p.name ASC"
                );
                $projectsStmt->execute([$userId]);
            }
            $projectRows = $projectsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $projectsById = [];
            foreach ($projectRows as $row) {
                $pid = (string)$row['id'];
                if (isset($projectsById[$pid])) {
                    continue;
                }
                $hasMembership = !empty($row['member_role']) || !empty($row['joined_at']);
                $projectsById[$pid] = [
                    'id' => $pid,
                    'name' => $row['name'],
                    'status' => $row['status'] ?? (($hasIsActive && isset($row['is_active'])) ? ((int)$row['is_active'] === 1 ? 'active' : 'inactive') : null),
                    'is_active' => isset($row['is_active']) ? (int)$row['is_active'] : null,
                    'member_role' => $row['member_role'] ?? ($isTargetAdmin ? 'admin' : null),
                    'assigned_at' => $row['joined_at'] ?? ($isTargetAdmin ? ($row['project_created_at'] ?? null) : null),
                    'is_member' => $isTargetAdmin ? true : $hasMembership,
                    'is_creator' => (string)($row['created_by'] ?? '') === (string)$userId,
                    'counts' => ['bugs' => 0, 'fixes' => 0, 'updates' => 0],
                    'bugs' => [],
                    'fixes' => [],
                    'updates' => [],
                ];
            }

            $projectIds = array_keys($projectsById);

            // ---- Bugs related to user ----
            $bugCols = [];
            $bugColRes = $this->conn->query("SHOW COLUMNS FROM bugs");
            if ($bugColRes) {
                while ($r = $bugColRes->fetch(PDO::FETCH_ASSOC)) {
                    $bugCols[] = $r['Field'];
                }
            }
            $hasFixedBy = in_array('fixed_by', $bugCols, true);
            $hasBugDeletedAt = in_array('deleted_at', $bugCols, true);
            $bugLiveSql = $hasBugDeletedAt ? ' AND b.deleted_at IS NULL' : '';

            $bugSelect = "b.id, b.title, b.status, b.priority, b.created_at, b.updated_at, b.project_id, b.reported_by, b.updated_by";
            if ($hasFixedBy) $bugSelect .= ", b.fixed_by";

            $bugsStmt = $this->conn->prepare(
                "SELECT $bugSelect, p.name AS project_name
                 FROM bugs b
                 LEFT JOIN projects p ON p.id = b.project_id
                 WHERE (b.reported_by = ?
                    OR b.updated_by = ?
                    " . ($hasFixedBy ? " OR b.fixed_by = ?" : "") . "){$bugLiveSql}
                 ORDER BY b.created_at DESC
                 LIMIT 500"
            );
            $bugsStmt->execute($hasFixedBy ? [$userId, $userId, $userId] : [$userId, $userId]);
            $bugRows = $bugsStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // ---- Updates created by user ----
            $updCols = [];
            $updColRes = $this->conn->query("SHOW COLUMNS FROM updates");
            if ($updColRes) {
                while ($r = $updColRes->fetch(PDO::FETCH_ASSOC)) {
                    $updCols[] = $r['Field'];
                }
            }
            $hasApprovedAt = in_array('approved_at', $updCols, true);
            $hasDeclinedAt = in_array('declined_at', $updCols, true);
            $hasCompletedAt = in_array('completed_at', $updCols, true);

            $updSelect = "u.id, u.title, u.type, u.status, u.created_at, u.updated_at, u.project_id, u.created_by";
            if ($hasApprovedAt) $updSelect .= ", u.approved_at";
            if ($hasDeclinedAt) $updSelect .= ", u.declined_at";
            if ($hasCompletedAt) $updSelect .= ", u.completed_at";

            $updStmt = $this->conn->prepare(
                "SELECT $updSelect, p.name AS project_name
                 FROM updates u
                 LEFT JOIN projects p ON p.id = u.project_id
                 WHERE u.created_by = ?
                 ORDER BY u.created_at DESC
                 LIMIT 300"
            );
            $updStmt->execute([$userId]);
            $updateRows = $updStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // ---- Activities for timeline reconstruction ----
            $entityIds = [];
            foreach ($bugRows as $b) {
                $entityIds[(string)$b['id']] = true;
            }
            foreach ($updateRows as $u) {
                $entityIds[(string)$u['id']] = true;
            }
            $entityIdList = array_keys($entityIds);

            $activitiesByEntity = [];
            if (!empty($entityIdList)) {
                // Chunk IN queries to avoid oversized packets
                $chunks = array_chunk($entityIdList, 100);
                foreach ($chunks as $chunk) {
                    $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                    $actStmt = $this->conn->prepare(
                        "SELECT related_id, activity_type, metadata, created_at, user_id
                         FROM project_activities
                         WHERE related_id IN ($placeholders)
                           AND activity_type IN (
                             'bug_created','bug_reported','bug_updated','bug_fixed','bug_status_changed',
                             'update_created','update_updated','fix_created','fix_updated'
                           )
                         ORDER BY created_at ASC
                         LIMIT 5000"
                    );
                    $actStmt->execute($chunk);
                    foreach ($actStmt->fetchAll(PDO::FETCH_ASSOC) as $act) {
                        $rid = (string)($act['related_id'] ?? '');
                        if ($rid === '') continue;
                        if (!isset($activitiesByEntity[$rid])) {
                            $activitiesByEntity[$rid] = [];
                        }
                        $activitiesByEntity[$rid][] = $act;
                    }
                }
            }

            $nowTs = time();
            $totalBugsRaised = 0;
            $totalFixes = 0;
            $totalUpdates = 0;
            $riseSum = 0;
            $riseCount = 0;
            $fixSum = 0;
            $fixCount = 0;

            foreach ($bugRows as $bug) {
                $bugId = (string)$bug['id'];
                $pid = (string)($bug['project_id'] ?? '');
                if ($pid === '' || !isset($projectsById[$pid])) {
                    continue;
                }

                $status = (string)($bug['status'] ?? 'pending');
                $isRaisedByUser = (string)($bug['reported_by'] ?? '') === (string)$userId;
                $isFixedByUser = $hasFixedBy
                    ? ((string)($bug['fixed_by'] ?? '') === (string)$userId
                        || ((string)($bug['fixed_by'] ?? '') === '' && (string)($bug['updated_by'] ?? '') === (string)$userId && $status === 'fixed'))
                    : ((string)($bug['updated_by'] ?? '') === (string)$userId && $status === 'fixed');

                $events = $extractStatusEventsFromActivities(
                    $activitiesByEntity[$bugId] ?? [],
                    $bugId,
                    $status,
                    $bug['created_at'] ?? null,
                    $bug['updated_at'] ?? null
                );
                $timeline = $buildTimeline($events, $status, $nowTs);
                $durations = $computeDurations($timeline, $bug['created_at'] ?? null, $status);

                $item = [
                    'id' => $bugId,
                    'title' => $bug['title'],
                    'status' => $status,
                    'priority' => $bug['priority'] ?? null,
                    'kind' => 'bug',
                    'raised_at' => $durations['raised_at'],
                    'resolved_at' => $durations['resolved_at'],
                    'rise_duration_seconds' => $durations['rise_duration_seconds'],
                    'rise_duration_label' => $durations['rise_duration_seconds'] !== null
                        ? $formatDuration($durations['rise_duration_seconds']) : null,
                    'fix_duration_seconds' => $durations['fix_duration_seconds'],
                    'fix_duration_label' => $durations['fix_duration_seconds'] !== null
                        ? $formatDuration($durations['fix_duration_seconds']) : null,
                    'is_open' => $durations['is_open'],
                    'reported_by_user' => $isRaisedByUser,
                    'fixed_by_user' => $isFixedByUser && $status === 'fixed',
                    'status_timeline' => $timeline,
                ];

                if ($isRaisedByUser) {
                    $projectsById[$pid]['bugs'][] = $item;
                    $projectsById[$pid]['counts']['bugs']++;
                    $totalBugsRaised++;
                    if ($durations['rise_duration_seconds'] !== null) {
                        $riseSum += $durations['rise_duration_seconds'];
                        $riseCount++;
                    }
                }

                if ($isFixedByUser && $status === 'fixed') {
                    $projectsById[$pid]['fixes'][] = $item;
                    $projectsById[$pid]['counts']['fixes']++;
                    $totalFixes++;
                    if ($durations['fix_duration_seconds'] !== null) {
                        $fixSum += $durations['fix_duration_seconds'];
                        $fixCount++;
                    }
                }
            }

            // Why: Portfolio lists are capped at 500 rows; summary counts must use live SQL totals.
            $bugLiveBare = $hasBugDeletedAt ? ' AND deleted_at IS NULL' : '';
            $raisedCountStmt = $this->conn->prepare(
                "SELECT COUNT(*) AS total FROM bugs WHERE reported_by = ?{$bugLiveBare}"
            );
            $raisedCountStmt->execute([$userId]);
            $totalBugsRaised = (int) ($raisedCountStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? $totalBugsRaised);

            $fixWhere = $hasFixedBy
                ? "(fixed_by = ? OR ((fixed_by IS NULL OR fixed_by = '') AND updated_by = ? AND status = 'fixed'))"
                : "(updated_by = ? AND status = 'fixed')";
            $fixCountStmt = $this->conn->prepare(
                "SELECT COUNT(*) AS total FROM bugs WHERE status = 'fixed' AND {$fixWhere}{$bugLiveBare}"
            );
            $fixCountStmt->execute($hasFixedBy ? [$userId, $userId] : [$userId]);
            $totalFixes = (int) ($fixCountStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? $totalFixes);

            if (!empty($projectIds)) {
                $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
                foreach ($projectsById as $pid => $projectRow) {
                    $projectsById[$pid]['counts']['bugs'] = 0;
                    $projectsById[$pid]['counts']['fixes'] = 0;
                }
                $projRaisedStmt = $this->conn->prepare(
                    "SELECT project_id, COUNT(*) AS total
                     FROM bugs
                     WHERE reported_by = ? AND project_id IN ({$placeholders}){$bugLiveBare}
                     GROUP BY project_id"
                );
                $projRaisedStmt->execute(array_merge([$userId], $projectIds));
                foreach ($projRaisedStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $pid = (string) ($row['project_id'] ?? '');
                    if ($pid !== '' && isset($projectsById[$pid])) {
                        $projectsById[$pid]['counts']['bugs'] = (int) ($row['total'] ?? 0);
                    }
                }
                $projFixSql = $hasFixedBy
                    ? "(fixed_by = ? OR ((fixed_by IS NULL OR fixed_by = '') AND updated_by = ? AND status = 'fixed'))"
                    : "(updated_by = ? AND status = 'fixed')";
                $projFixStmt = $this->conn->prepare(
                    "SELECT project_id, COUNT(*) AS total
                     FROM bugs
                     WHERE status = 'fixed' AND {$projFixSql} AND project_id IN ({$placeholders}){$bugLiveBare}
                     GROUP BY project_id"
                );
                $projFixStmt->execute(array_merge($hasFixedBy ? [$userId, $userId] : [$userId], $projectIds));
                foreach ($projFixStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                    $pid = (string) ($row['project_id'] ?? '');
                    if ($pid !== '' && isset($projectsById[$pid])) {
                        $projectsById[$pid]['counts']['fixes'] = (int) ($row['total'] ?? 0);
                    }
                }
            }

            foreach ($updateRows as $update) {
                $updId = (string)$update['id'];
                $pid = (string)($update['project_id'] ?? '');
                if ($pid === '' || !isset($projectsById[$pid])) {
                    continue;
                }

                $status = (string)($update['status'] ?? 'pending');
                $events = $extractStatusEventsFromActivities(
                    $activitiesByEntity[$updId] ?? [],
                    $updId,
                    $status,
                    $update['created_at'] ?? null,
                    $update['updated_at'] ?? null
                );

                // Prefer explicit update timestamps when available
                $seq = count($events);
                $raisedTs = $parseTs($update['created_at'] ?? null);
                if ($hasApprovedAt && !empty($update['approved_at'])) {
                    $events[] = [
                        'status' => 'approved',
                        'from_status' => 'pending',
                        'at' => $update['approved_at'],
                        'at_ts' => $parseTs($update['approved_at']),
                        'seq' => $seq++,
                        'source' => 'approved_at',
                    ];
                }
                if ($hasDeclinedAt && !empty($update['declined_at'])) {
                    $events[] = [
                        'status' => 'declined',
                        'from_status' => 'pending',
                        'at' => $update['declined_at'],
                        'at_ts' => $parseTs($update['declined_at']),
                        'seq' => $seq++,
                        'source' => 'declined_at',
                    ];
                }
                if ($hasCompletedAt && !empty($update['completed_at'])) {
                    $events[] = [
                        'status' => 'completed',
                        'from_status' => $status === 'approved' ? 'approved' : 'pending',
                        'at' => $update['completed_at'],
                        'at_ts' => $parseTs($update['completed_at']),
                        'seq' => $seq++,
                        'source' => 'completed_at',
                    ];
                }

                // Deduplicate by status keeping earliest
                usort($events, function ($a, $b) {
                    return ($a['at_ts'] ?? 0) <=> ($b['at_ts'] ?? 0);
                });
                $deduped = [];
                foreach ($events as $event) {
                    $prev = end($deduped);
                    if ($prev && ($prev['status'] ?? null) === ($event['status'] ?? null)) {
                        continue;
                    }
                    $deduped[] = $event;
                }

                $timeline = $buildTimeline($deduped, $status, $nowTs);
                $durations = $computeDurations($timeline, $update['created_at'] ?? null, $status);

                $item = [
                    'id' => $updId,
                    'title' => $update['title'],
                    'status' => $status,
                    'type' => $update['type'] ?? null,
                    'kind' => 'update',
                    'raised_at' => $durations['raised_at'],
                    'resolved_at' => $durations['resolved_at'],
                    'rise_duration_seconds' => $durations['rise_duration_seconds'],
                    'rise_duration_label' => $durations['rise_duration_seconds'] !== null
                        ? $formatDuration($durations['rise_duration_seconds']) : null,
                    'fix_duration_seconds' => $durations['fix_duration_seconds'],
                    'fix_duration_label' => $durations['fix_duration_seconds'] !== null
                        ? $formatDuration($durations['fix_duration_seconds']) : null,
                    'is_open' => $durations['is_open'],
                    'status_timeline' => $timeline,
                ];

                $projectsById[$pid]['updates'][] = $item;
                $projectsById[$pid]['counts']['updates']++;
                $totalUpdates++;
            }

            // Sort: most bugs first, then most activity, then newest assignment
            $projects = array_values($projectsById);
            usort($projects, function ($a, $b) {
                $bugsA = (int)($a['counts']['bugs'] ?? 0);
                $bugsB = (int)($b['counts']['bugs'] ?? 0);
                if ($bugsA !== $bugsB) {
                    return $bugsB <=> $bugsA;
                }

                $activityA = $bugsA
                    + (int)($a['counts']['fixes'] ?? 0)
                    + (int)($a['counts']['updates'] ?? 0);
                $activityB = $bugsB
                    + (int)($b['counts']['fixes'] ?? 0)
                    + (int)($b['counts']['updates'] ?? 0);
                if ($activityA !== $activityB) {
                    return $activityB <=> $activityA;
                }

                $ta = !empty($a['assigned_at']) ? strtotime($a['assigned_at']) : 0;
                $tb = !empty($b['assigned_at']) ? strtotime($b['assigned_at']) : 0;
                if ($ta !== $tb) {
                    return $tb <=> $ta;
                }
                return strcasecmp($a['name'] ?? '', $b['name'] ?? '');
            });

            $this->sendJsonResponse(200, "Profile portfolio retrieved successfully", [
                'user' => [
                    'id' => $user['id'],
                    'username' => $user['username'],
                    'role' => $user['role'],
                ],
                'summary' => [
                    'projects' => count($projects),
                    'bugs_raised' => $totalBugsRaised,
                    'fixes' => $totalFixes,
                    'updates' => $totalUpdates,
                    'avg_rise_duration_seconds' => $riseCount > 0 ? (int)round($riseSum / $riseCount) : null,
                    'avg_rise_duration_label' => $riseCount > 0 ? $formatDuration((int)round($riseSum / $riseCount)) : null,
                    'avg_fix_duration_seconds' => $fixCount > 0 ? (int)round($fixSum / $fixCount) : null,
                    'avg_fix_duration_label' => $fixCount > 0 ? $formatDuration((int)round($fixSum / $fixCount)) : null,
                ],
                'projects' => $projects,
            ]);
        } catch (PDOException $e) {
            error_log("Database error in getProfilePortfolio: " . $e->getMessage());
            $this->sendJsonResponse(500, "Database error occurred");
        } catch (Exception $e) {
            error_log("Error in getProfilePortfolio: " . $e->getMessage());
            $this->sendJsonResponse(500, "An unexpected error occurred");
        }
    }

    public function getConnection() {
        return $this->conn;
    }
}
