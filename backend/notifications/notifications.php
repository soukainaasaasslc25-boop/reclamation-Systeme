<?php
/**
 * GET  /backend/notifications/notifications.php        — List notifications
 * POST /backend/notifications/notifications.php        — Mark as read
 *      body: { id? } — if id omitted, marks ALL as read
 */
require_once __DIR__ . '/../config/auth.php';
$user   = require_auth();
$method = $_SERVER['REQUEST_METHOD'];

// ── GET: list ─────────────────────────────────────────────
if ($method === 'GET') {
    $page    = (int)($_GET['page']     ?? 1);
    $perPage = (int)($_GET['per_page'] ?? 15);
    $unread  = isset($_GET['unread'])  ? (int)$_GET['unread'] : null;

    $where  = ['n.user_id = :uid'];
    $params = [':uid' => $user['id']];
    if ($unread !== null) { $where[] = 'n.is_read = :unread'; $params[':unread'] = $unread; }

    $whereStr = 'WHERE ' . implode(' AND ', $where);
    $countSql = "SELECT COUNT(*) FROM notifications n $whereStr";
    $dataSql  = "
        SELECT n.id, n.type, n.title, n.body, n.is_read, n.read_at, n.created_at,
               n.ticket_id, t.reference AS ticket_reference
        FROM   notifications n
        LEFT JOIN tickets t ON t.id = n.ticket_id
        $whereStr
        ORDER BY n.created_at DESC
    ";

    $result = paginate($countSql, $dataSql, $params, $page, $perPage);

    // Unread count
    $stmt = db()->prepare("SELECT COUNT(*) FROM notifications WHERE user_id=:uid AND is_read=0");
    $stmt->execute([':uid' => $user['id']]);
    $result['unread_count'] = (int)$stmt->fetchColumn();

    json_success($result);
}

// ── POST: mark as read ────────────────────────────────────
if ($method === 'POST') {
    $body = get_body();
    $id   = isset($body['id']) ? (int)$body['id'] : null;

    if ($id) {
        // Mark single notification — must belong to current user
        $stmt = db()->prepare("SELECT id FROM notifications WHERE id=:id AND user_id=:uid LIMIT 1");
        $stmt->execute([':id' => $id, ':uid' => $user['id']]);
        if (!$stmt->fetch()) json_error('Notification not found.', 404);

        db()->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE id=:id")
            ->execute([':id' => $id]);
        json_success(null, 'Notification marked as read.');
    } else {
        // Mark all as read
        db()->prepare("UPDATE notifications SET is_read=1, read_at=NOW() WHERE user_id=:uid AND is_read=0")
            ->execute([':uid' => $user['id']]);
        json_success(null, 'All notifications marked as read.');
    }
}

json_error('Method not allowed.', 405);
