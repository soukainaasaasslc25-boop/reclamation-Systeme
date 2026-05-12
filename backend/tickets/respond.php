<?php
/**
 * POST /backend/tickets/respond.php
 * Students can send a follow-up message on their own ticket.
 * Body (multipart): { ticket_id, message }
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$user = require_auth('student');
$body = require_input(['ticket_id', 'message']);

$ticketId = (int)$body['ticket_id'];
$message  = $body['message'];

$stmt = db()->prepare("SELECT * FROM tickets WHERE id=:id AND status NOT IN ('draft','completed','rejected') LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket)                                json_error('Ticket not found or not open for replies.', 404);
if ((int)$ticket['user_id'] !== $user['id']) json_error('Access denied.', 403);

db()->prepare("
    INSERT INTO ticket_responses (ticket_id, sender_id, message, is_internal)
    VALUES (:tid, :sid, :msg, 0)
")->execute([':tid' => $ticketId, ':sid' => $user['id'], ':msg' => $message]);
$responseId = (int)db()->lastInsertId();

// Handle file attachments
$uploadedFiles = [];
if (!empty($_FILES['files'])) {
    $files = $_FILES['files'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    for ($i = 0; $i < $count; $i++) {
        $file = [
            'name'     => is_array($files['name'])     ? $files['name'][$i]     : $files['name'],
            'type'     => is_array($files['type'])     ? $files['type'][$i]     : $files['type'],
            'tmp_name' => is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'],
            'error'    => is_array($files['error'])    ? $files['error'][$i]    : $files['error'],
            'size'     => is_array($files['size'])     ? $files['size'][$i]     : $files['size'],
        ];
        $uploadedFiles[] = store_uploaded_file($file, $ticketId, $user['id'], $responseId);
    }
}

// Notify admins (notify assigned admin or all admins if unassigned)
if ($ticket['assigned_to']) {
    push_notification(
        $ticket['assigned_to'], 'ticket.student_reply',
        'Student Follow-Up',
        "Student replied on ticket #{$ticket['reference']}.",
        $ticketId
    );
} else {
    // Notify all admins
    $admins = db()->query("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.name='admin' AND u.is_active=1")->fetchAll();
    foreach ($admins as $a) {
        push_notification($a['id'], 'ticket.student_reply',
            'Student Follow-Up',
            "Student replied on ticket #{$ticket['reference']}.",
            $ticketId);
    }
}

log_activity($user['id'],'ticket.student_reply','ticket',$ticketId,"Student replied on #{$ticket['reference']}");
json_success(['response_id' => $responseId, 'files' => $uploadedFiles], 'Reply sent.', 201);
