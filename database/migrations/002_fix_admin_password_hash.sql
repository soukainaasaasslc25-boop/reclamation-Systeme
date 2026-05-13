-- ============================================================
--  Migration 002 — Fix seeded admin password_hash
--  The previous seed used an invalid bcrypt string (wrong cost
--  variant), so password_verify() always failed.
--  Plaintext password (dev only): Admin@1234
--  Run once on existing databases.
-- ============================================================

USE `reclamations_db`;

UPDATE `users`
SET `password_hash` = '$2y$12$RxsM70JCad.7DGWLji2qI.5hholzLLQyGUgvpYUXcvhUQNa.dPLl.'
WHERE `email` = 'admin@university.ma'
LIMIT 1;

-- Verify (optional):
-- SELECT email, LEFT(password_hash, 7) AS algo, LENGTH(password_hash) AS len FROM users WHERE email = 'admin@university.ma';
