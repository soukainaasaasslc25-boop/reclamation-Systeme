<?php
/**
 * GET /backend/admin/dashboard.php
 * Returns summary stats for the admin dashboard widgets.
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);
require_auth('admin');

$db = db();

// Ticket counts by status
$statusCounts = $db->query("
    SELECT status, COUNT(*) AS cnt FROM tickets
    WHERE  status != 'draft'
    GROUP  BY status
")->fetchAll(PDO::FETCH_KEY_PAIR);

// Ticket counts by type
$typeCounts = $db->query("
    SELECT type, COUNT(*) AS cnt FROM tickets
    WHERE  status != 'draft'
    GROUP  BY type
")->fetchAll(PDO::FETCH_KEY_PAIR);

// Total students
$totalStudents = (int)$db->query("
    SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='student'
")->fetchColumn();

$activeStudents = (int)$db->query("
    SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='student' AND u.is_active=1
")->fetchColumn();

// Tickets submitted in the last 30 days (trend)
$trend = $db->query("
    SELECT DATE(submitted_at) AS day, COUNT(*) AS cnt
    FROM   tickets
    WHERE  submitted_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND status != 'draft'
    GROUP  BY DATE(submitted_at)
    ORDER  BY day ASC
")->fetchAll();

// Average resolution time (days) for completed tickets
$avgResolution = $db->query("
    SELECT ROUND(AVG(TIMESTAMPDIFF(HOUR, submitted_at, resolved_at) / 24), 1)
    FROM   tickets WHERE status='completed' AND submitted_at IS NOT NULL AND resolved_at IS NOT NULL
")->fetchColumn();

// Recent tickets (last 5)
$recentTickets = $db->query("
    SELECT t.reference, t.subject, t.type, t.status, t.priority, t.submitted_at,
           CONCAT(u.first_name,' ',u.last_name) AS student_name
    FROM   tickets t JOIN users u ON u.id=t.user_id
    WHERE  t.status != 'draft'
    ORDER  BY t.submitted_at DESC LIMIT 5
")->fetchAll();

json_success([
    'status_counts'    => $statusCounts,
    'type_counts'      => $typeCounts,
    'students'         => ['total' => $totalStudents, 'active' => $activeStudents],
    'trend_30d'        => $trend,
    'avg_resolution_d' => $avgResolution,
    'recent_tickets'   => $recentTickets,
]);
