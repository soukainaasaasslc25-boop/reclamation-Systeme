<?php
/**
 * POST /backend/auth/logout.php
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$userId = current_user_id();

if ($userId) {
    log_activity($userId, 'auth.logout', 'user', $userId, 'User logged out.');
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}

session_destroy();

json_success(null, 'Logged out successfully.');
