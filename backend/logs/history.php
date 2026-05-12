<?php
/**
 * GET  /backend/logs/history.php
 * Query params: page, per_page, user_id, action, entity_type, date_from, date_to, search
 *
 * Admins see all logs. Students see only their own.
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);
$user = require_auth();

$page     = (int)($_GET['page']        ?? 1);
$perPage  = (int)($_GET['per_page']    ?? 20);
$userId   = $_GET['user_id']           ?? null;
$action   = $_GET['action']            ?? null;
$entity   = $_GET['entity_type']       ?? null;
$dateFrom = $_GET['date_from']         ?? null;
$dateTo   = $_GET['date_to']           ?? null;
$search   = trim($_GET['search']       ?? '');

$where  = [];
$params = [];

// Students can only see their own logs
if ($user['role'] === 'student') {
    $where[]           = 'l.user_id = :uid';
    $params[':uid']    = $user['id'];
} elseif ($userId) {
    $where[]           = 'l.user_id = :uid';
    $params[':uid']    = $userId;
}

if ($action)   { $where[] = 'l.action = :action';           $params[':action'] = $action; }
if ($entity)   { $where[] = 'l.entity_type = :entity';      $params[':entity'] = $entity; }
if ($dateFrom) { $where[] = 'l.created_at >= :df';          $params[':df']     = $dateFrom . ' 00:00:00'; }
if ($dateTo)   { $where[] = 'l.created_at <= :dt';          $params[':dt']     = $dateTo   . ' 23:59:59'; }
if ($search !== '') {
    $where[]           = '(l.description LIKE :s OR l.action LIKE :s)';
    $params[':s']      = "%$search%";
}

$whereStr = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$countSql = "SELECT COUNT(*) FROM activity_logs l $whereStr";
$dataSql  = "
    SELECT l.id, l.action, l.entity_type, l.entity_id, l.description, l.metadata,
           l.ip_address, l.created_at,
           CONCAT(u.first_name,' ',u.last_name) AS user_name,
           u.email AS user_email, r.name AS user_role
    FROM   activity_logs l
    LEFT JOIN users u ON u.id = l.user_id
    LEFT JOIN roles r ON r.id = u.role_id
    $whereStr
    ORDER BY l.created_at DESC
";

json_success(paginate($countSql, $dataSql, $params, $page, $perPage));
