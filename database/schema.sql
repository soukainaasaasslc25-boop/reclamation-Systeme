-- ============================================================
--  Student Requests & Complaints Management System
--  Database Schema — MySQL 8.0+
--  Version: 1.0.0
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET NAMES utf8mb4;
SET CHARACTER SET utf8mb4;

CREATE DATABASE IF NOT EXISTS `reclamations_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `reclamations_db`;

-- ============================================================
-- 1. ROLES
--    Defines user roles: admin, student (extensible)
-- ============================================================
CREATE TABLE `roles` (
  `id`          TINYINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(50)       NOT NULL UNIQUE COMMENT 'e.g. admin, student',
  `label`       VARCHAR(100)      NOT NULL COMMENT 'Human-readable label',
  `permissions` JSON              NULL     COMMENT 'Future fine-grained permissions (JSON array)',
  `created_at`  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB COMMENT='User role definitions';

-- Seed roles
INSERT INTO `roles` (`name`, `label`) VALUES
  ('admin',   'Administrator'),
  ('student', 'Student');


-- ============================================================
-- 2. USERS
--    Single table for all user types (role-discriminated).
--    Students have a foreign key to a department/program;
--    Admins have NULL for student-specific columns.
-- ============================================================
CREATE TABLE `users` (
  `id`                BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  `role_id`           TINYINT UNSIGNED  NOT NULL,
  `first_name`        VARCHAR(100)      NOT NULL,
  `last_name`         VARCHAR(100)      NOT NULL,
  `email`             VARCHAR(191)      NOT NULL UNIQUE,
  `password_hash`     VARCHAR(255)      NOT NULL COMMENT 'bcrypt hash',
  `avatar_path`       VARCHAR(500)      NULL     COMMENT 'Relative path to uploaded avatar',

  -- Student-specific fields (NULL for admins)
  `student_id`        VARCHAR(50)       NULL UNIQUE  COMMENT 'University student ID number',
  `cef`               VARCHAR(20)       NULL UNIQUE  COMMENT 'CEF code — 8-digit institution identifier',
  `cin`               VARCHAR(20)       NULL UNIQUE  COMMENT 'National identity card number (CIN)',
  `phone`             VARCHAR(30)       NULL,
  `address`           VARCHAR(255)      NULL         COMMENT 'Student home address',
  `filiere`           ENUM('Web Development','Mobile Development')
                                        NULL         COMMENT 'Student specialization / filière',
  `group_name`        VARCHAR(50)       NULL         COMMENT 'Student group or class (e.g. GI202)',
  `student_status`    ENUM('active','inactive')
                                        NOT NULL DEFAULT 'inactive'
                                                     COMMENT 'Academic status — distinct from is_active (account lock)',

  -- Account state
  `is_active`         TINYINT(1)        NOT NULL DEFAULT 1 COMMENT '0 = deactivated by admin',
  `email_verified_at` TIMESTAMP         NULL,
  `last_login_at`     TIMESTAMP         NULL,
  `created_at`        TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_users_role`    (`role_id`),
  INDEX `idx_users_email`   (`email`),
  INDEX `idx_users_active`  (`is_active`),
  INDEX `idx_users_student` (`student_id`),

  CONSTRAINT `fk_users_role`
    FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB COMMENT='All platform users (admins and students)';

-- Seed default admin (password: Admin@1234 — CHANGE IN PRODUCTION)
-- Hash is bcrypt for Admin@1234 (cost 12). Older seeds used a $2y$12$ string that
-- did not verify with any known password; use this value for fresh installs.
INSERT INTO `users` (`role_id`, `first_name`, `last_name`, `email`, `password_hash`, `is_active`)
VALUES (
  1, 'Super', 'Admin', 'admin@university.ma',
  '$2y$12$RxsM70JCad.7DGWLji2qI.5hholzLLQyGUgvpYUXcvhUQNa.dPLl.',
  1
);


-- ============================================================
-- 2b. STUDENT PROFILES
--     Canonical academic status for ticket submission rules.
-- ============================================================
CREATE TABLE `student_profiles` (
  `user_id`         BIGINT UNSIGNED   NOT NULL,
  `student_id`      VARCHAR(50)       NULL UNIQUE  COMMENT 'University student ID number',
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
) ENGINE=InnoDB COMMENT='Student profile; student_status gates ticket submission';

