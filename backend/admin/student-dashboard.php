<?php
/**
 * GET /backend/admin/student-dashboard.php
 * Returns summary stats for the STUDENT dashboard.
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);
$user = require_auth('student');

$db  = db();
$uid = $user['id'];

// My ticket counts by status
$statusCounts = $db->prepare("
    SELECT status, COUNT(*) AS cnt FROM tickets
    WHERE  user_id=:uid AND status != 'draft'
    GROUP  BY status
");
$statusCounts->execute([':uid' => $uid]);
$myStatuses = $statusCounts->fetchAll(PDO::FETCH_KEY_PAIR);

// My draft count
$drafts = (int)$db->prepare("SELECT COUNT(*) FROM tickets WHERE user_id=:uid AND status='draft'")
    ->execute([':uid' => $uid]) ? $db->query("SELECT COUNT(*) FROM tickets WHERE user_id=$uid AND status='draft'")->fetchColumn() : 0;

$draftStmt = $db->prepare("SELECT COUNT(*) FROM tickets WHERE user_id=:uid AND status='draft'");
$draftStmt->execute([':uid' => $uid]);
$drafts = (int)$draftStmt->fetchColumn();

// Unread notifications
$notifStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=:uid AND is_read=0");
$notifStmt->execute([':uid' => $uid]);
$unread = (int)$notifStmt->fetchColumn();

// Recent tickets (last 5)
$recentStmt = $db->prepare("
    SELECT t.id, t.reference, t.subject, t.type, t.status, t.priority,
           t.submitted_at, t.updated_at, c.name AS category_name
    FROM   tickets t JOIN categories c ON c.id=t.category_id
    WHERE  t.user_id=:uid AND t.status != 'draft'
    ORDER  BY t.updated_at DESC LIMIT 5
");
$recentStmt->execute([':uid' => $uid]);
$recent = $recentStmt->fetchAll();

// Recent notifications (last 5)
$notifRecentStmt = $db->prepare("
    SELECT id, type, title, body, is_read, created_at, ticket_id
    FROM   notifications WHERE user_id=:uid ORDER BY created_at DESC LIMIT 5
");
$notifRecentStmt->execute([':uid' => $uid]);
$notifications = $notifRecentStmt->fetchAll();

json_success([
    'status_counts'        => $myStatuses,
    'draft_count'          => $drafts,
    'unread_notifications' => $unread,
    'recent_tickets'       => $recent,
    'recent_notifications' => $notifications,
]);
