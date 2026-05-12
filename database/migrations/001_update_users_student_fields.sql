-- ============================================================
--  Migration 001 — Update users table: student fields
--  Compatible with: reclamations_db / MySQL 8.0+
--  Run this ONCE on an existing database.
-- ============================================================

USE `reclamations_db`;

-- ── 1. Remove old generic student columns ──────────────────
ALTER TABLE `users`
  DROP COLUMN IF EXISTS `department`,
  DROP COLUMN IF EXISTS `program`,
  DROP COLUMN IF EXISTS `academic_year`;

-- ── 2. Add new structured student columns ──────────────────
ALTER TABLE `users`
  ADD COLUMN `cef`            VARCHAR(20)   NULL UNIQUE
      COMMENT 'CEF code — 8-digit institution identifier'
      AFTER `student_id`,

  ADD COLUMN `cin`            VARCHAR(20)   NULL UNIQUE
      COMMENT 'National identity card number (CIN)'
      AFTER `cef`,

  ADD COLUMN `address`        VARCHAR(255)  NULL
      COMMENT 'Student home address'
      AFTER `phone`,

  ADD COLUMN `filiere`        ENUM(
                                'Web Development',
                                'Mobile Development'
                              ) NULL
      COMMENT 'Student specialization / filière'
      AFTER `address`,

  ADD COLUMN `group_name`     VARCHAR(50)   NULL
      COMMENT 'Student group or class (e.g. GI202)'
      AFTER `filiere`,

  ADD COLUMN `student_status` ENUM('active','inactive')
                              NOT NULL DEFAULT 'inactive'
      COMMENT 'Student account status — separate from is_active (account lock)'
      AFTER `group_name`;

-- ── 3. Add index on cef and cin for fast lookups ───────────
ALTER TABLE `users`
  ADD INDEX `idx_users_cef` (`cef`),
  ADD INDEX `idx_users_cin` (`cin`);

-- ============================================================
-- Verification: show updated columns
-- ============================================================
-- SHOW COLUMNS FROM `users`;
