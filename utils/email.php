<?php
/**
 * Email utility functions for BugRicer
 */

require_once __DIR__ . '/work_period.php';

// Set timezone to IST
date_default_timezone_set('Asia/Kolkata');

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// Make sure PHPMailer is properly included
require_once __DIR__ . '/../config/composer_autoload.php';
require_once __DIR__ . '/../config/environment.php';

function sendPasswordResetEmail($email, $username, $reset_link) {
    $subject = "Password Reset Request - BugRicer";
    
    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        
        <!-- Header -->
        <div style=\"background-color: #dc2626; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 24px; display: flex; align-items: center; justify-content: center;\">
            <img src=\"https://bugs.bugricer.com/icon-192.png\" alt=\"BugRicer\" style=\"width: 32px; height: 32px; margin-right: 10px; vertical-align: middle;\">
            BugRicer Alert
          </h1>
          <p style=\"margin: 5px 0 0 0; font-size: 16px;\">Password Reset Request</p>
        </div>
        
        <!-- Body -->
        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <h3 style=\"margin-top: 0; color: #1e293b; font-size: 18px;\">Hello $username,</h3>
          <p style=\"white-space: pre-line; margin-bottom: 15px; font-size: 14px;\">We received a request to reset your password for your BugRicer account. If you made this request, click the button below to reset your password:</p>
          
          <div style=\"margin: 20px 0; text-align: center;\">
            <a href=\"$reset_link\" style=\"background-color: #2563eb; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 5px; display: inline-block; font-weight: 500; font-size: 16px;\">Reset My Password</a>
          </div>
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #fef3c7; border-left: 4px solid #f59e0b; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #92400e;\"><strong>⚠️ Security Notice:</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #92400e;\">This link will expire in 1 hour for your security. If you didn't request this password reset, please ignore this email.</p>
          </div>
          
          <p style=\"font-size: 14px; margin-bottom: 10px;\">If the button doesn't work, you can copy and paste this link into your browser:</p>
          <div style=\"background-color: #f3f4f6; padding: 12px; border-radius: 4px; text-align: center; margin: 15px 0; font-family: 'Courier New', monospace; font-size: 12px; word-break: break-all; color: #374151;\">$reset_link</div>
          
          <p style=\"font-size: 14px; margin-bottom: 0;\">If you have any questions or need assistance, please contact our support team.</p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        
        <!-- Footer -->
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated notification from BugRicer. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
        
      </div>
    </div>
    ";
    
    $text_body = "
Password Reset Request - BugRicer

Hello $username,

We received a request to reset your password for your BugRicer account.

To reset your password, please visit the following link:
$reset_link

This link will expire in 1 hour for your security.

If you didn't request this password reset, please ignore this email.

Best regards,
The BugRicer Team

© 2025 BugRicer. All rights reserved.
    ";
    
    return sendEmail($email, $subject, $html_body, $text_body);
}

function sendEmail($to, $subject, $html_body, $text_body = '') {
    require_once __DIR__ . '/notification_delivery_log.php';
    require_once __DIR__ . '/inactive_account_channels.php';

    try {
        if (br_email_blocked_for_inactive_account((string) $to)) {
            br_log_notification_delivery('email', 'failed', (string) $to, 'account_inactive', (string) $subject);
            return false;
        }

        error_log("📧 sendEmail called - To: $to, Subject: $subject");

        $smtpUser = Environment::get('SMTP_USER');
        $smtpPass = Environment::get('SMTP_PASS');
        if ($smtpUser === null || $smtpUser === '' || $smtpPass === null || $smtpPass === '') {
            error_log('❌ SMTP not configured: set SMTP_USER and SMTP_PASS in backend/.env (see .env.example)');
            br_log_notification_delivery('email', 'failed', (string)$to, 'SMTP not configured', (string)$subject);
            return false;
        }

        $smtpHost = Environment::get('SMTP_HOST', 'smtp.gmail.com');
        $smtpPort = (int) Environment::get('SMTP_PORT', '587');
        if ($smtpPort < 1 || $smtpPort > 65535) {
            $smtpPort = 587;
        }
        $fromEmail = Environment::get('SMTP_FROM_EMAIL', $smtpUser);
        $fromName = Environment::get('SMTP_FROM_NAME', 'BugRicer');

        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUser;
        $mail->Password = $smtpPass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $smtpPort;
        $mail->Timeout = 8;

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = 'base64';

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($to);
        
        // Content
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html_body;
        
        // Add text body if provided
        if (!empty($text_body)) {
            $mail->AltBody = $text_body;
        }
        
        // Debug settings
        $mail->Debugoutput = function($str, $level) {
            error_log("PHPMailer debug: $str");
        };
        
        // Send email
        $mail->send();
        error_log("✅ Email sent successfully to: $to (Subject: $subject)");
        br_log_notification_delivery('email', 'sent', (string)$to, null, (string)$subject);
        return true;
        
    } catch (Exception $e) {
        error_log("❌ Email error for $to: " . $e->getMessage());
        error_log("PHPMailer ErrorInfo: " . (isset($mail) ? $mail->ErrorInfo : 'N/A'));
        $err = isset($mail) && $mail->ErrorInfo ? $mail->ErrorInfo : $e->getMessage();
        br_log_notification_delivery('email', 'failed', (string)$to, (string)$err, (string)$subject);
        return false;
    }
}

/**
 * Send HTML email with a file attachment using configured SMTP (.env).
 */
function sendEmailWithAttachment(
    $to,
    $subject,
    $html_body,
    $attachmentPath,
    $attachmentName = null,
    $text_body = ''
) {
    try {
        require_once __DIR__ . '/inactive_account_channels.php';
        if (br_email_blocked_for_inactive_account((string) $to)) {
            error_log('sendEmailWithAttachment skipped for an inactive account');
            return false;
        }
        if (!is_file($attachmentPath)) {
            error_log("❌ sendEmailWithAttachment: file not found: $attachmentPath");
            return false;
        }

        $smtpUser = Environment::get('SMTP_USER');
        $smtpPass = Environment::get('SMTP_PASS');
        if ($smtpUser === null || $smtpUser === '' || $smtpPass === null || $smtpPass === '') {
            error_log('❌ SMTP not configured: set SMTP_USER and SMTP_PASS in backend/.env');
            return false;
        }

        $smtpHost = Environment::get('SMTP_HOST', 'smtp.gmail.com');
        $smtpPort = (int) Environment::get('SMTP_PORT', '587');
        if ($smtpPort < 1 || $smtpPort > 65535) {
            $smtpPort = 587;
        }
        $fromEmail = Environment::get('SMTP_FROM_EMAIL', $smtpUser);
        $fromName = Environment::get('SMTP_FROM_NAME', 'BugRicer');

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $smtpHost;
        $mail->SMTPAuth = true;
        $mail->Username = $smtpUser;
        $mail->Password = $smtpPass;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = $smtpPort;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = 'base64';
        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($to);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $html_body;
        if ($text_body !== '') {
            $mail->AltBody = $text_body;
        }
        $mail->addAttachment(
            $attachmentPath,
            $attachmentName ?: basename($attachmentPath)
        );
        $mail->Debugoutput = function ($str) {
            error_log("PHPMailer debug: $str");
        };
        $mail->send();
        error_log("✅ Email with attachment sent to: $to (Subject: $subject)");
        return true;
    } catch (Exception $e) {
        error_log("❌ sendEmailWithAttachment error for $to: " . $e->getMessage());
        return false;
    }
}

function sendWelcomeEmail(
    $email,
    $username,
    $password = null,
    $role = null,
    $loginLink = null,
    $testerType = null,
    ?bool $needsOnboarding = null
) {
    require_once __DIR__ . '/user_onboarding.php';
    $needsOnboarding = $needsOnboarding ?? br_role_requires_onboarding($role, null, $testerType);

    $subject = $needsOnboarding
        ? "Welcome to BugRicer — set up your workspace"
        : "Welcome to BugRicer — your login details";

    if ($loginLink === null || $loginLink === '') {
        require_once __DIR__ . '/whatsapp.php';
        $loginLink = rtrim(getFrontendBaseUrl(), '/') . '/login';
    }

    $roleLabel = $role ? ucfirst((string) $role) : 'Team member';
    $safeUser = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars((string) $email, ENT_QUOTES, 'UTF-8');
    $safeRole = htmlspecialchars($roleLabel, ENT_QUOTES, 'UTF-8');
    $safePass = $password !== null && $password !== ''
        ? htmlspecialchars((string) $password, ENT_QUOTES, 'UTF-8')
        : null;
    $safeLink = htmlspecialchars((string) $loginLink, ENT_QUOTES, 'UTF-8');
    $passwordLabel = $needsOnboarding ? 'Temporary password' : 'Password';

    $credentialsBlock = '';
    $credentialsText = '';
    if ($safePass !== null) {
        $credentialsBlock = "
            <div style=\"background-color: #f8fafc; padding: 15px; border-radius: 5px; margin-bottom: 15px;\">
                <p style=\"font-size: 14px; margin: 5px 0;\"><strong>Username:</strong> {$safeUser}</p>
                <p style=\"font-size: 14px; margin: 5px 0;\"><strong>Email:</strong> {$safeEmail}</p>
                <p style=\"font-size: 14px; margin: 5px 0;\"><strong>{$passwordLabel}:</strong> {$safePass}</p>
                <p style=\"font-size: 14px; margin: 5px 0;\"><strong>Role:</strong> {$safeRole}</p>
            </div>";
        $credentialsText = "Username: {$username}\nEmail: {$email}\n{$passwordLabel}: {$password}\nRole: {$roleLabel}\n";
    }

    if ($needsOnboarding) {
        $introHtml = '<p>Welcome to the team! Your BugRicer account is ready. Click the button below to sign in instantly — no password typing needed.</p>
          <p>You will then complete a short mandatory onboarding wizard (profile, statutory documents, banking, permissions, and password).</p>';
        $ctaLabel = 'Open BugRicer &amp; Set Up Workspace';
        $noteHtml = '<strong>Note:</strong> This secure link signs you in automatically. After onboarding you will land on your role dashboard.';
        $introText = "Your BugRicer account is ready. Open the one-click login link to sign in automatically, then complete onboarding.";
    } else {
        $introHtml = '<p>Welcome to the team! Your BugRicer account is ready. Click the button below to sign in instantly — no password typing needed.</p>
          <p>You can change your password anytime from Profile → Reset password.</p>';
        $ctaLabel = 'Open BugRicer (one-click sign-in)';
        $noteHtml = $safePass !== null
            ? '<strong>Note:</strong> This secure link signs you in automatically. Keep the password below as a backup.'
            : '<strong>Note:</strong> This secure link signs you in automatically.';
        $introText = "Your BugRicer account is ready. Open the one-click login link to sign in automatically.";
    }

    $loginDetailsIntro = $credentialsBlock !== '' ? '<p>Here are your login details:</p>' : '';

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        <div style=\"background-color: #2563eb; color: #ffffff; padding: 20px; text-align: center;\">
          <h1 style=\"margin: 0; font-size: 24px;\">Welcome to BugRicer!</h1>
          <p style=\"margin: 5px 0 0 0; font-size: 16px;\">Your account is ready</p>
        </div>
        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <h3 style=\"margin-top: 0; color: #1e293b; font-size: 18px;\">Hello {$safeUser},</h3>
          {$introHtml}
          {$loginDetailsIntro}
          {$credentialsBlock}
          <p style=\"text-align: center;\">
            <a href=\"{$safeLink}\" style=\"background-color: #2563eb; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 5px; display: inline-block;\">{$ctaLabel}</a>
          </p>
          <p style=\"font-size: 14px; color: #64748b; text-align: center; margin-top: 15px;\">
            {$noteHtml}
          </p>
        </div>
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated notification. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
      </div>
    </div>
    ";

    $text_body = "
Welcome to BugRicer!

Hello {$username},

{$introText}

{$credentialsText}
Login: {$loginLink}

© " . date('Y') . " BugRicer. All rights reserved.
    ";

    return sendEmail($email, $subject, $html_body, $text_body);
}

