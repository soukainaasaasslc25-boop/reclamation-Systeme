<?php
/**
 * GET  /backend/profile/profile.php     — Get own profile
 * POST /backend/profile/profile.php     — Update own profile
 * POST /backend/profile/profile.php?action=password — Change password
 * POST /backend/profile/profile.php?action=avatar   — Upload avatar
 */
require_once __DIR__ . '/../config/auth.php';
$user   = require_auth();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? null;

// ── GET: fetch profile ────────────────────────────────────
if ($method === 'GET') {
    $stmt = db()->prepare("
        SELECT u.id, u.first_name, u.last_name, u.email, u.avatar_path,
               u.student_id, u.department, u.program, u.academic_year, u.phone,
               u.is_active, u.last_login_at, u.created_at, r.name AS role
        FROM   users u JOIN roles r ON r.id=u.role_id
        WHERE  u.id=:id LIMIT 1
    ");
    $stmt->execute([':id' => $user['id']]);
    $profile = $stmt->fetch();

    // Login history (last 5)
    $stmt2 = db()->prepare("
        SELECT ip_address, user_agent, status, created_at
        FROM   login_history WHERE user_id=:id ORDER BY created_at DESC LIMIT 5
    ");
    $stmt2->execute([':id' => $user['id']]);
    $profile['recent_logins'] = $stmt2->fetchAll();

    json_success($profile);
}

// ── POST: update profile info ─────────────────────────────
if ($method === 'POST' && !$action) {
    $body   = get_body();
    $fields = []; $params = [':id' => $user['id']];

    $updatable = ['first_name','last_name','phone','department','program','academic_year'];
    foreach ($updatable as $f) {
        if (isset($body[$f]) && $body[$f] !== '') {
            $fields[] = "`$f`=:$f"; $params[":$f"] = trim($body[$f]);
        }
    }
    if (empty($fields)) json_error('No changes provided.', 422);

    db()->prepare('UPDATE users SET ' . implode(',', $fields) . ' WHERE id=:id')->execute($params);
    log_activity($user['id'],'user.profile_updated','user',$user['id'],'Profile updated.');
    json_success(null, 'Profile updated successfully.');
}

// ── POST ?action=password ─────────────────────────────────
if ($method === 'POST' && $action === 'password') {
    $body = require_input(['current_password','new_password','confirm_password']);

    if ($body['new_password'] !== $body['confirm_password']) {
        json_error('New passwords do not match.', 422);
    }
    if (strlen($body['new_password']) < 8) {
        json_error('Password must be at least 8 characters.', 422);
    }

    $stmt = db()->prepare("SELECT password_hash FROM users WHERE id=:id LIMIT 1");
    $stmt->execute([':id' => $user['id']]);
    $hash = $stmt->fetchColumn();

    if (!password_verify($body['current_password'], $hash)) {
        json_error('Current password is incorrect.', 403);
    }

    $newHash = password_hash($body['new_password'], PASSWORD_BCRYPT, ['cost' => 12]);
    db()->prepare("UPDATE users SET password_hash=:h WHERE id=:id")
        ->execute([':h' => $newHash, ':id' => $user['id']]);

    log_activity($user['id'],'user.password_changed','user',$user['id'],'Password changed.');
    json_success(null, 'Password changed successfully.');
}

// ── POST ?action=avatar ───────────────────────────────────
if ($method === 'POST' && $action === 'avatar') {
    if (empty($_FILES['avatar'])) json_error('No file uploaded.', 422);

    $file    = $_FILES['avatar'];
    $allowed = ['image/jpeg','image/png','image/gif','image/webp'];
    $finfo   = finfo_open(FILEINFO_MIME_TYPE);
    $mime    = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, $allowed)) json_error('Only images are allowed.', 422);
    if ($file['size'] > 2 * 1024 * 1024) json_error('Avatar must be under 2 MB.', 422);

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $dir      = __DIR__ . '/../../backend/uploads/avatars/';
    if (!is_dir($dir)) mkdir($dir, 0755, true);

    $filename = 'avatar_' . $user['id'] . '_' . time() . '.' . $ext;
    $destPath = $dir . $filename;

    // Remove old avatar
    $old = db()->prepare("SELECT avatar_path FROM users WHERE id=:id");
    $old->execute([':id' => $user['id']]);
    $oldPath = $old->fetchColumn();
    if ($oldPath && file_exists(__DIR__ . '/../../' . $oldPath)) {
        @unlink(__DIR__ . '/../../' . $oldPath);
    }

    if (!move_uploaded_file($file['tmp_name'], $destPath)) json_error('Failed to save avatar.', 500);

    $relativePath = 'backend/uploads/avatars/' . $filename;
    db()->prepare("UPDATE users SET avatar_path=:path WHERE id=:id")
        ->execute([':path' => $relativePath, ':id' => $user['id']]);

    log_activity($user['id'],'user.avatar_updated','user',$user['id'],'Avatar updated.');
    json_success(['avatar_path' => $relativePath], 'Avatar updated.');
}

json_error('Bad request.', 400);
