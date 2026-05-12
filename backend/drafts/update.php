<?php
/**
 * POST /backend/drafts/update.php
 * Update an existing draft. Can also submit (is_draft=false).
 * Body: { id, subject?, description?, category_id?, subcategory_id?, priority?, is_draft? }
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

$fields = []; $params = [':id' => $ticketId];
foreach (['subject','description','priority'] as $f) {
    if (isset($body[$f]) && $body[$f] !== '') { $fields[] = "`$f`=:$f"; $params[":$f"] = $body[$f]; }
}
if (isset($body['category_id'])) {
    $fields[] = '`category_id`=:category_id'; $params[':category_id'] = (int)$body['category_id'];
}
if (array_key_exists('subcategory_id', $body)) {
    $fields[] = '`subcategory_id`=:subcategory_id';
    $params[':subcategory_id'] = !empty($body['subcategory_id']) ? (int)$body['subcategory_id'] : null;
}

// Submit draft
$isDraft = filter_var($body['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
if (!$isDraft) {
    // Ensure required fields are present
    $finalSubject = $body['subject'] ?? $ticket['subject'];
    $finalDesc    = $body['description'] ?? $ticket['description'];
    if (empty(trim($finalSubject)) || empty(trim($finalDesc))) {
        json_error('Subject and description are required to submit.', 422);
    }
    $fields[] = '`status`=:status'; $fields[] = '`submitted_at`=NOW()'; $params[':status'] = 'new';
    db()->prepare("INSERT INTO ticket_status_history (ticket_id,changed_by,from_status,to_status,note) VALUES(:tid,:uid,'draft','new','Draft submitted.')")
        ->execute([':tid' => $ticketId, ':uid' => $user['id']]);
}

if (!empty($fields)) {
    db()->prepare('UPDATE tickets SET '.implode(',',$fields).' WHERE id=:id')->execute($params);
}

log_activity($user['id'], $isDraft ? 'ticket.draft_updated' : 'ticket.submitted',
    'ticket', $ticketId, ($isDraft ? 'Draft updated' : 'Draft submitted') . ": {$ticket['reference']}");

json_success(['id' => $ticketId], $isDraft ? 'Draft updated.' : 'Ticket submitted successfully.');