function sendMagicLinkEmail($email, $username, $magic_link) {
    $subject = "Your Magic Link - BugRicer";
    
    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        
        <!-- Header -->
        <div style=\"background-color: #7c3aed; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 24px; display: flex; align-items: center; justify-content: center;\">
            <img src=\"https://bugs.bugricer.com/icon-192.png\" alt=\"BugRicer\" style=\"width: 32px; height: 32px; margin-right: 10px; vertical-align: middle;\">
            BugRicer Magic Link
          </h1>
          <p style=\"margin: 5px 0 0 0; font-size: 16px;\">Passwordless Sign-In</p>
        </div>
        
        <!-- Body -->
        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <h3 style=\"margin-top: 0; color: #1e293b; font-size: 18px;\">Hello $username,</h3>
          <p style=\"white-space: pre-line; margin-bottom: 15px; font-size: 14px;\">You requested a magic link to sign in to your BugRicer account. Click the button below to sign in instantly without a password:</p>
          
          <div style=\"margin: 20px 0; text-align: center;\">
            <a href=\"$magic_link\" style=\"background-color: #7c3aed; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 5px; display: inline-block; font-weight: 500; font-size: 16px;\">✨ Sign In with Magic Link</a>
          </div>
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #fef3c7; border-left: 4px solid #f59e0b; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #92400e;\"><strong>⏰ Security Notice:</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #92400e;\">This magic link will expire in 15 minutes for your security. If you didn't request this link, please ignore this email.</p>
          </div>
          
          <p style=\"font-size: 14px; margin-bottom: 10px;\">If the button doesn't work, you can copy and paste this link into your browser:</p>
          <div style=\"background-color: #f3f4f6; padding: 12px; border-radius: 4px; text-align: center; margin: 15px 0; font-family: 'Courier New', monospace; font-size: 12px; word-break: break-all; color: #374151;\">$magic_link</div>
          
          <p style=\"font-size: 14px; margin-bottom: 0;\">If you have any questions or need assistance, please contact our support team.</p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        
        <!-- Footer -->
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated notification from BugRicer. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
        
      </div>
    </div>
    ";
    
    $text_body = "
Magic Link Sign-In - BugRicer

Hello $username,

You requested a magic link to sign in to your BugRicer account.

To sign in instantly, please visit the following link:
$magic_link

This link will expire in 15 minutes for your security.

If you didn't request this magic link, please ignore this email.

Best regards,
The BugRicer Team

© 2025 BugRicer. All rights reserved.
    ";
    
    return sendEmail($email, $subject, $html_body, $text_body);
}

