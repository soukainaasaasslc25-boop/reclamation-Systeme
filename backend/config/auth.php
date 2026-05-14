<?php
/**
 * Authentication Middleware
 * -----------------------------------------------
 * Include at the top of any protected endpoint.
 * Usage:
 *   require_auth();           // any logged-in user
 *   require_auth('admin');    // admin only
 *   require_auth('student');  // student only
 */

require_once __DIR__ . '/helpers.php';

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => false,   // set true in production (HTTPS)
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function require_auth(?string $role = null): array {
    if (empty($_SESSION['user_id'])) {
        json_error('Unauthenticated. Please log in.', 401);
    }

    $user = get_authenticated_user();

    if ($user === null) {
        // Session exists but user no longer found in DB (deleted / deactivated mid-session)
        session_destroy();
        json_error('Session invalid. Please log in again.', 401);
    }

    if (!$user['is_active']) {
        session_destroy();
        json_error('Your account has been deactivated. Please contact the administration.', 403);
    }

    if ($role !== null && $user['role'] !== $role) {
        json_error('Access denied. Insufficient permissions.', 403);
    }

    return $user;
}

function get_authenticated_user(): ?array {
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = db()->prepare("
        SELECT
            u.id,
            u.first_name,
            u.last_name,
            u.email,
            u.avatar_path,
            u.is_active,

            r.name  AS role,
            r.label AS role_label,

            sp.student_id,
            sp.cef,
            sp.cin,
            sp.phone,
            sp.address,
            sp.filiere,
            sp.group_name,
            sp.student_status

        FROM users u

        JOIN roles r
            ON r.id = u.role_id

        LEFT JOIN student_profiles sp
            ON sp.user_id = u.id

        WHERE u.id = :id
        LIMIT 1
    ");

    $stmt->execute([
        ':id' => $_SESSION['user_id']
    ]);

    $user = $stmt->fetch();

    return $user ?: null;
}
// Auto-start session for all auth-aware requests
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
