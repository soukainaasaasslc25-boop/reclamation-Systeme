-- ============================================================
--  Migration 005 — student_id on student_profiles (canonical)
--  Run once. Aligns with admin student creation from profiles only.
-- ============================================================

USE `reclamations_db`;

ALTER TABLE `student_profiles`
  ADD COLUMN `student_id` VARCHAR(50) NULL UNIQUE
    COMMENT 'University student ID number'
    AFTER `user_id`;

UPDATE `student_profiles` sp
INNER JOIN `users` u ON u.`id` = sp.`user_id`
SET sp.`student_id` = u.`student_id`
WHERE u.`student_id` IS NOT NULL AND (sp.`student_id` IS NULL OR sp.`student_id` = '');
