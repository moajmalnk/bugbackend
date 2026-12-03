-- =============================================================================
-- BugRicer Migration 145 — User account activate / deactivate history
-- =============================================================================
-- Append-only audit of who activated or deactivated an account and when.
-- Also auto-created by backend/utils/user_account_status_history.php. Safe to re-run.
-- =============================================================================

CREATE TABLE IF NOT EXISTS `user_account_status_history` (
  `id` varchar(36) NOT NULL,
  `user_id` varchar(36) NOT NULL,
  `action` varchar(16) NOT NULL,
  `previous_active` tinyint(1) DEFAULT NULL,
  `next_active` tinyint(1) NOT NULL,
  `changed_by` varchar(36) DEFAULT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uash_user_created` (`user_id`, `created_at`),
  KEY `idx_uash_changed_by` (`changed_by`),
  CONSTRAINT `user_account_status_history_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
