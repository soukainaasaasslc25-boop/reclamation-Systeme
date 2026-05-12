<?php
/**
 * POST /backend/auth/login.php
 * Body: { email, password }
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$body     = require_input(['email', 'password']);
$email    = $body['email'];
$password = $body['password'];

if (!validate_email($email)) {
    json_error('Invalid email address.', 422);
}

// Fetch user with role
$stmt = db()->prepare("
    SELECT u.*, r.name AS role
    FROM   users u
    JOIN   roles r ON r.id = u.role_id
    WHERE  u.email = :email
    LIMIT  1
");
$stmt->execute([':email' => $email]);
$user = $stmt->fetch();

// Verify credentials
if (!$user || !password_verify($password, $user['password_hash'])) {
    // Log failed attempt (user may be null — use email as hint)
    if ($user) {
        $stmt2 = db()->prepare("
            INSERT INTO login_history (user_id, ip_address, user_agent, status)
            VALUES (:uid, :ip, :ua, 'failed')
        ");
        $stmt2->execute([
            ':uid' => $user['id'],
            ':ip'  => $_SERVER['REMOTE_ADDR'] ?? '',
            ':ua'  => $_SERVER['HTTP_USER_AGENT'] ?? '',
        ]);
    }
    json_error('Invalid email or password.', 401);
}

if (!$user['is_active']) {
    json_error('Your account has been deactivated. Please contact the administration.', 403);
}

// Regenerate session to prevent fixation
session_regenerate_id(true);

$_SESSION['user_id']   = $user['id'];
$_SESSION['user_role'] = $user['role'];

// Update last_login_at
db()->prepare("UPDATE users SET last_login_at = NOW() WHERE id = :id")
    ->execute([':id' => $user['id']]);

// Log success
$stmt3 = db()->prepare("
    INSERT INTO login_history (user_id, ip_address, user_agent, status)
    VALUES (:uid, :ip, :ua, 'success')
");
$stmt3->execute([
    ':uid' => $user['id'],
    ':ip'  => $_SERVER['REMOTE_ADDR'] ?? '',
    ':ua'  => $_SERVER['HTTP_USER_AGENT'] ?? '',
]);

log_activity($user['id'], 'auth.login', 'user', $user['id'], 'User logged in.');

json_success([
    'id'         => (int) $user['id'],
    'first_name' => $user['first_name'],
    'last_name'  => $user['last_name'],
    'email'      => $user['email'],
    'role'       => $user['role'],
    'avatar'     => $user['avatar_path'],
], 'Login successful.');
