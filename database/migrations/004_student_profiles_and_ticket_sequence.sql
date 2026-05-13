-- ============================================================
--  Migration 004 — student_profiles + atomic ticket references
--  Run once on existing databases after schema base exists.
-- ============================================================

USE `reclamations_db`;

-- ── 1. Student profiles (canonical student_status for submissions) ──
CREATE TABLE IF NOT EXISTS `student_profiles` (
  `user_id`         BIGINT UNSIGNED   NOT NULL,
  `cef`             VARCHAR(20)       NULL,
  `cin`             VARCHAR(20)       NULL,
  `phone`           VARCHAR(30)       NULL,
  `address`         VARCHAR(255)      NULL,
  `filiere`         ENUM('Web Development','Mobile Development') NULL,
  `group_name`      VARCHAR(50)       NULL,
  `student_status`  ENUM('active','inactive') NOT NULL DEFAULT 'inactive',
  `created_at`      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_student_profiles_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Student academic profile; student_status drives ticket submission';

-- Backfill from users (students only)
INSERT INTO `student_profiles` (`user_id`, `cef`, `cin`, `phone`, `address`, `filiere`, `group_name`, `student_status`)
SELECT u.`id`, u.`cef`, u.`cin`, u.`phone`, u.`address`, u.`filiere`, u.`group_name`, u.`student_status`
FROM   `users` u
JOIN   `roles` r ON r.`id` = u.`role_id` AND r.`name` = 'student'
ON DUPLICATE KEY UPDATE
  `cef`            = VALUES(`cef`),
  `cin`            = VALUES(`cin`),
  `phone`          = VALUES(`phone`),
  `address`        = VALUES(`address`),
  `filiere`        = VALUES(`filiere`),
  `group_name`     = VALUES(`group_name`),
  `student_status` = VALUES(`student_status`);

-- ── 2. Monotonic ticket reference counter per calendar year ──
CREATE TABLE IF NOT EXISTS `ticket_reference_sequence` (
  `year`    SMALLINT UNSIGNED NOT NULL,
  `last_no` INT UNSIGNED      NOT NULL DEFAULT 0,
  PRIMARY KEY (`year`)
) ENGINE=InnoDB COMMENT='Atomic per-year counter for TKT-YYYY-###### references';

-- Seed from existing tickets (greatest suffix per year)
INSERT INTO `ticket_reference_sequence` (`year`, `last_no`)
SELECT y, mx
FROM (
  SELECT
    CAST(SUBSTRING(t.`reference`, 5, 4) AS UNSIGNED) AS y,
    COALESCE(MAX(CAST(SUBSTRING(t.`reference`, 10, 6) AS UNSIGNED)), 0) AS mx
  FROM   `tickets` t
  WHERE  t.`reference` REGEXP '^TKT-[0-9]{4}-[0-9]{6}$'
  GROUP BY CAST(SUBSTRING(t.`reference`, 5, 4) AS UNSIGNED)
) AS src
ON DUPLICATE KEY UPDATE `last_no` = GREATEST(`ticket_reference_sequence`.`last_no`, VALUES(`last_no`));
