<?php
/**
 * GET /backend/auth/me.php
 * Returns the currently authenticated user's profile.
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$user = require_auth(); // any role

// Unread notification count
$stmt = db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = :id AND is_read = 0");
$stmt->execute([':id' => $user['id']]);
$user['unread_notifications'] = (int) $stmt->fetchColumn();

json_success($user);
