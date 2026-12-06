-- Public Experience Certificate verification tokens.
-- Admin/Super Admin publish a snapshot; anyone with the token can verify without login.
-- Additive and re-runnable.

CREATE TABLE IF NOT EXISTS `experience_certificates` (
  `id` VARCHAR(36) NOT NULL,
  `user_id` VARCHAR(36) NOT NULL,
  `token` VARCHAR(64) NOT NULL,
  `reference_no` VARCHAR(80) NOT NULL,
  `payload_json` LONGTEXT NOT NULL,
  `status` ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
  `created_by` VARCHAR(36) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_experience_cert_token` (`token`),
  KEY `idx_experience_cert_user` (`user_id`),
  KEY `idx_experience_cert_status` (`status`),
  KEY `idx_experience_cert_user_status` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
