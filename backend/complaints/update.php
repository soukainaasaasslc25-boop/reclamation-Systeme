<?php
/**
 * POST /backend/complaints/update.php
 * Students can only update complaints with status = 'new' or 'draft'.
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$user     = require_auth('student');
$body     = require_input(['id']);
$ticketId = (int)$body['id'];

$stmt = db()->prepare("SELECT * FROM tickets WHERE id=:id AND type='complaint' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket)                                json_error('Ticket not found.', 404);
if ((int)$ticket['user_id'] !== $user['id']) json_error('Access denied.', 403);
if (!in_array($ticket['status'], ['new','draft'])) json_error('This ticket can no longer be edited.', 403);

$fields = []; $params = [':id' => $ticketId];
foreach (['subject','description','priority'] as $f) {
    if (isset($body[$f]) && $body[$f] !== '') { $fields[] = "`$f`=:$f"; $params[":$f"] = $body[$f]; }
}
if (isset($body['category_id'])) {
    $s = db()->prepare("SELECT id FROM categories WHERE id=:c AND type='complaint' AND is_active=1");
    $s->execute([':c' => $body['category_id']]);
    if (!$s->fetch()) json_error('Invalid category.', 422);
    $fields[] = '`category_id`=:category_id'; $params[':category_id'] = (int)$body['category_id'];
}
if (array_key_exists('subcategory_id', $body)) {
    $fields[] = '`subcategory_id`=:subcategory_id';
    $params[':subcategory_id'] = !empty($body['subcategory_id']) ? (int)$body['subcategory_id'] : null;
}
$isDraft = filter_var($body['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
if ($ticket['status'] === 'draft' && !$isDraft) {
    $fields[] = '`status`=:status'; $fields[] = '`submitted_at`=NOW()'; $params[':status'] = 'new';
    db()->prepare("INSERT INTO ticket_status_history (ticket_id,changed_by,from_status,to_status,note) VALUES(:tid,:uid,'draft','new','Draft submitted by student.')")
        ->execute([':tid' => $ticketId, ':uid' => $user['id']]);
}
if (empty($fields)) json_error('No changes provided.', 422);
db()->prepare('UPDATE tickets SET '.implode(',',$fields).' WHERE id=:id')->execute($params);
log_activity($user['id'], 'ticket.updated', 'ticket', $ticketId, "Complaint #{$ticket['reference']} updated.");
json_success(['id' => $ticketId], 'Complaint updated successfully.');
