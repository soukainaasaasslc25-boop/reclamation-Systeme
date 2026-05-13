<?php
/**
 * GET /backend/tickets/get_tickets.php
 * Student: paginated list of own tickets only.
 *
 * Query: page, per_page, status, type (request|complaint), search
 * Each item: id, reference, subject, category, status, created_at
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

$user = require_auth('student');

$page    = (int) ($_GET['page'] ?? 1);
$perPage = (int) ($_GET['per_page'] ?? 10);
$status  = isset($_GET['status']) && $_GET['status'] !== '' ? $_GET['status'] : null;
$type    = isset($_GET['type']) && $_GET['type'] !== '' ? $_GET['type'] : null;
$search  = trim($_GET['search'] ?? '');

$allowedStatuses = ['draft', 'new', 'opened', 'in_progress', 'completed', 'rejected'];
if ($status !== null && !in_array($status, $allowedStatuses, true)) {
    json_error('Invalid status filter.', 422);
}
if ($type !== null && $type !== '' && !in_array($type, ['request', 'complaint'], true)) {
    json_error('Invalid type filter.', 422);
}

$where  = ['t.user_id = :uid'];
$params = [':uid' => $user['id']];

if ($status !== null) {
    $where[]            = 't.status = :status';
    $params[':status'] = $status;
}
if ($type !== null && $type !== '') {
    $where[]          = 't.type = :type';
    $params[':type'] = $type;
}
if ($search !== '') {
    $where[]             = '(t.subject LIKE :search OR t.reference LIKE :search)';
    $params[':search'] = "%$search%";
}

$whereStr = 'WHERE ' . implode(' AND ', $where);

$countSql = "SELECT COUNT(*) FROM tickets t $whereStr";
$dataSql  = "
    SELECT t.id,
           t.reference,
           t.subject,
           c.name AS category,
           t.status,
           t.created_at
    FROM   tickets t
    JOIN   categories c ON c.id = t.category_id
    $whereStr
    ORDER BY t.created_at DESC
";

$result = paginate($countSql, $dataSql, $params, $page, $perPage);

// Normalise keys for API consumers (explicit shape)
$result['items'] = array_map(static function (array $row): array {
    return [
        'id'          => (int) $row['id'],
        'reference'   => $row['reference'],
        'subject'     => $row['subject'],
        'category'    => $row['category'],
        'status'      => $row['status'],
        'created_at'  => $row['created_at'],
    ];
}, $result['items'] ?? []);

json_success($result);
