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
    $page    = (int) ($_GET['page']     ?? 1);
    $perPage = (int) ($_GET['per_page'] ?? 15);
    $search  = trim($_GET['search']    ?? '');
    $active  = $_GET['is_active']      ?? null;

    $where  = ["u.role_id = (SELECT id FROM roles WHERE name='student')"];
    $params = [];

    if ($search !== '') {
        $where[]      = "(u.first_name LIKE :s OR u.last_name LIKE :s OR u.email LIKE :s
            OR sp.student_id LIKE :s OR sp.cef LIKE :s OR sp.cin LIKE :s)";
        $params[':s'] = "%$search%";
    }
    if ($active !== null) {
        $where[]            = 'u.is_active=:active';
        $params[':active'] = (int) $active;
    }

    $w = 'WHERE ' . implode(' AND ', $where);
    $join = 'INNER JOIN student_profiles sp ON sp.user_id = u.id';

    $countSql = "SELECT COUNT(*) FROM users u $join $w";
    $dataSql  = "
        SELECT u.id, u.first_name, u.last_name, u.email,
               sp.student_id, sp.cef, sp.cin,
               sp.phone, sp.address, sp.filiere, sp.group_name, sp.student_status,
               u.is_active, u.last_login_at, u.created_at,
               (SELECT COUNT(*) FROM tickets t WHERE t.user_id=u.id AND t.status!='draft') AS ticket_count
        FROM   users u
        $join
        $w
        ORDER BY u.created_at DESC
    ";
    json_success(paginate($countSql, $dataSql, $params, $page, $perPage));
}

// ── POST: create student ──────────────────────────────────
if ($method === 'POST' && !isset($_GET['action'])) {
    $body = require_input(['first_name', 'last_name', 'email', 'password', 'student_id', 'cef', 'cin']);

    if (!validate_email($body['email'])) {
        json_error('Invalid email.', 422);
    }
    if (strlen($body['password']) < 8) {
        json_error('Password must be at least 8 characters.', 422);
    }

    $dupEmail = db()->prepare('SELECT id FROM users WHERE email = :e LIMIT 1');
    $dupEmail->execute([':e' => $body['email']]);
    if ($dupEmail->fetch()) {
        json_error('This email is already registered.', 409);
    }

    $dupSid = db()->prepare('SELECT user_id FROM student_profiles WHERE student_id = :s LIMIT 1');
    $dupSid->execute([':s' => $body['student_id']]);
    if ($dupSid->fetch()) {
        json_error('This student ID is already in use.', 409);
    }

    $dupCef = db()->prepare('SELECT user_id FROM student_profiles WHERE cef = :c LIMIT 1');
    $dupCef->execute([':c' => $body['cef']]);
    if ($dupCef->fetch()) {
        json_error('This CEF is already in use.', 409);
    }

    $dupCin = db()->prepare('SELECT user_id FROM student_profiles WHERE cin = :c LIMIT 1');
    $dupCin->execute([':c' => $body['cin']]);
    if ($dupCin->fetch()) {
        json_error('This CIN is already in use.', 409);
    }

    $hash   = password_hash($body['password'], PASSWORD_BCRYPT, ['cost' => 12]);
    $roleId = db()->query("SELECT id FROM roles WHERE name='student'")->fetchColumn();

    $pdo = db();
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
        }

        $stmt = $pdo->prepare('
            INSERT INTO users (role_id, first_name, last_name, email, password_hash, is_active)
            VALUES (:rid, :fn, :ln, :email, :hash, 1)
        ');
        $stmt->execute([
            ':rid'   => $roleId,
            ':fn'    => $body['first_name'],
            ':ln'    => $body['last_name'],
            ':email' => $body['email'],
            ':hash'  => $hash,
        ]);
        $newId = (int) $pdo->lastInsertId();

        $pdo->prepare('
            INSERT INTO student_profiles
                (user_id, student_id, cef, cin, phone, address, filiere, group_name, student_status)
            VALUES
                (:uid, :sid, :cef, :cin, :phone, :address, :filiere, :group, :sstatus)
        ')->execute([
            ':uid'     => $newId,
            ':sid'     => $body['student_id'],
            ':cef'     => $body['cef'],
            ':cin'     => $body['cin'],
            ':phone'   => $body['phone'] ?? null,
            ':address' => $body['address'] ?? null,
            ':filiere' => $body['filiere'] ?? null,
            ':group'   => $body['group_name'] ?? null,
            ':sstatus' => $body['student_status'] ?? 'inactive',
        ]);

        log_activity($admin['id'], 'user.created', 'user', $newId, "Admin created student: {$body['email']}");

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log($e->getMessage());
        json_error('Could not create student. Please try again.', 500);
    }

    json_success(['id' => $newId], 'Student created successfully.', 201);
}

// ── POST ?action=toggle: activate / deactivate ───────────
if ($method === 'POST' && ($_GET['action'] ?? '') === 'toggle') {
    $body = require_input(['id']);
    $uid  = (int) $body['id'];

    try {
        $stmt = db()->prepare('
            SELECT u.id, u.is_active, u.email, r.name AS role_name
            FROM   users u
            JOIN   roles r ON r.id = u.role_id
            WHERE  u.id = :id
            LIMIT  1
        ');
        $stmt->execute([':id' => $uid]);
        $student = $stmt->fetch();
        if (!$student) {
            json_error('Student not found.', 404);
        }
        if (($student['role_name'] ?? '') !== 'student') {
            json_error('Only student accounts can be toggled.', 403);
        }

        $newState = $student['is_active'] ? 0 : 1;
        db()->prepare('UPDATE users SET is_active=:s WHERE id=:id')->execute([':s' => $newState, ':id' => $uid]);

        $action = $newState ? 'user.activated' : 'user.deactivated';
        log_activity($admin['id'], $action, 'user', $uid,
            'Admin ' . ($newState ? 'activated' : 'deactivated') . " student: {$student['email']}");

        push_notification($uid, $newState ? 'account.activated' : 'account.deactivated',
            $newState ? 'Account Activated' : 'Account Deactivated',
            $newState ? 'Your account has been activated. You can now log in.'
                      : 'Your account has been deactivated. Contact administration for details.'
        );
        json_success(['is_active' => $newState], $newState ? 'Account activated.' : 'Account deactivated.');
    } catch (Throwable $e) {
        error_log($e->getMessage());
        json_error('Could not update account status. Please try again.', 500);
    }
}

json_error('Bad request.', 400);
