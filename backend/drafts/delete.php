<?php
/**
 * POST /backend/drafts/delete.php
 * Body: { id }
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$user     = require_auth('student');
$body     = require_input(['id']);
$ticketId = (int)$body['id'];

$stmt = db()->prepare("SELECT * FROM tickets WHERE id=:id AND status='draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket)                                json_error('Draft not found.', 404);
if ((int)$ticket['user_id'] !== $user['id']) json_error('Access denied.', 403);

// Remove files from disk
$stmt2 = db()->prepare("SELECT file_path FROM ticket_files WHERE ticket_id=:id");
$stmt2->execute([':id' => $ticketId]);
foreach ($stmt2->fetchAll() as $f) {
    $fp = __DIR__ . '/../../' . $f['file_path'];
    if (file_exists($fp)) @unlink($fp);
}
db()->prepare("DELETE FROM tickets WHERE id=:id")->execute([':id' => $ticketId]);
log_activity($user['id'],'ticket.draft_deleted','ticket',$ticketId,"Draft {$ticket['reference']} deleted.");
json_success(null, 'Draft deleted.');
