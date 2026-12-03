-- Lighthouse audit reports per web project (one row per audit date).
-- Why: Track Mobile/Desktop Performance ≥95 with dated screenshots; lock edits after 48h.
--
-- If phpMyAdmin returns #1050 "already exists", the table is present — do not re-run CREATE.
-- Verify: DESCRIBE project_web_performance_reports; SHOW TABLES LIKE 'project_web_performance_reports';
-- Then deploy backend (web_performance_report.php + utils/web_performance_reports.php) and hard-refresh the app.

CREATE TABLE IF NOT EXISTS `project_web_performance_reports` (
  `id` CHAR(36) NOT NULL,
  `project_id` CHAR(36) NOT NULL,
  `outcome` ENUM('completed', 'not_completed') NOT NULL,
  `audit_date` DATE NOT NULL,
  `mobile_performance` TINYINT UNSIGNED DEFAULT NULL,
  `desktop_performance` TINYINT UNSIGNED DEFAULT NULL,
  `mobile_accessibility` TINYINT UNSIGNED DEFAULT NULL,
  `desktop_accessibility` TINYINT UNSIGNED DEFAULT NULL,
  `mobile_best_practices` TINYINT UNSIGNED DEFAULT NULL,
  `desktop_best_practices` TINYINT UNSIGNED DEFAULT NULL,
  `mobile_seo` TINYINT UNSIGNED DEFAULT NULL,
  `desktop_seo` TINYINT UNSIGNED DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `mobile_screenshot_path` VARCHAR(512) DEFAULT NULL,
  `mobile_screenshot_name` VARCHAR(255) DEFAULT NULL,
  `desktop_screenshot_path` VARCHAR(512) DEFAULT NULL,
  `desktop_screenshot_name` VARCHAR(255) DEFAULT NULL,
  `submitted_by` CHAR(36) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_proj_web_perf_audit_date` (`project_id`, `audit_date`),
  KEY `idx_proj_web_perf_created` (`project_id`, `created_at`),
  KEY `idx_proj_web_perf_project` (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;