-- ============================================================
-- 2c. TICKET REFERENCE SEQUENCE (atomic TKT-YYYY-######)
-- ============================================================
CREATE TABLE `ticket_reference_sequence` (
  `year`    SMALLINT UNSIGNED NOT NULL,
  `last_no` INT UNSIGNED      NOT NULL DEFAULT 0,
  PRIMARY KEY (`year`)
) ENGINE=InnoDB COMMENT='Per-year monotonic counter for ticket references';


-- ============================================================
-- 3. TICKET CATEGORIES
--    Top-level grouping: Request vs Complaint types.
-- ============================================================
CREATE TABLE `categories` (
  `id`          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`        ENUM('request','complaint') NOT NULL COMMENT 'Discriminates ticket type',
  `name`        VARCHAR(150)      NOT NULL,
  `description` TEXT              NULL,
  `icon`        VARCHAR(100)      NULL COMMENT 'Icon class or SVG identifier',
  `is_active`   TINYINT(1)        NOT NULL DEFAULT 1,
  `sort_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_categories_type`   (`type`),
  INDEX `idx_categories_active` (`is_active`)
) ENGINE=InnoDB COMMENT='Top-level ticket categories split by type';

-- Seed categories
INSERT INTO `categories` (`type`, `name`, `description`, `icon`, `sort_order`) VALUES
  -- Requests
  ('request',   'Administrative Request', 'Documents, certificates, enrollment issues',  'file-text', 1),
  ('request',   'Technical Request',      'IT, systems, lab equipment issues',           'settings',  2),
  ('request',   'Activity / Event',       'Event proposals, extracurricular activities', 'calendar',  3),
  ('request',   'Suggestion',             'Suggestions for improving the institution',   'lightbulb', 4),
  -- Complaints
  ('complaint', 'Pedagogical Complaint',  'Teaching quality, curriculum, exams',         'book-open', 5),
  ('complaint', 'Technical Complaint',    'Infrastructure, equipment, internet',         'tool',      6),
  ('complaint', 'Administrative Complaint','Administration process issues',              'briefcase', 7);


-- ============================================================
-- 4. SUBCATEGORIES
--    Fine-grained ticket classification under each category.
-- ============================================================
CREATE TABLE `subcategories` (
  `id`          SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id` SMALLINT UNSIGNED NOT NULL,
  `name`        VARCHAR(150)      NOT NULL,
  `description` TEXT              NULL,
  `is_active`   TINYINT(1)        NOT NULL DEFAULT 1,
  `sort_order`  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at`  TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_subcategories_category` (`category_id`),

  CONSTRAINT `fk_subcategories_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Subcategories scoped to a parent category';

-- Seed subcategories (Administrative Request)
INSERT INTO `subcategories` (`category_id`, `name`, `sort_order`) VALUES
  (1, 'Enrollment Certificate',      1),
  (1, 'Transcript Request',          2),
  (1, 'Internship Authorization',    3),
  (1, 'Grade Dispute',               4),
  -- Technical Request
  (2, 'Account / Password Reset',    1),
  (2, 'Lab Access Request',          2),
  (2, 'Software License Request',    3),
  -- Pedagogical Complaint
  (5, 'Exam Irregularity',           1),
  (5, 'Teaching Quality',            2),
  (5, 'Schedule Conflict',           3);


-- ============================================================
-- 5. TICKETS
--    Core entity. Unifies requests and complaints.
--    The `type` column differentiates them.
--    Draft tickets are stored here with status = 'draft'.
-- ============================================================
CREATE TABLE `tickets` (
  `id`              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  `reference`       VARCHAR(30)       NOT NULL UNIQUE COMMENT 'Human-readable ref: TKT-2024-000001',
  `user_id`         BIGINT UNSIGNED   NOT NULL COMMENT 'Ticket author (student)',
  `assigned_to`     BIGINT UNSIGNED   NULL     COMMENT 'Admin handling this ticket',
  `category_id`     SMALLINT UNSIGNED NOT NULL,
  `subcategory_id`  SMALLINT UNSIGNED NULL,

  -- Classification
  `type`            ENUM('request','complaint') NOT NULL,
  `priority`        ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',

  -- Content
  `subject`         VARCHAR(255)      NOT NULL,
  `description`     TEXT              NOT NULL,

  -- Status lifecycle
  --   draft       → saved but not submitted
  --   new         → submitted, awaiting admin action
  --   opened      → admin has read/opened it
  --   in_progress → being actively handled
  --   completed   → resolved
  --   rejected    → rejected with a reason
  `status`          ENUM('draft','new','opened','in_progress','completed','rejected')
                    NOT NULL DEFAULT 'draft',
  `rejection_reason` TEXT             NULL COMMENT 'Populated when status = rejected',

  -- Timestamps
  `submitted_at`    TIMESTAMP         NULL     COMMENT 'When student submitted (not draft)',
  `opened_at`       TIMESTAMP         NULL,
  `resolved_at`     TIMESTAMP         NULL,
  `created_at`      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_tickets_user`        (`user_id`),
  INDEX `idx_tickets_assigned`    (`assigned_to`),
  INDEX `idx_tickets_category`    (`category_id`),
  INDEX `idx_tickets_subcategory` (`subcategory_id`),
  INDEX `idx_tickets_status`      (`status`),
  INDEX `idx_tickets_type`        (`type`),
  INDEX `idx_tickets_submitted`   (`submitted_at`),
  INDEX `idx_tickets_reference`   (`reference`),

  CONSTRAINT `fk_tickets_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_tickets_assigned`
    FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL,

  CONSTRAINT `fk_tickets_category`
    FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
    ON UPDATE CASCADE ON DELETE RESTRICT,

  CONSTRAINT `fk_tickets_subcategory`
    FOREIGN KEY (`subcategory_id`) REFERENCES `subcategories` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB COMMENT='Main ticket table — requests and complaints unified';


-- ============================================================
-- 6. TICKET STATUS HISTORY
--    Immutable audit trail of every status transition.
-- ============================================================
CREATE TABLE `ticket_status_history` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id`   BIGINT UNSIGNED NOT NULL,
  `changed_by`  BIGINT UNSIGNED NOT NULL COMMENT 'User who made the change',
  `from_status` ENUM('draft','new','opened','in_progress','completed','rejected') NULL,
  `to_status`   ENUM('draft','new','opened','in_progress','completed','rejected') NOT NULL,
  `note`        TEXT            NULL COMMENT 'Optional admin note about this transition',
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_tsh_ticket`  (`ticket_id`),
  INDEX `idx_tsh_changer` (`changed_by`),

  CONSTRAINT `fk_tsh_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_tsh_changer`
    FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Immutable history of ticket status transitions';


-- ============================================================
-- 7. TICKET RESPONSES (Conversation / Thread)
--    Supports multi-turn dialogue between student and admin.
-- ============================================================
CREATE TABLE `ticket_responses` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id`   BIGINT UNSIGNED NOT NULL,
  `sender_id`   BIGINT UNSIGNED NOT NULL COMMENT 'Admin or student who sent this message',
  `message`     TEXT            NOT NULL,
  `is_internal` TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = admin-only note, not visible to student',
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_tr_ticket` (`ticket_id`),
  INDEX `idx_tr_sender` (`sender_id`),

  CONSTRAINT `fk_tr_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_tr_sender`
    FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Threaded conversation messages on tickets';


-- ============================================================
-- 8. FILE ATTACHMENTS
--    Files can be attached to tickets OR to responses.
--    One or the other foreign key is non-NULL.
-- ============================================================
CREATE TABLE `ticket_files` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ticket_id`    BIGINT UNSIGNED NOT NULL,
  `response_id`  BIGINT UNSIGNED NULL     COMMENT 'NULL = attached to ticket body, non-NULL = attached to a response',
  `uploaded_by`  BIGINT UNSIGNED NOT NULL,
  `original_name` VARCHAR(255)   NOT NULL COMMENT 'Original filename from client',
  `stored_name`  VARCHAR(255)    NOT NULL COMMENT 'UUID-based stored filename',
  `file_path`    VARCHAR(500)    NOT NULL COMMENT 'Relative server path',
  `mime_type`    VARCHAR(100)    NOT NULL,
  `file_size`    INT UNSIGNED    NOT NULL COMMENT 'Size in bytes',
  `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_tf_ticket`   (`ticket_id`),
  INDEX `idx_tf_response` (`response_id`),
  INDEX `idx_tf_uploader` (`uploaded_by`),

  CONSTRAINT `fk_tf_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_tf_response`
    FOREIGN KEY (`response_id`) REFERENCES `ticket_responses` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_tf_uploader`
    FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='File attachments for tickets and responses';


-- ============================================================
-- 9. NOTIFICATIONS
--    Per-user notification records (in-app).
-- ============================================================
CREATE TABLE `notifications` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NOT NULL COMMENT 'Recipient',
  `ticket_id`   BIGINT UNSIGNED NULL     COMMENT 'Related ticket (nullable for system notifications)',
  `type`        VARCHAR(80)     NOT NULL COMMENT 'e.g. status_changed, new_response, account_activated',
  `title`       VARCHAR(255)    NOT NULL,
  `body`        TEXT            NOT NULL,
  `is_read`     TINYINT(1)      NOT NULL DEFAULT 0,
  `read_at`     TIMESTAMP       NULL,
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_notif_user`   (`user_id`),
  INDEX `idx_notif_ticket` (`ticket_id`),
  INDEX `idx_notif_read`   (`is_read`),

  CONSTRAINT `fk_notif_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE,

  CONSTRAINT `fk_notif_ticket`
    FOREIGN KEY (`ticket_id`) REFERENCES `tickets` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='In-app notifications per user';


-- ============================================================
-- 10. ACTIVITY LOGS
--     System-wide immutable audit log.
--     Captures every meaningful action for compliance.
-- ============================================================
CREATE TABLE `activity_logs` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`     BIGINT UNSIGNED NULL     COMMENT 'Actor — NULL for system events',
  `action`      VARCHAR(100)    NOT NULL COMMENT 'e.g. ticket.created, user.deactivated, ticket.status_changed',
  `entity_type` VARCHAR(80)     NULL     COMMENT 'e.g. ticket, user, category',
  `entity_id`   BIGINT UNSIGNED NULL     COMMENT 'ID of the affected entity',
  `description` TEXT            NULL     COMMENT 'Human-readable log message',
  `metadata`    JSON            NULL     COMMENT 'Extra structured context (before/after values, etc.)',
  `ip_address`  VARCHAR(45)     NULL     COMMENT 'IPv4 or IPv6',
  `user_agent`  VARCHAR(500)    NULL,
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_logs_user`        (`user_id`),
  INDEX `idx_logs_action`      (`action`),
  INDEX `idx_logs_entity`      (`entity_type`, `entity_id`),
  INDEX `idx_logs_created`     (`created_at`),

  CONSTRAINT `fk_logs_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB COMMENT='Immutable system-wide audit log';


-- ============================================================
-- 11. LOGIN HISTORY
--     Separate from activity_logs for quick security queries.
-- ============================================================
CREATE TABLE `login_history` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `ip_address` VARCHAR(45)     NOT NULL,
  `user_agent` VARCHAR(500)    NULL,
  `status`     ENUM('success','failed') NOT NULL DEFAULT 'success',
  `created_at` TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,

  PRIMARY KEY (`id`),
  INDEX `idx_lh_user`    (`user_id`),
  INDEX `idx_lh_status`  (`status`),
  INDEX `idx_lh_created` (`created_at`),

  CONSTRAINT `fk_lh_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Login attempt history for security auditing';


-- ============================================================
-- 12. SESSIONS
--     Server-side session tracking (optional — can use PHP
--     file-based sessions, but DB sessions scale better).
-- ============================================================
CREATE TABLE `sessions` (
  `id`         VARCHAR(128)    NOT NULL COMMENT 'Session token (hashed)',
  `user_id`    BIGINT UNSIGNED NOT NULL,
  `ip_address` VARCHAR(45)     NULL,
  `user_agent` VARCHAR(500)    NULL,
  `payload`    TEXT            NULL COMMENT 'Serialized session data',
  `last_active` TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `expires_at`  TIMESTAMP      NOT NULL,

  PRIMARY KEY (`id`),
  INDEX `idx_sessions_user`    (`user_id`),
  INDEX `idx_sessions_expires` (`expires_at`),

  CONSTRAINT `fk_sessions_user`
    FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB COMMENT='Server-side session store';


SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- END OF SCHEMA
-- ============================================================
