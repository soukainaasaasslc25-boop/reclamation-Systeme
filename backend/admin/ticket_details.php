<?php
/**
 * GET /backend/admin/ticket_details.php?id=X
 * Full ticket payload for administrators (all responses including internal notes).
 */
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_error('Method not allowed.', 405);
}

require_auth('admin');

$ticketId = (int) ($_GET['id'] ?? 0);
if (!$ticketId) {
    json_error('Ticket ID is required.', 422);
}

// ── Core ticket + relations ─────────────────────────────────
$stmt = db()->prepare('
    SELECT t.*,
           c.name AS category_name, c.type AS category_type,
           sc.name AS subcategory_name,
           CONCAT(u.first_name, \' \', u.last_name) AS student_name,
           u.email AS student_email,
           COALESCE(sp.student_id, \'\') AS student_id,
           sp.cef AS student_cef,
           sp.cin AS student_cin,
           sp.phone AS student_phone,
           sp.filiere AS student_filiere,
           sp.group_name AS student_group_name,
           CONCAT(a.first_name, \' \', a.last_name) AS assigned_to_name,
           a.email AS assigned_to_email
    FROM   tickets t
    JOIN   categories c ON c.id = t.category_id
    LEFT JOIN subcategories sc ON sc.id = t.subcategory_id
    JOIN   users u ON u.id = t.user_id
    LEFT JOIN student_profiles sp ON sp.user_id = u.id
    LEFT JOIN users a ON a.id = t.assigned_to
    WHERE  t.id = :id
    LIMIT  1
');
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket) {
    json_error('Ticket not found.', 404);
}

// ── Conversation (admin sees internal notes) ───────────────
$stmt2 = db()->prepare('
    SELECT tr.id, tr.message, tr.is_internal, tr.created_at,
           CONCAT(u.first_name, \' \', u.last_name) AS sender_name,
           r.name AS sender_role
    FROM   ticket_responses tr
    JOIN   users u ON u.id = tr.sender_id
    JOIN   roles r ON r.id = u.role_id
    WHERE  tr.ticket_id = :id
    ORDER BY tr.created_at ASC
');
$stmt2->execute([':id' => $ticketId]);
$ticket['responses'] = $stmt2->fetchAll();

// ── Attachments ────────────────────────────────────────────
$stmt3 = db()->prepare('
    SELECT tf.id, tf.original_name, tf.file_path, tf.mime_type, tf.file_size,
           tf.created_at, tf.response_id,
           CONCAT(u.first_name, \' \', u.last_name) AS uploaded_by_name
    FROM   ticket_files tf
    JOIN   users u ON u.id = tf.uploaded_by
    WHERE  tf.ticket_id = :id
    ORDER BY tf.created_at ASC
');
$stmt3->execute([':id' => $ticketId]);
$ticket['files'] = $stmt3->fetchAll();

// ── Status timeline ────────────────────────────────────────
$stmt4 = db()->prepare('
    SELECT tsh.from_status, tsh.to_status, tsh.note, tsh.created_at,
           CONCAT(u.first_name, \' \', u.last_name) AS changed_by_name,
           r.name AS changed_by_role
    FROM   ticket_status_history tsh
    JOIN   users u ON u.id = tsh.changed_by
    JOIN   roles r ON r.id = u.role_id
    WHERE  tsh.ticket_id = :id
    ORDER BY tsh.created_at ASC
');
$stmt4->execute([':id' => $ticketId]);
$ticket['status_history'] = $stmt4->fetchAll();

json_success($ticket);
