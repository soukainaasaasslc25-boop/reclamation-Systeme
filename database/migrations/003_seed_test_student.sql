-- ============================================================
--  Migration 003 — Dev test student (active account + active student_status)
--  Password (dev only): Student@1234
--  Safe to run once; delete row manually if you need to re-run.
-- ============================================================

USE `reclamations_db`;

INSERT INTO `users` (
  `role_id`,
  `first_name`,
  `last_name`,
  `email`,
  `password_hash`,
  `student_id`,
  `cef`,
  `cin`,
  `phone`,
  `filiere`,
  `group_name`,
  `student_status`,
  `is_active`
) VALUES (
  2,
  'Demo',
  'Student',
  'student.demo@university.ma',
  '$2y$12$ae2j/IcwVci7pzgf1wJ6G.l5IU4p87ZdNFNrT0Sctnf3GTP570thq',
  'STU-DEMO-001',
  '12345678',
  'AB999999',
  '+212600000000',
  'Web Development',
  'GI202',
  'active',
  1
);

-- Verify:
-- SELECT id, email, role_id, is_active, student_status FROM users WHERE email = 'student.demo@university.ma';