function sendDailyWorkUpdateEmailToAdmins($adminEmails, $userName, $userEmail, $submissionData) {
    require_once __DIR__ . '/attendance_messages.php';

    // Determine if this is an update or new submission
    $isUpdate = isset($submissionData['is_update']) && $submissionData['is_update'];
    $actionText = $isUpdate ? 'Revised' : 'Checked out';
    $modeShort = br_attendance_work_mode_short($submissionData['work_mode'] ?? null);
    $hoursLabel = rtrim(rtrim(number_format((float)($submissionData['hours_today'] ?? 0), 2, '.', ''), '0'), '.');
    $subject = "Checkout · {$userName}";
    if ($hoursLabel !== '') {
        $subject .= " · {$hoursLabel}h";
    }
    if ($modeShort !== '—') {
        $subject .= " · {$modeShort}";
    }
    if ($isUpdate) {
        $subject .= ' · Revised';
    }
    
    error_log("📧 sendDailyWorkUpdateEmailToAdmins - Action: $actionText, User: $userName ($userEmail)");
    
    // Format date
    $date = $submissionData['submission_date'] ?? date('Y-m-d');
    $dateFormatted = date('D, M j, Y', strtotime($date));
    
    // Format check-in / check-out
    $checkInTime = $submissionData['check_in_time'] ?? null;
    $startTime = $submissionData['start_time'] ?? null;
    $checkOutTime = $submissionData['check_out_time'] ?? date('Y-m-d H:i:s');
    $timeFormatted = '—';
    if ($checkInTime) {
        $timeFormatted = date('h:i A', strtotime($checkInTime));
    } elseif ($startTime) {
        $ts = strtotime((string)$startTime);
        if ($ts === false && preg_match('/^\d{1,2}:\d{2}/', (string)$startTime)) {
            $ts = strtotime($date . ' ' . $startTime);
        }
        $timeFormatted = $ts ? date('h:i A', $ts) : '—';
    }
    $checkOutFormatted = date('h:i A', strtotime($checkOutTime));
    
    // Hours worked
    $hours = number_format((float)($submissionData['hours_today'] ?? 0), 2);
    $overtimeHours = number_format((float)($submissionData['overtime_hours'] ?? 0), 2);
    $regularHours = min((float)($submissionData['hours_today'] ?? 0), 8);
    $breakMinutes = (int)($submissionData['total_break_minutes'] ?? 0);

    $attendanceMeta = [
        'work_mode' => $submissionData['work_mode'] ?? null,
        'is_late' => !empty($submissionData['is_late']),
        'is_sunday' => !empty($submissionData['is_sunday']),
        'late_count' => $submissionData['late_count'] ?? null,
        'late_limit' => $submissionData['late_limit'] ?? null,
        'check_in_distance_m' => $submissionData['check_in_distance_m'] ?? null,
        'office_label' => $submissionData['office_label'] ?? null,
    ];
    $policyHtml = br_attendance_email_meta_html($attendanceMeta);
    $policyText = br_attendance_email_meta_text($attendanceMeta);
    
    // Total working days and cumulative hours
    $totalWorkingDays = $submissionData['total_working_days'] ?? 0;
    $totalHoursCompleted = number_format((float)($submissionData['total_hours_cumulative'] ?? 0), 2);
    $periodLabel = br_calendar_month_period_label($date);
    
    // Planned projects and work
    $plannedProjects = $submissionData['planned_projects'] ?? null;
    $plannedWork = trim($submissionData['planned_work'] ?? '');
    
    // Tasks
    $completedTasks = trim($submissionData['completed_tasks'] ?? '');
    $pendingTasks = trim($submissionData['pending_tasks'] ?? '');
    $ongoingTasks = trim($submissionData['ongoing_tasks'] ?? '');
    $upcomingTasks = trim($submissionData['notes'] ?? '');
    
    // Count items
    $countItems = function($txt) {
        if (empty($txt)) return 0;
        $lines = array_filter(array_map('trim', explode("\n", $txt)), function($x){ return $x !== ''; });
        return count($lines);
    };
    
    $completedCount = $countItems($completedTasks);
    $pendingCount = $countItems($pendingTasks);
    $ongoingCount = $countItems($ongoingTasks);
    $upcomingCount = $countItems($upcomingTasks);
    
    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        
        <!-- Header -->
        <div style=\"background-color: #ea580c; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 22px;\">Daily Checkout</h1>
          <p style=\"margin: 5px 0 0 0; font-size: 15px;\">$actionText · " . htmlspecialchars($userName) . "</p>
        </div>
        
        <!-- Body -->
        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <h3 style=\"margin-top: 0; color: #1e293b; font-size: 18px; font-weight: 700; margin-bottom: 16px;\">End-of-day attendance summary</h3>
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #fff7ed; border-left: 4px solid #ea580c; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #9a3412;\"><strong>Attendance — $dateFormatted</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #9a3412;\"><strong>Check-in:</strong> $timeFormatted IST</p>
            <p style=\"margin: 0; font-size: 14px; color: #9a3412;\"><strong>Check-out:</strong> $checkOutFormatted IST</p>
            <p style=\"margin: 0; font-size: 14px; color: #9a3412;\"><strong>Hours logged:</strong> $hours</p>";
    
    if ((float)$overtimeHours > 0) {
        $html_body .= "<p style=\"margin: 0; font-size: 14px; color: #9a3412;\"><strong>Regular:</strong> $regularHours · <strong>OT:</strong> $overtimeHours</p>";
    }
    if ($breakMinutes > 0) {
        $html_body .= "<p style=\"margin: 0; font-size: 14px; color: #9a3412;\"><strong>Breaks:</strong> {$breakMinutes} min</p>";
    }
    
    $html_body .= "
          </div>
          
          " . $policyHtml . "
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0f9ff; border-left: 4px solid #0ea5e9; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #0c4a6e;\"><strong>Month totals ($periodLabel)</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Working days:</strong> $totalWorkingDays</p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Hours completed:</strong> $totalHoursCompleted</p>
          </div>";
    
    // Add Planning Details section if available
    $hasPlanningDetails = false;
    $planningDetailsHtml = "";
    
    // Get project names for HTML
    $projectNames = [];
    if (!empty($plannedProjects) && is_array($plannedProjects)) {
        if (isset($submissionData['_db_conn']) && $submissionData['_db_conn']) {
            try {
                $conn = $submissionData['_db_conn'];
                $placeholders = str_repeat('?,', count($plannedProjects) - 1) . '?';
                $projectStmt = $conn->prepare("SELECT id, name FROM projects WHERE id IN ($placeholders)");
                $projectStmt->execute($plannedProjects);
                $projectRows = $projectStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($projectRows as $row) {
                    $projectNames[] = $row['name'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not fetch project names for email HTML: " . $e->getMessage());
                $projectNames = $plannedProjects; // Fallback to IDs
            }
        } else {
            $projectNames = $plannedProjects; // Fallback to IDs
        }
    }
    
    if (!empty($projectNames) || !empty($plannedWork)) {
        $hasPlanningDetails = true;
        $planningDetailsHtml .= "
          <div style=\"margin-bottom: 20px; padding: 16px; background-color: #f8fafc; border: 2px solid #e2e8f0; border-radius: 8px;\">
            <h4 style=\"margin: 0 0 12px 0; font-size: 16px; font-weight: 700; color: #1e293b;\">📋 Planning Details:</h4>";
        
        if (!empty($projectNames)) {
            $planningDetailsHtml .= "
            <div style=\"margin-bottom: 12px;\">
              <p style=\"margin: 0 0 4px 0; font-size: 14px; font-weight: 600; color: #475569;\">📁 Projects:</p>
              <p style=\"margin: 0; font-size: 14px; color: #64748b; line-height: 1.6;\">" . htmlspecialchars(implode(', ', $projectNames)) . "</p>
            </div>";
        }
        
        if (!empty($plannedWork)) {
            $planningDetailsHtml .= "
            <div style=\"margin-bottom: 12px;\">
              <p style=\"margin: 0 0 4px 0; font-size: 14px; font-weight: 600; color: #475569;\">📝 Planned Work:</p>
              <p style=\"margin: 0; font-size: 14px; color: #64748b; white-space: pre-line; line-height: 1.6;\">" . htmlspecialchars($plannedWork) . "</p>
            </div>";
        }
        
        $planningDetailsHtml .= "
          </div>";
    }
    
    if ($hasPlanningDetails) {
        $html_body .= $planningDetailsHtml;
    }
    
    if ($completedCount > 0) {
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0fdf4; border-left: 4px solid #22c55e; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #166534;\"><strong>✅ Completed ($completedCount):</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #166534; white-space: pre-line;\">" . htmlspecialchars($completedTasks) . "</p>
          </div>";
    }
    
    if ($pendingCount > 0) {
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #fefce8; border-left: 4px solid #eab308; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #854d0e;\"><strong>⌛ Pending ($pendingCount):</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #854d0e; white-space: pre-line;\">" . htmlspecialchars($pendingTasks) . "</p>
          </div>";
    }
    
    if ($ongoingCount > 0) {
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #eff6ff; border-left: 4px solid #3b82f6; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #1e40af;\"><strong>🔄 Ongoing ($ongoingCount):</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #1e40af; white-space: pre-line;\">" . htmlspecialchars($ongoingTasks) . "</p>
          </div>";
    }
    
    if ($upcomingCount > 0) {
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #faf5ff; border-left: 4px solid #a855f7; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #6b21a8;\"><strong>🔥 Upcoming ($upcomingCount):</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #6b21a8; white-space: pre-line;\">" . htmlspecialchars($upcomingTasks) . "</p>
          </div>";
    }
    
    // Add Planned Work Status if available
    $plannedWorkStatus = $submissionData['planned_work_status'] ?? null;
    if (!empty($plannedWorkStatus) && $plannedWorkStatus !== 'not_started') {
        $statusLabels = [
            'not_started' => 'Not Started',
            'in_progress' => 'In Progress',
            'completed' => 'Completed',
            'on_hold' => 'On Hold',
            'blocked' => 'Blocked',
            'cancelled' => 'Cancelled'
        ];
        $statusLabel = $statusLabels[$plannedWorkStatus] ?? ucfirst(str_replace('_', ' ', $plannedWorkStatus));
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #eef2ff; border-left: 4px solid #6366f1; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #4338ca;\"><strong>📊 Planned Work Status:</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #4338ca;\">$statusLabel</p>
          </div>";
    }
    
    // Add Work Notes if available
    $plannedWorkNotes = trim($submissionData['planned_work_notes'] ?? '');
    if (!empty($plannedWorkNotes)) {
        $workNotesCount = $countItems($plannedWorkNotes);
        $html_body .= "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0fdfa; border-left: 4px solid #14b8a6; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #0f766e;\"><strong>📝 Work Notes" . ($workNotesCount > 0 ? " ($workNotesCount)" : "") . ":</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #0f766e; white-space: pre-line;\">" . htmlspecialchars($plannedWorkNotes) . "</p>
          </div>";
    }
    
    $html_body .= "
          <p style=\"font-size: 14px; margin-bottom: 0; margin-top: 18px;\"><strong>Submitted On:</strong> <span style=\"font-weight: normal;\">" . date('Y-m-d H:i:s') . "</span></p>
        </div>
        
        <!-- Footer -->
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated notification from BugRicer. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
        
      </div>
    </div>
    ";
    
    // Build planned projects text
    $plannedProjectsText = "";
    if (!empty($plannedProjects) && is_array($plannedProjects)) {
        $projectNames = [];
        if (isset($submissionData['_db_conn']) && $submissionData['_db_conn']) {
            try {
                $conn = $submissionData['_db_conn'];
                $placeholders = str_repeat('?,', count($plannedProjects) - 1) . '?';
                $projectStmt = $conn->prepare("SELECT id, name FROM projects WHERE id IN ($placeholders)");
                $projectStmt->execute($plannedProjects);
                $projectRows = $projectStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($projectRows as $row) {
                    $projectNames[] = $row['name'];
                }
            } catch (Exception $e) {
                error_log("⚠️ Could not fetch project names for email text: " . $e->getMessage());
                $projectNames = $plannedProjects; // Fallback to IDs
            }
        } else {
            $projectNames = $plannedProjects; // Fallback to IDs
        }
        
        if (!empty($projectNames)) {
            $plannedProjectsText = "Projects: " . implode(', ', $projectNames) . "\n";
        }
    }
    
    $plannedWorkText = !empty($plannedWork) ? "Planned Work:\n" . $plannedWork . "\n\n" : "";
    
    // Add Planned Work Status if available
    $plannedWorkStatus = $submissionData['planned_work_status'] ?? null;
    $plannedWorkStatusText = "";
    if (!empty($plannedWorkStatus) && $plannedWorkStatus !== 'not_started') {
        $statusLabels = [
            'not_started' => 'Not Started',
            'in_progress' => 'In Progress',
            'completed' => 'Completed',
            'on_hold' => 'On Hold',
            'blocked' => 'Blocked',
            'cancelled' => 'Cancelled'
        ];
        $statusLabel = $statusLabels[$plannedWorkStatus] ?? ucfirst(str_replace('_', ' ', $plannedWorkStatus));
        $plannedWorkStatusText = "📊 Planned Work Status: $statusLabel\n\n";
    }
    
    // Add Work Notes if available
    $plannedWorkNotes = trim($submissionData['planned_work_notes'] ?? '');
    $workNotesText = "";
    if (!empty($plannedWorkNotes)) {
        $workNotesCount = $countItems($plannedWorkNotes);
        $workNotesText = "📝 Work Notes" . ($workNotesCount > 0 ? " ($workNotesCount)" : "") . ":\n" . $plannedWorkNotes . "\n\n";
    }
    
    $planningSection = (!empty($plannedProjectsText) || !empty($plannedWorkText) || !empty($plannedWorkStatusText) || !empty($workNotesText)) ? "Plan & projects:\n" . $plannedProjectsText . $plannedWorkText . $plannedWorkStatusText . $workNotesText . "\n" : "";
    
    $text_body = "
Daily Checkout — $userName ($actionText)

Date: $dateFormatted
Check-in: $timeFormatted IST
Check-out: $checkOutFormatted IST
Hours logged: $hours" . ((float)$overtimeHours > 0 ? "
Regular: $regularHours · OT: $overtimeHours" : "") . "
" . $policyText . "
Month totals ($periodLabel): $totalWorkingDays days · $totalHoursCompleted hours

" . $planningSection . ($completedCount > 0 ? "Completed ($completedCount):\n" . $completedTasks . "\n\n" : "") . 
($pendingCount > 0 ? "Pending ($pendingCount):\n" . $pendingTasks . "\n\n" : "") .
($ongoingCount > 0 ? "Ongoing ($ongoingCount):\n" . $ongoingTasks . "\n\n" : "") .
($upcomingCount > 0 ? "Upcoming ($upcomingCount):\n" . $upcomingTasks . "\n\n" : "") . 
"Logged: " . date('Y-m-d H:i:s') . " IST

© " . date('Y') . " BugRicer · Attendance
    ";
    
    // Send to all admin emails
    error_log("📧 sendDailyWorkUpdateEmailToAdmins called with " . count($adminEmails) . " admin emails");
    
    $results = [];
    foreach ($adminEmails as $adminEmail) {
        if (empty(trim($adminEmail))) {
            error_log("⚠️ Skipping empty admin email");
            continue;
        }
        error_log("📧 Attempting to send daily work update email to: $adminEmail");
        $result = sendEmail($adminEmail, $subject, $html_body, $text_body);
        $results[$adminEmail] = $result;
        if ($result) {
            error_log("✅ Successfully sent daily work update email to: $adminEmail");
        } else {
            error_log("❌ Failed to send daily work update email to: $adminEmail");
        }
    }
    
    error_log("📧 Email sending complete. Results: " . json_encode($results));
    return $results;
}

function br_weekly_report_email_bullets($text): string
{
    $raw = trim((string)$text);
    if ($raw === '') {
        return '<li>—</li>';
    }
    $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
    $items = [];
    foreach ($lines as $line) {
        $line = trim((string)$line);
        $line = preg_replace('/^[-*•]\s*/u', '', $line) ?? $line;
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $items[] = '<li>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    return !empty($items) ? implode('', $items) : '<li>—</li>';
}

function br_weekly_report_email_text_block($text): string
{
    $raw = trim((string)$text);
    if ($raw === '') {
        return "- —\n";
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
    return (!empty($out) ? implode("\n", $out) : '- —') . "\n";
}

function sendWeeklyReportEmailToAdmins(array $adminEmails, array $report): array
{
    $userName = htmlspecialchars((string)($report['user_name'] ?? 'User'), ENT_QUOTES, 'UTF-8');
    $dateLabel = htmlspecialchars((string)($report['date_label'] ?? ''), ENT_QUOTES, 'UTF-8');
    $weekLabel = htmlspecialchars((string)($report['week_label'] ?? ''), ENT_QUOTES, 'UTF-8');
    $completedHtml = br_weekly_report_email_bullets($report['work_completed'] ?? '');
    $wipHtml = br_weekly_report_email_bullets($report['work_in_progress'] ?? '');
    $blockersHtml = br_weekly_report_email_bullets($report['issues_blockers'] ?? 'No major blockers.');
    $planHtml = br_weekly_report_email_bullets($report['plan_next_week'] ?? '');
    $attendanceText = trim((string)($report['attendance_text'] ?? ''));
    $attendanceHtml = $attendanceText !== ''
        ? '<pre style="margin:0 0 18px 0;padding:12px;background:#f8fafc;border-radius:8px;font-size:13px;white-space:pre-wrap;">'
            . htmlspecialchars($attendanceText, ENT_QUOTES, 'UTF-8')
            . '</pre>'
        : '';

    $filedLate = !empty($report['filed_late']);
    $filedOnLabel = htmlspecialchars((string)($report['filed_on_label'] ?? ''), ENT_QUOTES, 'UTF-8');
    $lateHtml = $filedLate
        ? "<p style=\"margin: 0 0 20px 0; padding: 10px 12px; font-size: 13px; color: #9a3412; background-color: #fff7ed; border-radius: 8px;\"><strong>Filed late</strong> on {$filedOnLabel}</p>"
        : '';

    $subject = 'Weekly Report · ' . ($report['user_name'] ?? 'User') . ($filedLate ? ' (filed late)' : '');

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        <div style=\"background-color: #4f46e5; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 22px;\">Weekly Report</h1>
          <p style=\"margin: 5px 0 0 0; font-size: 15px;\">{$userName}</p>
        </div>
        <div style=\"padding: 24px;\">
          <p style=\"margin: 0 0 4px 0; font-size: 14px; color: #334155;\"><strong>Name:</strong> {$userName}</p>
          <p style=\"margin: 0 0 4px 0; font-size: 14px; color: #334155;\"><strong>Date:</strong> {$dateLabel}</p>
          <p style=\"margin: 0 0 20px 0; font-size: 14px; color: #334155;\"><strong>Week:</strong> {$weekLabel}</p>
          {$lateHtml}

          <h3 style=\"margin: 0 0 8px 0; font-size: 16px; color: #1e293b;\">Work Completed This Week</h3>
          <ul style=\"margin: 0 0 18px 0; padding-left: 20px;\">{$completedHtml}</ul>

          <h3 style=\"margin: 0 0 8px 0; font-size: 16px; color: #1e293b;\">Work in Progress</h3>
          <ul style=\"margin: 0 0 18px 0; padding-left: 20px;\">{$wipHtml}</ul>

          <h3 style=\"margin: 0 0 8px 0; font-size: 16px; color: #1e293b;\">Issues / Blockers</h3>
          <ul style=\"margin: 0 0 18px 0; padding-left: 20px;\">{$blockersHtml}</ul>

          <h3 style=\"margin: 0 0 8px 0; font-size: 16px; color: #1e293b;\">Plan for Next Week</h3>
          <ul style=\"margin: 0 0 18px 0; padding-left: 20px;\">{$planHtml}</ul>
          " . ($attendanceHtml !== '' ? "<h3 style=\"margin: 0 0 8px 0; font-size: 16px; color: #1e293b;\">Weekly Attendance Summary</h3>{$attendanceHtml}" : '') . "
        </div>
        <div style=\"padding: 14px 20px; background-color: #f8fafc; color: #64748b; font-size: 12px; text-align: center;\">
          © " . date('Y') . " BugRicer · Weekly Report
        </div>
      </div>
    </div>";

    $plainName = (string)($report['user_name'] ?? 'User');
    $text_body = "WEEKLY REPORT\n\n"
        . "Name: {$plainName}\n"
        . "Date: " . ($report['date_label'] ?? '') . "\n"
        . "Week: " . ($report['week_label'] ?? '') . "\n\n"
        . "Work Completed This Week\n"
        . br_weekly_report_email_text_block($report['work_completed'] ?? '') . "\n"
        . "Work in Progress\n"
        . br_weekly_report_email_text_block($report['work_in_progress'] ?? '') . "\n"
        . "Issues / Blockers\n"
        . br_weekly_report_email_text_block($report['issues_blockers'] ?? 'No major blockers.') . "\n"
        . "Plan for Next Week\n"
        . br_weekly_report_email_text_block($report['plan_next_week'] ?? '')
        . ($attendanceText !== '' ? "\n\n" . $attendanceText : '');

    $results = [];
    foreach ($adminEmails as $adminEmail) {
        $adminEmail = trim((string)$adminEmail);
        if ($adminEmail === '') {
            continue;
        }
        $results[$adminEmail] = sendEmail($adminEmail, $subject, $html_body, $text_body);
    }
    return $results;
}

function sendProjectMemberAddedEmail($email, $username, $projectName, $projectRole, $addedByName, $projectLink) {
    $subject = "Added to Project - BugRicer";
    
    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        
        <!-- Header -->
        <div style=\"background-color: #2563eb; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 24px; display: flex; align-items: center; justify-content: center;\">
            <img src=\"https://bugs.bugricer.com/icon-192.png\" alt=\"BugRicer\" style=\"width: 32px; height: 32px; margin-right: 10px; vertical-align: middle;\">
            BugRicer Notification
          </h1>
          <p style=\"margin: 5px 0 0 0; font-size: 16px;\">Added to Project</p>
        </div>
        
        <!-- Body -->
        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <h3 style=\"margin-top: 0; color: #1e293b; font-size: 18px;\">Hello $username,</h3>
          <p style=\"white-space: pre-line; margin-bottom: 15px; font-size: 14px;\">Great news! You've been added to a project on BugRicer. You can now collaborate with your team, track bugs, and manage tasks.</p>
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0f9ff; border-left: 4px solid #0ea5e9; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #0c4a6e;\"><strong>📋 Project Details:</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Project:</strong> " . htmlspecialchars($projectName) . "</p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Your Role:</strong> " . htmlspecialchars(ucfirst($projectRole)) . "</p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Added by:</strong> " . htmlspecialchars($addedByName) . "</p>
          </div>
          
          <div style=\"margin: 20px 0; text-align: center;\">
            <a href=\"" . htmlspecialchars($projectLink) . "\" style=\"background-color: #2563eb; color: #ffffff; padding: 12px 25px; text-decoration: none; border-radius: 5px; display: inline-block; font-weight: 500; font-size: 16px;\">View Project</a>
          </div>
          
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0fdf4; border-left: 4px solid #22c55e; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #166534;\"><strong>🎯 What You Can Do:</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #166534;\">• View and manage project bugs<br/>• Access shared tasks and updates<br/>• Collaborate with team members<br/>• Track project progress</p>
          </div>
          
          <p style=\"font-size: 14px; margin-bottom: 0;\">If you have any questions or need assistance, please don't hesitate to contact our support team.</p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        
        <!-- Footer -->
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated notification from BugRicer. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
        
      </div>
    </div>
    ";
    
    $text_body = "
Added to Project - BugRicer

Hello $username,

Great news! You've been added to a project on BugRicer. You can now collaborate with your team, track bugs, and manage tasks.

Project Details:
Project: " . htmlspecialchars($projectName) . "
Your Role: " . htmlspecialchars(ucfirst($projectRole)) . "
Added by: " . htmlspecialchars($addedByName) . "

View Project: " . htmlspecialchars($projectLink) . "

What You Can Do:
• View and manage project bugs
• Access shared tasks and updates
• Collaborate with team members
• Track project progress

If you have any questions or need assistance, please don't hesitate to contact our support team.

Best regards,
The BugRicer Team

© " . date('Y') . " BugRicer. All rights reserved.
    ";
    
    return sendEmail($email, $subject, $html_body, $text_body);
}

function sendCheckInNotificationEmail(
    $adminEmail,
    $username,
    $checkInTime,
    $date,
    $plannedProjects = null,
    $plannedWork = null,
    $yesterdaySummary = null,
    $attendanceMeta = null
) {
    require_once __DIR__ . '/attendance_messages.php';

    $meta = is_array($attendanceMeta) ? $attendanceMeta : [];
    $isLate = !empty($meta['is_late']);
    $modeShort = br_attendance_work_mode_short($meta['work_mode'] ?? null);
    $subjectBits = ['Check-in', $username];
    if ($modeShort !== '—') {
        $subjectBits[] = $modeShort;
    }
    if ($isLate) {
        $subjectBits[] = 'Late';
    }
    $subject = implode(' · ', $subjectBits);

    $dateFormatted = date('D, M j, Y', strtotime($date));
    $timeFormatted = date('h:i A', strtotime($checkInTime));

    $projectsList = 'None specified';
    if (!empty($plannedProjects)) {
        if (is_array($plannedProjects)) {
            $projectsList = implode(', ', array_filter(array_map(function ($p) {
                return is_array($p) ? trim((string)($p['name'] ?? $p['id'] ?? '')) : trim((string)$p);
            }, $plannedProjects)));
            if ($projectsList === '') {
                $projectsList = 'None specified';
            }
        } else {
            $projectsList = (string)$plannedProjects;
        }
    }

    $workText = !empty($plannedWork) ? trim((string)$plannedWork) : 'No planned work specified';

    $formatTime = static function ($value) {
        if (empty($value)) {
            return '—';
        }
        $ts = strtotime((string)$value);
        return $ts ? date('h:i A', $ts) : '—';
    };
    $formatHours = static function ($hours) {
        $h = round((float)$hours, 2);
        if (abs($h - (int)$h) < 0.001) {
            return (string)(int)$h;
        }
        return rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.');
    };

    $yesterdayHtml = '';
    $yesterdayText = '';
    if (is_array($yesterdaySummary) && !empty($yesterdaySummary['has_record'])) {
        $yDate = $yesterdaySummary['date'] ?? null;
        $yDateLabel = $yDate ? date('D, M j, Y', strtotime((string)$yDate)) : 'Previous day';
        $yIn = $formatTime($yesterdaySummary['check_in_time'] ?? null);
        $yOut = $formatTime($yesterdaySummary['check_out_time'] ?? null);
        $yHours = $formatHours($yesterdaySummary['hours_today'] ?? 0);
        $yOt = $formatHours($yesterdaySummary['overtime_hours'] ?? 0);
        $yMode = br_attendance_work_mode_label($yesterdaySummary['work_mode'] ?? null);

        $yesterdayHtml = "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #eef2ff; border-left: 4px solid #6366f1; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #3730a3;\"><strong>Yesterday — " . htmlspecialchars($yDateLabel) . "</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #3730a3;\"><strong>Check-in:</strong> " . htmlspecialchars($yIn) . "</p>
            <p style=\"margin: 0; font-size: 14px; color: #3730a3;\"><strong>Check-out:</strong> " . htmlspecialchars($yOut) . "</p>
            <p style=\"margin: 0; font-size: 14px; color: #3730a3;\"><strong>Location:</strong> " . htmlspecialchars($yMode) . "</p>
            <p style=\"margin: 0; font-size: 14px; color: #3730a3;\"><strong>Hours:</strong> " . htmlspecialchars($yHours) . " · <strong>OT:</strong> " . htmlspecialchars($yOt) . "</p>
          </div>";

        $yesterdayText = "
Yesterday — " . $yDateLabel . "
Check-in: " . $yIn . "
Check-out: " . $yOut . "
Location: " . $yMode . "
Hours: " . $yHours . " · OT: " . $yOt . "
";
    } else {
        $yesterdayHtml = "
          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f8fafc; border-left: 4px solid #94a3b8; border-radius: 4px;\">
            <p style=\"margin: 0; font-size: 14px; color: #475569;\"><strong>Yesterday:</strong> No attendance record found.</p>
          </div>";
        $yesterdayText = "
Yesterday: No attendance record found.
";
    }

    $headerBg = $isLate ? '#ea580c' : '#059669';
    $headerSub = $isLate ? 'Late attendance alert' : 'Attendance alert';
    $policyHtml = br_attendance_email_meta_html($meta);
    $policyText = br_attendance_email_meta_text($meta);

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">

        <div style=\"background-color: {$headerBg}; color: #ffffff; padding: 20px; text-align: center;\">
           <h1 style=\"margin: 0; font-size: 22px;\">Team Check-in</h1>
          <p style=\"margin: 6px 0 0 0; font-size: 14px; opacity: 0.95;\">{$headerSub}</p>
        </div>

        <div style=\"padding: 20px; border-bottom: 1px solid #e2e8f0;\">
          <p style=\"margin: 0 0 16px 0; font-size: 14px;\"><strong>" . htmlspecialchars($username) . "</strong> has started the work day.</p>

          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0fdf4; border-left: 4px solid #10b981; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #166534;\"><strong>Today — " . htmlspecialchars($dateFormatted) . "</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #166534;\"><strong>Check-in:</strong> " . htmlspecialchars($timeFormatted) . " IST</p>
          </div>

          " . $policyHtml . "

          <div style=\"margin-bottom: 15px; padding: 12px; background-color: #f0f9ff; border-left: 4px solid #0ea5e9; border-radius: 4px;\">
            <p style=\"margin: 0 0 8px 0; font-size: 14px; font-weight: 600; color: #0c4a6e;\"><strong>Today's Plan</strong></p>
            <p style=\"margin: 0; font-size: 14px; color: #0c4a6e;\"><strong>Projects:</strong> " . htmlspecialchars($projectsList) . "</p>
            <p style=\"margin: 8px 0 0 0; font-size: 14px; color: #0c4a6e; white-space: pre-wrap;\"><strong>Work focus:</strong> " . htmlspecialchars($workText) . "</p>
          </div>

          " . $yesterdayHtml . "

          <p style=\"font-size: 13px; color: #64748b; margin-bottom: 0;\">Policy reminder: Office check-in requires GPS within the office radius. WFH does not. Late after 10:00 AM IST (Mon–Sat) counts toward Office-only weeks.</p>
        </div>

        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">Automated attendance notification from BugRicer · Asia/Kolkata</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>

      </div>
    </div>
    ";

    $text_body = "
Team Check-in — BugRicer

" . $username . " has started the work day.

Today — " . $dateFormatted . "
Check-in: " . $timeFormatted . " IST
" . $policyText . "
Today's Plan
Projects: " . $projectsList . "
Work focus: " . $workText . "
" . $yesterdayText . "
Policy: Office check-in requires GPS within office radius. WFH does not. Late after 10:00 AM IST (Mon–Sat) counts toward Office-only weeks.

© " . date('Y') . " BugRicer. All rights reserved.
    ";

    return sendEmail($adminEmail, $subject, $html_body, $text_body);
}

/**
 * Email admins when a CODO compliance rule is marked verified.
 */
function sendComplianceVerifiedEmail(
    $adminEmail,
    $verifierName,
    $projectName,
    $phaseLabel,
    $ruleTitle,
    $ruleKey = null,
    $complianceUrl = null
) {
    $subject = 'Compliance verified — ' . $projectName;
    $ruleDisplay = trim((string) $ruleTitle) !== '' ? trim((string) $ruleTitle) : (string) $ruleKey;
    $url = $complianceUrl ?: 'https://bugs.bugricer.com';

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        <div style=\"background-color: #2563eb; color: #ffffff; padding: 20px; text-align: center;\">
          <h1 style=\"margin: 0; font-size: 22px;\">Compliance Verified</h1>
          <p style=\"margin: 6px 0 0 0; font-size: 14px; opacity: 0.95;\">CODO verification alert</p>
        </div>
        <div style=\"padding: 24px;\">
          <p style=\"font-size: 15px; margin-top: 0;\">
            <strong>" . htmlspecialchars((string) $verifierName) . "</strong> marked a compliance rule as verified.
          </p>
          <div style=\"margin: 18px 0; padding: 14px; background-color: #eff6ff; border-left: 4px solid #2563eb; border-radius: 4px;\">
            <p style=\"margin: 0; font-size: 14px; color: #1e3a8a;\"><strong>Project:</strong> " . htmlspecialchars((string) $projectName) . "</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: #1e3a8a;\"><strong>Phase:</strong> " . htmlspecialchars((string) $phaseLabel) . "</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: #1e3a8a;\"><strong>Rule:</strong> " . htmlspecialchars((string) $ruleDisplay) . "</p>
          </div>
          <p style=\"text-align: center; margin: 24px 0 8px 0;\">
            <a href=\"" . htmlspecialchars((string) $url) . "\"
               style=\"display: inline-block; background-color: #2563eb; color: #ffffff; text-decoration: none; padding: 12px 22px; border-radius: 8px; font-weight: 600;\">
              Open Compliance
            </a>
          </p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">Automated compliance notification from BugRicer.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
      </div>
    </div>
    ";

    $text_body = "
Compliance Verified — BugRicer

" . $verifierName . " marked a compliance rule as verified.

Project: " . $projectName . "
Phase: " . $phaseLabel . "
Rule: " . $ruleDisplay . "

Open: " . $url . "

Best regards,
The BugRicer Team
";

    return sendEmail($adminEmail, $subject, $html_body, $text_body);
}

/**
 * Email project members/admins about upcoming, due, or overdue project timeline milestones.
 */
function sendProjectDeadlineReminderEmail(
    $email,
    $username,
    $projectName,
    $milestoneLabel,
    $milestoneDate,
    $reminderOffset,
    $projectUrl = null
) {
    $offset = (int) $reminderOffset;
    $safeName = htmlspecialchars((string) ($username ?: 'there'));
    $safeProject = htmlspecialchars((string) $projectName);
    $safeMilestone = htmlspecialchars((string) $milestoneLabel);
    $dateTs = strtotime((string) $milestoneDate);
    $dateLabel = $dateTs ? date('l, F j, Y', $dateTs) : htmlspecialchars((string) $milestoneDate);
    $url = $projectUrl ?: 'https://bugs.bugricer.com';

    if ($offset > 0) {
        $headline = $offset === 1 ? 'Milestone tomorrow' : "Milestone in {$offset} days";
        $urgency = $offset === 1
            ? 'This milestone is tomorrow — please confirm the team is on track.'
            : "This milestone is coming up in {$offset} days.";
        $accent = '#2563eb';
        $bg = '#eff6ff';
        $text = '#1e3a8a';
    } elseif ($offset === 0) {
        $headline = 'Milestone due today';
        $urgency = 'This milestone is due today. Please review progress and next steps.';
        $accent = '#d97706';
        $bg = '#fffbeb';
        $text = '#92400e';
    } else {
        $overdueDays = abs($offset);
        $headline = 'Milestone overdue';
        $urgency = "This milestone is {$overdueDays} day" . ($overdueDays === 1 ? '' : 's') . ' overdue.';
        $accent = '#dc2626';
        $bg = '#fef2f2';
        $text = '#991b1b';
    }

    $subject = $headline . ' — ' . $projectName;

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 16px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.08);\">
        <div style=\"background-color: {$accent}; color: #ffffff; padding: 20px; text-align: center;\">
          <h1 style=\"margin: 0; font-size: 22px;\">" . htmlspecialchars($headline) . "</h1>
          <p style=\"margin: 6px 0 0 0; font-size: 14px; opacity: 0.95;\">Project timeline reminder</p>
        </div>
        <div style=\"padding: 24px;\">
          <p style=\"font-size: 15px; margin-top: 0;\">Hello {$safeName},</p>
          <p style=\"font-size: 14px;\">{$urgency}</p>
          <div style=\"margin: 18px 0; padding: 14px; background-color: {$bg}; border-left: 4px solid {$accent}; border-radius: 12px;\">
            <p style=\"margin: 0; font-size: 14px; color: {$text};\"><strong>Project:</strong> {$safeProject}</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: {$text};\"><strong>Milestone:</strong> {$safeMilestone}</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: {$text};\"><strong>Date:</strong> {$dateLabel}</p>
          </div>
          <p style=\"text-align: center; margin: 24px 0 8px 0;\">
            <a href=\"" . htmlspecialchars((string) $url) . "\"
               style=\"display: inline-block; background-color: {$accent}; color: #ffffff; text-decoration: none; padding: 12px 22px; border-radius: 12px; font-weight: 600;\">
              Open Project
            </a>
          </p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">This is an automated reminder from BugRicer. Please do not reply to this email.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
      </div>
    </div>
    ";

    $text_body = "
{$headline} — BugRicer

Hello " . ($username ?: 'there') . ",

{$urgency}

Project: {$projectName}
Milestone: {$milestoneLabel}
Date: {$dateLabel}

Open project: {$url}

Best regards,
The BugRicer Team
";

    return sendEmail($email, $subject, $html_body, $text_body);
}

/**
 * Email admins when a user marks a Common CODO rule status.
 */
function sendCodoRuleStatusEmail(
    $adminEmail,
    $username,
    $ruleTitle,
    $ruleKey,
    $phase,
    $status,
    $codoUrl = null
) {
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
    // Why: Open button must land on this rule card, not the full rules list.
    if (trim((string) $ruleKey) !== '' && strpos($url, 'focus=') === false) {
        $sep = strpos($url, '?') !== false ? '&' : '?';
        $url .= $sep . http_build_query([
            'tab' => 'all',
            'focus' => (string) $ruleKey,
        ]);
    }

    if ($statusKey === 'doubt') {
        $accent = '#d97706';
        $bg = '#fffbeb';
        $text = '#92400e';
    } elseif ($statusKey === 'not_required') {
        $accent = '#64748b';
        $bg = '#f8fafc';
        $text = '#334155';
    } else {
        $accent = '#16a34a';
        $bg = '#f0fdf4';
        $text = '#166534';
    }

    $subject = "CODO {$statusLabel} — {$titleDisplay}";
    $safeUser = htmlspecialchars((string) $username);
    $safeTitle = htmlspecialchars((string) $titleDisplay);
    $safeKey = htmlspecialchars((string) $ruleKey);
    $safePhase = htmlspecialchars((string) $phaseLabel);
    $safeStatus = htmlspecialchars((string) $statusLabel);

    $html_body = "
    <div style=\"font-family: 'Segoe UI', Arial, sans-serif; line-height: 1.6; color: #333; background-color: #f4f7f6; padding: 20px;\">
      <div style=\"max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1);\">
        <div style=\"background-color: {$accent}; color: #ffffff; padding: 20px; text-align: center;\">
          <h1 style=\"margin: 0; font-size: 22px;\">BugRicer Rules Response</h1>
          <p style=\"margin: 6px 0 0 0; font-size: 14px; opacity: 0.95;\">{$safeStatus}</p>
        </div>
        <div style=\"padding: 24px;\">
          <p style=\"font-size: 15px; margin-top: 0;\">
            <strong>{$safeUser}</strong> marked a BugRicer Rules entry as <strong>{$safeStatus}</strong>.
          </p>
          <div style=\"margin: 18px 0; padding: 14px; background-color: {$bg}; border-left: 4px solid {$accent}; border-radius: 4px;\">
            <p style=\"margin: 0; font-size: 14px; color: {$text};\"><strong>Rule:</strong> {$safeTitle}</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: {$text};\"><strong>Key:</strong> {$safeKey}</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: {$text};\"><strong>Phase:</strong> {$safePhase}</p>
            <p style=\"margin: 6px 0 0 0; font-size: 14px; color: {$text};\"><strong>Status:</strong> {$safeStatus}</p>
          </div>
          <p style=\"text-align: center; margin: 24px 0 8px 0;\">
            <a href=\"" . htmlspecialchars((string) $url) . "\"
               style=\"display: inline-block; background-color: {$accent}; color: #ffffff; text-decoration: none; padding: 12px 22px; border-radius: 8px; font-weight: 600;\">
              Open this rule
            </a>
          </p>
          <p style=\"font-size: 14px; margin-bottom: 0;\">Best regards,<br>The BugRicer Team</p>
        </div>
        <div style=\"background-color: #f8fafc; color: #64748b; padding: 20px; text-align: center; font-size: 12px;\">
          <p style=\"margin: 0;\">Automated BugRicer Rules notification.</p>
          <p style=\"margin: 5px 0 0 0;\">&copy; " . date('Y') . " BugRicer. All rights reserved.</p>
        </div>
      </div>
    </div>
    ";

    $text_body = "
BugRicer Rules Response — BugRicer

{$username} marked a BugRicer Rules entry as {$statusLabel}.

Rule: {$titleDisplay}
Key: {$ruleKey}
Phase: {$phaseLabel}
Status: {$statusLabel}

Open: {$url}

Best regards,
The BugRicer Team
";

    return sendEmail($adminEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Alert admins when a teammate requests same-day WFH approval.
 */
function sendWfhRequestNotificationEmail($adminEmail, $username, $date, $userNote = null)
{
    $dateFormatted = date('D, M j, Y', strtotime($date));
    $subject = "WFH request · {$username} · {$dateFormatted}";
    $noteHtml = $userNote
        ? '<p style="margin:12px 0 0;"><strong>Note:</strong> ' . htmlspecialchars((string)$userNote, ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $noteText = $userNote ? "\nNote: {$userNote}\n" : '';

    $base = 'https://bugs.bugricer.com';
    if (function_exists('getFrontendBaseUrl')) {
        $base = rtrim(getFrontendBaseUrl(), '/');
    } elseif (
        isset($_SERVER['HTTP_HOST']) &&
        (strpos((string) $_SERVER['HTTP_HOST'], 'localhost') !== false ||
            strpos((string) $_SERVER['HTTP_HOST'], '127.0.0.1') !== false)
    ) {
        $base = 'http://localhost:8080';
    }
    $reviewUrl = $base . '/admin/attendance-exceptions';
    $safeUrl = htmlspecialchars($reviewUrl, ENT_QUOTES, 'UTF-8');

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: linear-gradient(135deg,#0ea5e9,#10b981); padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">WFH request</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p><strong>" . htmlspecialchars((string)$username, ENT_QUOTES, 'UTF-8') . "</strong> requested work-from-home for <strong>{$dateFormatted}</strong>.</p>
        {$noteHtml}
        <p style=\"margin-top:16px;\">
          <a href=\"{$safeUrl}\" style=\"display:inline-block;background:#0ea5e9;color:#fff;text-decoration:none;padding:10px 16px;border-radius:10px;font-weight:600;\">
            Open Attendance exceptions
          </a>
        </p>
        <p style=\"margin-top:12px;color:#64748b;font-size:12px;word-break:break-all;\">{$safeUrl}</p>
      </div>
    </div>";

    $text_body = "WFH request — BugRicer\n\n{$username} requested WFH for {$dateFormatted}.{$noteText}\nOpen Attendance exceptions to approve or reject.\n\n{$reviewUrl}\n";

    return sendEmail($adminEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Tell the requester when their WFH request was approved or rejected.
 */
function sendWfhRequestDecisionEmail($userEmail, $username, $date, $status, $adminNote = null)
{
    $dateFormatted = date('D, M j, Y', strtotime($date));
    $approved = strtolower((string)$status) === 'approved';
    $subject = ($approved ? 'WFH approved' : 'WFH rejected') . " · {$dateFormatted}";
    $headline = $approved
        ? 'Your WFH request was approved'
        : 'Your WFH request was rejected';
    $bodyLine = $approved
        ? 'You can check in as WFH for this day on BugUpdate.'
        : 'Office check-in still applies unless an admin grants an exception.';
    $noteHtml = $adminNote
        ? '<p style="margin:12px 0 0;"><strong>Admin note:</strong> ' . htmlspecialchars((string)$adminNote, ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $noteText = $adminNote ? "\nAdmin note: {$adminNote}\n" : '';
    $color = $approved ? '#10b981' : '#f43f5e';

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: {$color}; padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">{$headline}</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi " . htmlspecialchars((string)$username, ENT_QUOTES, 'UTF-8') . ",</p>
        <p>Date: <strong>{$dateFormatted}</strong></p>
        <p>{$bodyLine}</p>
        {$noteHtml}
      </div>
    </div>";

    $text_body = "{$headline} — BugRicer\n\nDate: {$dateFormatted}\n{$bodyLine}{$noteText}\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Tell the employee when an admin unmarks a late check-in (push companion channels).
 *
 * @param list<string>|string $dateOrDates
 */
function sendLateForgivenEmail($userEmail, $username, $dateOrDates, $adminNote = null, $adminName = null)
{
    require_once __DIR__ . '/attendance_messages.php';
    $dates = is_array($dateOrDates) ? $dateOrDates : [(string)$dateOrDates];
    $copy = br_late_forgiven_copy(
        (string)$username,
        $dates,
        $adminNote !== null ? (string)$adminNote : null,
        $adminName !== null ? (string)$adminName : null
    );

    $safeName = htmlspecialchars((string)$copy['username'], ENT_QUOTES, 'UTF-8');
    $safeSummary = htmlspecialchars((string)$copy['summary'], ENT_QUOTES, 'UTF-8');
    $safeDate = htmlspecialchars((string)$copy['date_label'], ENT_QUOTES, 'UTF-8');
    $noteHtml = !empty($copy['note'])
        ? '<p style="margin:12px 0 0;"><strong>Admin note:</strong> '
            . htmlspecialchars((string)$copy['note'], ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $byHtml = !empty($copy['admin_name'])
        ? '<p style="margin:8px 0 0;color:#64748b;font-size:13px;">Unmarked by '
            . htmlspecialchars((string)$copy['admin_name'], ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $noteText = !empty($copy['note']) ? "\nAdmin note: {$copy['note']}\n" : '';
    $byText = !empty($copy['admin_name']) ? "\nUnmarked by: {$copy['admin_name']}\n" : '';

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: #10b981; padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">" . htmlspecialchars((string)$copy['headline'], ENT_QUOTES, 'UTF-8') . "</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>Date: <strong>{$safeDate}</strong></p>
        <p>{$safeSummary}</p>
        {$noteHtml}
        {$byHtml}
        <p style=\"margin-top:16px;color:#64748b;font-size:13px;\">Open BugUpdate to see your updated attendance status.</p>
      </div>
    </div>";

    $text_body = "{$copy['headline']} — BugRicer\n\nDate: {$copy['date_label']}\n{$copy['summary']}{$noteText}{$byText}\n";

    return sendEmail($userEmail, (string)$copy['subject'], $html_body, $text_body);
}

/**
 * Why: Alert admins when an employee finishes onboarding and awaits HR verification.
 */
function sendOnboardingSubmittedAdminEmail($adminEmail, $username)
{
    $safeName = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $base = 'https://bugs.bugricer.com';
    if (function_exists('getFrontendBaseUrl')) {
        $base = rtrim(getFrontendBaseUrl(), '/');
    } elseif (
        isset($_SERVER['HTTP_HOST']) &&
        (strpos((string) $_SERVER['HTTP_HOST'], 'localhost') !== false ||
            strpos((string) $_SERVER['HTTP_HOST'], '127.0.0.1') !== false)
    ) {
        $base = 'http://localhost:8080';
    }
    $reviewUrl = $base . '/admin/users?tab=pending';
    $safeUrl = htmlspecialchars($reviewUrl, ENT_QUOTES, 'UTF-8');
    $subject = "Onboarding pending · {$username}";
    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: linear-gradient(135deg,#2563eb,#4f46e5); padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">Onboarding pending review</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p><strong>{$safeName}</strong> submitted onboarding documents (address, statutory, and banking) for verification.</p>
        <p style=\"margin-top:16px;\">
          <a href=\"{$safeUrl}\" style=\"display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:10px 16px;border-radius:10px;font-weight:600;\">
            Review pending onboarding
          </a>
        </p>
        <p style=\"margin-top:12px;color:#64748b;font-size:12px;word-break:break-all;\">{$safeUrl}</p>
      </div>
    </div>";
    $text_body = "Onboarding pending review — BugRicer\n\n{$username} submitted onboarding documents for verification.\n\nReview: {$reviewUrl}\n";
    return sendEmail($adminEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Tell the employee when HR verifies or rejects onboarding documents.
 *
 * @param 'verified'|'rejected'|string $status
 * @param string|null $reasonLabel
 * @param string|null $reasonAction
 */
function sendOnboardingVerificationDecisionEmail(
    $userEmail,
    $username,
    $status,
    $adminUsername = null,
    $reasonLabel = null,
    $reasonAction = null
) {
    $verified = strtolower((string) $status) === 'verified';
    $safeName = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $subject = $verified ? 'Onboarding verified · BugRicer' : 'Onboarding rejected · BugRicer';
    $headline = $verified ? 'Your documents were verified' : 'Your documents were rejected';
    $bodyLine = $verified
        ? 'HR has verified your onboarding documents. You are cleared to continue in BugRicer.'
        : 'HR rejected your onboarding documents. Please follow the next steps below.';
    $reasonHtml = '';
    $reasonText = '';
    if (!$verified) {
        $label = trim((string) $reasonLabel);
        $action = trim((string) $reasonAction);
        if ($label !== '') {
            $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
            $reasonHtml .= '<p style="margin:16px 0 0;"><strong>Reason:</strong> ' . $safeLabel . '</p>';
            $reasonText .= "\nReason: {$label}\n";
        }
        if ($action !== '') {
            $safeAction = htmlspecialchars($action, ENT_QUOTES, 'UTF-8');
            $reasonHtml .= '<p style="margin:8px 0 0;padding:12px;background:#fef2f2;border-radius:12px;color:#9f1239;">'
                . '<strong>Next step:</strong> ' . $safeAction . '</p>';
            $reasonText .= "Next step: {$action}\n";
        }
    }
    $adminHtml = $adminUsername
        ? '<p style="margin:12px 0 0;color:#64748b;font-size:13px;">Reviewed by ' . htmlspecialchars((string) $adminUsername, ENT_QUOTES, 'UTF-8') . '.</p>'
        : '';
    $adminText = $adminUsername ? "\nReviewed by: {$adminUsername}\n" : '';
    $color = $verified ? '#10b981' : '#f43f5e';

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: {$color}; padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">{$headline}</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>{$bodyLine}</p>
        {$reasonHtml}
        {$adminHtml}
        <p style=\"margin-top:16px;color:#64748b;font-size:13px;\">You can also check status on your BugRicer profile.</p>
      </div>
    </div>";

    $text_body = "{$headline} — BugRicer\n\nHi {$username},\n{$bodyLine}{$reasonText}{$adminText}\nCheck your BugRicer profile for status.\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Give the employee a receipt of what they submitted (masked) so they can
 * spot mistakes early and know HR verification is the next step.
 *
 * @param array<string, string> $summary Label => already-masked value
 */
function sendOnboardingSubmittedEmployeeEmail($userEmail, $username, array $summary, $isUpdate = false)
{
    $safeName = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $headline = $isUpdate ? 'Onboarding update received' : 'Onboarding submitted';
    $subject = $headline . ' · BugRicer';
    $intro = $isUpdate
        ? 'Your updated onboarding details were saved and sent to HR for verification.'
        : 'Thanks for completing onboarding. Your details were received and are now pending HR verification.';

    $rowsHtml = '';
    $rowsText = '';
    foreach ($summary as $label => $value) {
        if ($value === '') {
            continue;
        }
        $rowsHtml .= '<tr><td style="padding:8px 12px;color:#64748b;font-size:13px;border-bottom:1px solid #f1f5f9;white-space:nowrap;">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . '</td><td style="padding:8px 12px;color:#0f172a;font-size:13px;border-bottom:1px solid #f1f5f9;">'
            . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '</td></tr>';
        $rowsText .= "{$label}: {$value}\n";
    }

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background:#2563eb;padding:20px;border-radius:12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">{$headline}</h2>
        <p style=\"margin:6px 0 0;color:#dbeafe;font-size:13px;\">Status: Pending HR verification</p>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>{$intro}</p>
        <table style=\"width:100%;border-collapse:collapse;margin:16px 0;border:1px solid #f1f5f9;border-radius:12px;\">{$rowsHtml}</table>
        <p style=\"color:#64748b;font-size:13px;\">Sensitive numbers are masked for your security. If anything looks wrong, update it from your BugRicer profile.</p>
        <p style=\"color:#64748b;font-size:13px;\">You'll get another message once HR verifies your documents.</p>
      </div>
    </div>";

    $text_body = "{$headline} — BugRicer\n\nHi {$username},\n{$intro}\n\n{$rowsText}\nSensitive numbers are masked. Update anything incorrect from your BugRicer profile.\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}

/**
 * Why: HR asks an employee to complete (or review and resubmit) their onboarding
 * profile. The button signs them in and opens the wizard with saved details.
 *
 * @param string $mode complete|update
 */
function sendOnboardingRequestEmail($userEmail, $username, $mode, $link, $note = null, $requestedBy = null)
{
    $isUpdate = $mode === 'update';
    $safeName = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars((string) $link, ENT_QUOTES, 'UTF-8');
    $headline = $isUpdate ? 'Please update your employee profile' : 'Complete your onboarding profile';
    $subject = $headline . ' · BugRicer';
    $intro = $isUpdate
        ? 'HR has asked you to review your employee profile and resubmit it with any corrections. Your saved details are already filled in — just check, fix and submit.'
        : 'HR has asked you to complete your employee onboarding profile. It takes about 5 minutes: contact and address, Aadhaar/PAN, bank details and a profile photo.';
    $note = trim((string) $note);
    $noteHtml = $note !== ''
        ? '<div style="margin:16px 0;padding:12px 14px;border-radius:12px;background:#fff7ed;border:1px solid #fed7aa;color:#9a3412;font-size:13px;"><strong>Note from HR:</strong> '
            . nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')) . '</div>'
        : '';
    $byText = $requestedBy ? ' Requested by ' . htmlspecialchars((string) $requestedBy, ENT_QUOTES, 'UTF-8') . '.' : '';

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background:linear-gradient(135deg,#2563eb,#7c3aed);padding:20px;border-radius:12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">{$headline}</h2>
        <p style=\"margin:6px 0 0;color:#e0e7ff;font-size:13px;\">Employee onboarding · BugRicer</p>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>{$intro}</p>
        {$noteHtml}
        <p style=\"margin:20px 0;\">
          <a href=\"{$safeLink}\" style=\"display:inline-block;background:#2563eb;color:#fff;text-decoration:none;padding:12px 18px;border-radius:12px;font-weight:600;\">
            " . ($isUpdate ? 'Review &amp; resubmit' : 'Complete onboarding') . "
          </a>
        </p>
        <p style=\"color:#64748b;font-size:12px;\">This secure link signs you in automatically and expires in 7 days.{$byText}</p>
        <p style=\"color:#64748b;font-size:12px;word-break:break-all;\">{$safeLink}</p>
      </div>
    </div>";

    $text_body = "{$headline} — BugRicer\n\nHi {$username},\n{$intro}\n"
        . ($note !== '' ? "\nNote from HR: {$note}\n" : '')
        . "\nOpen: {$link}\n\nThis secure link signs you in automatically and expires in 7 days.\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Checkout receipt for the employee — a personal record of what was
 * logged so mistakes are caught the same day, not at month-end payroll.
 *
 * @param array<string, string> $summary Label => display value
 */
function sendWorkCheckoutEmployeeEmail($userEmail, $username, array $summary, $isUpdate = false)
{
    $safeName = htmlspecialchars((string) $username, ENT_QUOTES, 'UTF-8');
    $headline = $isUpdate ? 'Work update revised' : 'Checked out successfully';
    $subject = $headline . ' · ' . ($summary['Date'] ?? date('d M Y')) . ' · BugRicer';
    $intro = $isUpdate
        ? 'Your revised daily work update was saved. Here is what is now on record:'
        : 'Your daily work update was saved. Here is what was recorded today:';

    $rowsHtml = '';
    $rowsText = '';
    foreach ($summary as $label => $value) {
        if ($value === '') {
            continue;
        }
        $rowsHtml .= '<tr><td style="padding:8px 12px;color:#64748b;font-size:13px;border-bottom:1px solid #f1f5f9;white-space:nowrap;vertical-align:top;">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . '</td><td style="padding:8px 12px;color:#0f172a;font-size:13px;border-bottom:1px solid #f1f5f9;">'
            . nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8')) . '</td></tr>';
        $rowsText .= "{$label}: {$value}\n";
    }

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background:linear-gradient(135deg,#f59e0b,#ea580c);padding:20px;border-radius:12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">{$headline}</h2>
        <p style=\"margin:6px 0 0;color:#ffedd5;font-size:13px;\">Daily work update receipt</p>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>{$intro}</p>
        <table style=\"width:100%;border-collapse:collapse;margin:16px 0;border:1px solid #f1f5f9;border-radius:12px;\">{$rowsHtml}</table>
        <p style=\"color:#64748b;font-size:13px;\">Something wrong? You can edit today's update from BugRicer → Daily Update.</p>
      </div>
    </div>";

    $text_body = "{$headline} — BugRicer\n\nHi {$username},\n{$intro}\n\n{$rowsText}\nSomething wrong? Edit it from BugRicer → Daily Update.\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Alert admins / project members when a developer requests access to move or convert a bug.
 */
function sendProjectAccessRequestEmail(
    $recipientEmail,
    $requesterName,
    $projectName,
    $bugTitle,
    $intentLabel,
    $reviewUrl,
    $userNote = null
) {
    $subject = "Project access request · {$requesterName} · {$projectName}";
    $noteHtml = $userNote
        ? '<p style="margin:12px 0 0;"><strong>Note:</strong> ' . htmlspecialchars((string) $userNote, ENT_QUOTES, 'UTF-8') . '</p>'
        : '';
    $noteText = $userNote ? "\nNote: {$userNote}\n" : '';
    $safeUrl = htmlspecialchars((string) $reviewUrl, ENT_QUOTES, 'UTF-8');
    $safeRequester = htmlspecialchars((string) $requesterName, ENT_QUOTES, 'UTF-8');
    $safeProject = htmlspecialchars((string) $projectName, ENT_QUOTES, 'UTF-8');
    $safeBug = htmlspecialchars((string) $bugTitle, ENT_QUOTES, 'UTF-8');
    $safeIntent = htmlspecialchars((string) $intentLabel, ENT_QUOTES, 'UTF-8');

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: linear-gradient(135deg,#6366f1,#0ea5e9); padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">Project access request</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p><strong>{$safeRequester}</strong> wants to <strong>{$safeIntent}</strong> for project <strong>{$safeProject}</strong>.</p>
        <p style=\"margin:8px 0 0;\">Bug: <strong>{$safeBug}</strong></p>
        {$noteHtml}
        <p style=\"margin-top:16px;\">
          <a href=\"{$safeUrl}\" style=\"display:inline-block;background:#6366f1;color:#fff;text-decoration:none;padding:10px 16px;border-radius:10px;font-weight:600;\">
            Open project
          </a>
        </p>
        <p style=\"margin-top:12px;color:#64748b;font-size:12px;word-break:break-all;\">{$safeUrl}</p>
      </div>
    </div>";

    $text_body = "Project access request — BugRicer\n\n{$requesterName} wants to {$intentLabel} \"{$bugTitle}\" into {$projectName}.{$noteText}\nOpen the project to add them as a member:\n\n{$reviewUrl}\n";

    return sendEmail($recipientEmail, $subject, $html_body, $text_body);
}

/**
 * Why: Company Official Leave (8h) — professional email companion to push/WhatsApp.
 */
function sendOfficialLeaveEmail($userEmail, $username, $leaveTitle, $startDate, $endDate = null)
{
    $username = trim((string)$username) !== '' ? (string)$username : 'teammate';
    $leaveTitle = trim((string)$leaveTitle) !== '' ? (string)$leaveTitle : 'Official Leave';
    $startDate = (string)$startDate;
    $endDate = $endDate !== null && $endDate !== '' ? (string)$endDate : $startDate;
    $rangeLabel = $startDate === $endDate
        ? date('D, M j, Y', strtotime($startDate))
        : date('D, M j, Y', strtotime($startDate)) . ' – ' . date('D, M j, Y', strtotime($endDate));

    $safeName = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
    $safeTitle = htmlspecialchars($leaveTitle, ENT_QUOTES, 'UTF-8');
    $safeRange = htmlspecialchars($rangeLabel, ENT_QUOTES, 'UTF-8');
    $subject = "Official Leave · {$leaveTitle} · 8 hours credited";

    $base = 'https://bugs.bugricer.com';
    if (function_exists('getFrontendBaseUrl')) {
        $base = rtrim(getFrontendBaseUrl(), '/');
    } elseif (
        isset($_SERVER['HTTP_HOST']) &&
        (strpos((string)$_SERVER['HTTP_HOST'], 'localhost') !== false ||
            strpos((string)$_SERVER['HTTP_HOST'], '127.0.0.1') !== false)
    ) {
        $base = 'http://localhost:8080';
    }
    $url = $base . '/daily-update';
    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

    $html_body = "
    <div style=\"font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; max-width: 560px; margin: 0 auto;\">
      <div style=\"background: linear-gradient(135deg,#f59e0b,#ea580c); padding: 20px; border-radius: 12px 12px 0 0;\">
        <h2 style=\"margin:0;color:#fff;\">Official Leave · 8 hours credited</h2>
      </div>
      <div style=\"border:1px solid #e5e7eb;border-top:0;padding:20px;border-radius:0 0 12px 12px;\">
        <p>Hi {$safeName},</p>
        <p>Company <strong>Official Leave</strong> has been recorded for you:</p>
        <p style=\"margin:12px 0;padding:12px 14px;background:#fffbeb;border:1px solid #fde68a;border-radius:12px;\">
          <strong>{$safeTitle}</strong><br/>
          <span style=\"color:#92400e;\">{$safeRange}</span><br/>
          <span style=\"color:#b45309;font-weight:600;\">8 work hours credited per day</span>
        </p>
        <p>You do not need to check in. Your Daily Update will show this as Official Leave.</p>
        <p style=\"margin-top:16px;\">
          <a href=\"{$safeUrl}\" style=\"display:inline-block;background:#f59e0b;color:#fff;text-decoration:none;padding:10px 16px;border-radius:10px;font-weight:600;\">
            Open Daily Update
          </a>
        </p>
        <p style=\"margin-top:12px;color:#64748b;font-size:12px;\">BugRicer · Attendance · Asia/Kolkata</p>
      </div>
    </div>";

    $text_body = "Official Leave · 8 hours credited — BugRicer\n\n"
        . "Hi {$username},\n\n"
        . "{$leaveTitle}\n{$rangeLabel}\n8 work hours credited per day.\n\n"
        . "No check-in needed. Open Daily Update: {$url}\n";

    return sendEmail($userEmail, $subject, $html_body, $text_body);
}
?>
