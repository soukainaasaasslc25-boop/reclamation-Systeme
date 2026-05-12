<?php
/**
 * GET /backend/drafts/list.php
 * Returns all draft tickets (any type) for the current student.
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);
$user    = require_auth('student');
$page    = (int)($_GET['page'] ?? 1);
$perPage = (int)($_GET['per_page'] ?? 10);

$params   = [':uid' => $user['id']];
$countSql = "SELECT COUNT(*) FROM tickets t WHERE t.user_id=:uid AND t.status='draft'";
$dataSql  = "
    SELECT t.id, t.reference, t.subject, t.type, t.priority, t.created_at, t.updated_at,
           c.name AS category_name, sc.name AS subcategory_name
    FROM   tickets t
    JOIN   categories c ON c.id=t.category_id
    LEFT JOIN subcategories sc ON sc.id=t.subcategory_id
    WHERE  t.user_id=:uid AND t.status='draft'
    ORDER BY t.updated_at DESC
";
json_success(paginate($countSql, $dataSql, $params, $page, $perPage));
