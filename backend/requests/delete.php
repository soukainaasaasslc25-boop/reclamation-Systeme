<?php
/**
 * POST /backend/requests/delete.php
 * Students can only delete draft tickets.
 * Body: { id }
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);

$user     = require_auth('student');
$body     = require_input(['id']);
$ticketId = (int) $body['id'];

$stmt = db()->prepare("SELECT * FROM tickets WHERE id = :id AND type = 'request' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket)                                json_error('Ticket not found.', 404);
if ((int)$ticket['user_id'] !== $user['id']) json_error('Access denied.', 403);
if ($ticket['status'] !== 'draft')           json_error('Only draft tickets can be deleted.', 403);

// Delete attached files from disk
$stmt2 = db()->prepare("SELECT file_path FROM ticket_files WHERE ticket_id = :id");
$stmt2->execute([':id' => $ticketId]);
foreach ($stmt2->fetchAll() as $file) {
    $fullPath = __DIR__ . '/../../' . $file['file_path'];
    if (file_exists($fullPath)) @unlink($fullPath);
}

db()->prepare("DELETE FROM tickets WHERE id = :id")->execute([':id' => $ticketId]);

log_activity($user['id'], 'ticket.deleted', 'ticket', $ticketId,
    "Draft ticket #{$ticket['reference']} deleted by student.");

json_success(null, 'Draft deleted successfully.');
