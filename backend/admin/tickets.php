<?php
/**
 * GET /backend/admin/tickets.php
 * Paginated list of tickets (admin queue). Excludes drafts unless legacy data needs them.
 *
 * Query: page, per_page, type, status, category_id, priority, assigned_to, search, date_from, date_to
 */
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

require_auth('admin');

// ── Pagination & filters ─────────────────────────────────────
$page     = (int) ($_GET['page']     ?? 1);
$perPage  = (int) ($_GET['per_page'] ?? 15);
$type     = isset($_GET['type']) && $_GET['type'] !== '' ? $_GET['type'] : null;
$status   = isset($_GET['status']) && $_GET['status'] !== '' ? $_GET['status'] : null;
$catId    = isset($_GET['category_id']) && $_GET['category_id'] !== '' ? (int) $_GET['category_id'] : null;
$priority = isset($_GET['priority']) && $_GET['priority'] !== '' ? $_GET['priority'] : null;
$search   = trim($_GET['search']    ?? '');
$assigned = isset($_GET['assigned_to']) && $_GET['assigned_to'] !== '' ? (int) $_GET['assigned_to'] : null;
$dateFrom = $_GET['date_from']      ?? null;
$dateTo   = $_GET['date_to']        ?? null;

$allowedTypes     = ['request', 'complaint'];
$allowedStatuses  = ['draft', 'new', 'opened', 'in_progress', 'completed', 'rejected'];
$allowedPriorities = ['low', 'normal', 'high', 'urgent'];

if ($type !== null && !in_array($type, $allowedTypes, true)) {
    json_error('Invalid type filter.', 422);
}
if ($status !== null && !in_array($status, $allowedStatuses, true)) {
    json_error('Invalid status filter.', 422);
}
if ($priority !== null && !in_array($priority, $allowedPriorities, true)) {
    json_error('Invalid priority filter.', 422);
}

// ── WHERE builder ──────────────────────────────────────────
$where  = ["t.status != 'draft'"];
$params = [];

if ($type !== null) {
    $where[]          = 't.type = :type';
    $params[':type'] = $type;
}
if ($status !== null) {
    $where[]            = 't.status = :status';
    $params[':status'] = $status;
}
if ($catId) {
    $where[]           = 't.category_id = :catId';
    $params[':catId'] = $catId;
}
if ($priority !== null) {
    $where[]              = 't.priority = :priority';
    $params[':priority'] = $priority;
}
if ($assigned) {
    $where[]              = 't.assigned_to = :assigned';
    $params[':assigned'] = $assigned;
}
if ($search !== '') {
    $where[]      = '(t.subject LIKE :s OR t.reference LIKE :s OR u.email LIKE :s
        OR sp.student_id LIKE :s OR COALESCE(sp.cef, \'\') LIKE :s OR COALESCE(sp.cin, \'\') LIKE :s)';
    $params[':s'] = "%$search%";
}
if ($dateFrom) {
    $where[]           = 't.submitted_at >= :df';
    $params[':df']    = $dateFrom . ' 00:00:00';
}
if ($dateTo) {
    $where[]           = 't.submitted_at <= :dt';
    $params[':dt']    = $dateTo . ' 23:59:59';
}

$whereStr = 'WHERE ' . implode(' AND ', $where);

// ── Joins: student profile for canonical student_id / search ──
$joins = "
    FROM   tickets t
    JOIN   users u ON u.id = t.user_id
    LEFT JOIN student_profiles sp ON sp.user_id = u.id
    JOIN   categories c ON c.id = t.category_id
    LEFT JOIN subcategories sc ON sc.id = t.subcategory_id
    LEFT JOIN users a ON a.id = t.assigned_to
";

$countSql = "SELECT COUNT(*) $joins $whereStr";

$dataSql = "
    SELECT t.id, t.reference, t.subject, t.type, t.status, t.priority,
           t.submitted_at, t.updated_at, t.opened_at, t.resolved_at,
           c.name AS category_name, sc.name AS subcategory_name,
           CONCAT(u.first_name, ' ', u.last_name) AS student_name,
           u.email AS student_email,
           COALESCE(sp.student_id, '') AS student_id,
           CONCAT(a.first_name, ' ', a.last_name) AS assigned_to_name,
           t.assigned_to AS assigned_to_id,
           (SELECT COUNT(*) FROM ticket_responses tr WHERE tr.ticket_id = t.id) AS response_count
    $joins
    $whereStr
    ORDER BY
        FIELD(t.status, 'new', 'opened', 'in_progress', 'completed', 'rejected'),
        FIELD(t.priority, 'urgent', 'high', 'normal', 'low'),
        t.updated_at DESC
";

// ── Summary widget counts (non-draft) ───────────────────────
$summary = db()->query("
    SELECT status, COUNT(*) AS cnt
    FROM   tickets
    WHERE  status != 'draft'
    GROUP BY status
")->fetchAll(PDO::FETCH_KEY_PAIR);

$result            = paginate($countSql, $dataSql, $params, $page, $perPage);
$result['summary'] = $summary;

json_success($result);
