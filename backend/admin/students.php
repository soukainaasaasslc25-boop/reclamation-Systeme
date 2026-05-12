<?php
/**
 * GET  /backend/admin/students.php          — List all students
 * POST /backend/admin/students.php          — Create student
 * PUT  /backend/admin/students.php?id=X     — Update student
 * POST /backend/admin/students.php?action=toggle&id=X — Activate / Deactivate
 */
require_once __DIR__ . '/../config/auth.php';
$admin = require_auth('admin');
$method = $_SERVER['REQUEST_METHOD'];

// ── GET: list students ────────────────────────────────────
if ($method === 'GET' && !isset($_GET['action'])) {
    $page    = (int)($_GET['page']     ?? 1);
    $perPage = (int)($_GET['per_page'] ?? 15);
    $search  = trim($_GET['search']    ?? '');
    $active  = $_GET['is_active']      ?? null;

    $where  = ["u.role_id = (SELECT id FROM roles WHERE name='student')"];
    $params = [];

    if ($search !== '') {
        $where[]           = "(u.first_name LIKE :s OR u.last_name LIKE :s OR u.email LIKE :s OR u.student_id LIKE :s)";
        $params[':s']      = "%$search%";
    }
    if ($active !== null) { $where[] = 'u.is_active=:active'; $params[':active'] = (int)$active; }

    $w        = 'WHERE ' . implode(' AND ', $where);
    $countSql = "SELECT COUNT(*) FROM users u $w";
    $dataSql  = "
        SELECT u.id, u.first_name, u.last_name, u.email, u.student_id, u.cef, u.cin,
               u.phone, u.address, u.filiere, u.group_name, u.student_status,
               u.is_active, u.last_login_at, u.created_at,
               (SELECT COUNT(*) FROM tickets t WHERE t.user_id=u.id AND t.status!='draft') AS ticket_count
        FROM   users u $w ORDER BY u.created_at DESC
    ";
    json_success(paginate($countSql, $dataSql, $params, $page, $perPage));
}

// ── POST: create student ──────────────────────────────────
if ($method === 'POST' && !isset($_GET['action'])) {
    $body = require_input(['first_name','last_name','email','password','student_id','cef','cin']);

    if (!validate_email($body['email'])) json_error('Invalid email.', 422);
    if (strlen($body['password']) < 8)   json_error('Password must be at least 8 characters.', 422);

    // Check uniqueness
    $dup = db()->prepare("SELECT id FROM users WHERE email=:e OR student_id=:s LIMIT 1");
    $dup->execute([':e' => $body['email'], ':s' => $body['student_id']]);
    if ($dup->fetch()) json_error('Email or Student ID already exists.', 409);

    $hash   = password_hash($body['password'], PASSWORD_BCRYPT, ['cost' => 12]);
    $roleId = db()->query("SELECT id FROM roles WHERE name='student'")->fetchColumn();

    $stmt = db()->prepare("
        INSERT INTO users (role_id,first_name,last_name,email,password_hash,student_id,
                           cef,cin,phone,address,filiere,group_name,student_status,is_active)
        VALUES(:rid,:fn,:ln,:email,:hash,:sid,:cef,:cin,:phone,:address,:filiere,:group,:sstatus,1)
    ");
    $stmt->execute([
        ':rid'     => $roleId,                    ':fn'      => $body['first_name'],
        ':ln'      => $body['last_name'],          ':email'   => $body['email'],
        ':hash'    => $hash,                       ':sid'     => $body['student_id'],
        ':cef'     => $body['cef'],                ':cin'     => $body['cin'],
        ':phone'   => $body['phone']    ?? null,   ':address' => $body['address']  ?? null,
        ':filiere' => $body['filiere']  ?? null,   ':group'   => $body['group_name'] ?? null,
        ':sstatus' => $body['student_status'] ?? 'inactive',
    ]);
    $newId = (int)db()->lastInsertId();
    log_activity($admin['id'],'user.created','user',$newId,"Admin created student: {$body['email']}");
    json_success(['id' => $newId], 'Student created successfully.', 201);
}

// ── POST ?action=toggle: activate / deactivate ───────────
if ($method === 'POST' && ($_GET['action'] ?? '') === 'toggle') {
    $body = require_input(['id']);
    $uid  = (int)$body['id'];
    $stmt = db()->prepare("SELECT id, is_active, email FROM users WHERE id=:id LIMIT 1");
    $stmt->execute([':id' => $uid]);
    $student = $stmt->fetch();
    if (!$student) json_error('Student not found.', 404);

    $newState = $student['is_active'] ? 0 : 1;
    db()->prepare("UPDATE users SET is_active=:s WHERE id=:id")->execute([':s' => $newState, ':id' => $uid]);

    $action = $newState ? 'user.activated' : 'user.deactivated';
    log_activity($admin['id'], $action, 'user', $uid,
        "Admin " . ($newState ? 'activated' : 'deactivated') . " student: {$student['email']}");

    push_notification($uid, $newState ? 'account.activated' : 'account.deactivated',
        $newState ? 'Account Activated' : 'Account Deactivated',
        $newState ? 'Your account has been activated. You can now log in.'
                  : 'Your account has been deactivated. Contact administration for details.'
    );
    json_success(['is_active' => $newState], $newState ? 'Account activated.' : 'Account deactivated.');
}

json_error('Bad request.', 400);
