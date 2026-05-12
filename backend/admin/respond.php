<?php
/**
 * POST /backend/admin/respond.php
 * Add an admin response (or internal note) to a ticket.
 * Body (multipart): { ticket_id, message, is_internal? }
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$admin = require_auth('admin');
$body  = require_input(['ticket_id', 'message']);

$ticketId   = (int)$body['ticket_id'];
$message    = $body['message'];
$isInternal = filter_var($body['is_internal'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

$stmt = db()->prepare("SELECT * FROM tickets WHERE id=:id AND status!='draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) json_error('Ticket not found.', 404);

// Insert response
db()->prepare("
    INSERT INTO ticket_responses (ticket_id, sender_id, message, is_internal)
    VALUES (:tid, :sid, :msg, :internal)
")->execute([':tid' => $ticketId, ':sid' => $admin['id'],
             ':msg' => $message, ':internal' => $isInternal]);
$responseId = (int)db()->lastInsertId();

// Handle file attachments on response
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
        $uploadedFiles[] = store_uploaded_file($file, $ticketId, $admin['id'], $responseId);
    }
}

// Notify student (unless internal note)
if (!$isInternal) {
    push_notification(
        $ticket['user_id'], 'ticket.response_added',
        'New Response on Your Ticket',
        "An administrator has responded to ticket #{$ticket['reference']}.",
        $ticketId
    );
}

log_activity($admin['id'], 'ticket.response_added', 'ticket', $ticketId,
    ($isInternal ? 'Internal note' : 'Response') . " added to #{$ticket['reference']}");

json_success(['response_id' => $responseId, 'files' => $uploadedFiles], 'Response sent.', 201);
