<?php
/**
 * GET /backend/requests/list.php
 * Lists tickets of type='request' for the current student.
 * Query params: page, per_page, status, category_id, search
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);

$user = require_auth('student');

$page      = (int) ($_GET['page']        ?? 1);
$perPage   = (int) ($_GET['per_page']    ?? 10);
$status    = $_GET['status']             ?? null;
$catId     = $_GET['category_id']        ?? null;
$search    = trim($_GET['search']        ?? '');

$where  = ["t.user_id = :uid", "t.type = 'request'"];
$params = [':uid' => $user['id']];

if ($status)  { $where[] = "t.status = :status";      $params[':status'] = $status; }
if ($catId)   { $where[] = "t.category_id = :catId";  $params[':catId']  = $catId; }
if ($search)  {
    $where[] = "(t.subject LIKE :search OR t.reference LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereStr = 'WHERE ' . implode(' AND ', $where);

$countSql = "SELECT COUNT(*) FROM tickets t $whereStr";
$dataSql  = "
    SELECT t.id, t.reference, t.subject, t.status, t.priority, t.type,
           t.submitted_at, t.created_at, t.updated_at,
           c.name AS category_name, sc.name AS subcategory_name,
           (SELECT COUNT(*) FROM ticket_responses tr WHERE tr.ticket_id = t.id AND tr.is_internal = 0) AS response_count,
           (SELECT COUNT(*) FROM ticket_files tf WHERE tf.ticket_id = t.id) AS file_count
    FROM   tickets t
    JOIN   categories c  ON c.id = t.category_id
    LEFT JOIN subcategories sc ON sc.id = t.subcategory_id
    $whereStr
    ORDER BY t.updated_at DESC
";

$result = paginate($countSql, $dataSql, $params, $page, $perPage);
json_success($result);
