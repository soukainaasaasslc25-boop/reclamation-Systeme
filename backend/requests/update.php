<?php
/**
 * PUT /backend/requests/update.php
 * Students can only update tickets with status = 'new' or 'draft'.
 * Body: { id, category_id?, subcategory_id?, subject?, description?, priority?, is_draft? }
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);

$user = require_auth('student');
$body = require_input(['id']);

$ticketId = (int) $body['id'];

// Fetch ticket and ownership
$stmt = db()->prepare("SELECT * FROM tickets WHERE id = :id AND type = 'request' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket)                               json_error('Ticket not found.', 404);
if ((int)$ticket['user_id'] !== $user['id']) json_error('Access denied.', 403);
if (!in_array($ticket['status'], ['new', 'draft'])) {
    json_error('This ticket can no longer be edited.', 403);
}

// Build update fields dynamically
$fields = [];
$params = [':id' => $ticketId];

$allowed = ['subject', 'description', 'priority'];
foreach ($allowed as $field) {
    if (isset($body[$field]) && $body[$field] !== '') {
        $fields[] = "`$field` = :$field";
        $params[":$field"] = $body[$field];
    }
}

if (isset($body['category_id'])) {
    $stmt2 = db()->prepare("SELECT id FROM categories WHERE id=:cid AND type='request' AND is_active=1");
    $stmt2->execute([':cid' => $body['category_id']]);
    if (!$stmt2->fetch()) json_error('Invalid category.', 422);
    $fields[] = '`category_id` = :category_id';
    $params[':category_id'] = (int)$body['category_id'];
}

if (array_key_exists('subcategory_id', $body)) {
    $fields[] = '`subcategory_id` = :subcategory_id';
    $params[':subcategory_id'] = !empty($body['subcategory_id']) ? (int)$body['subcategory_id'] : null;
}

// Handle submit (draft → new)
$isDraft = filter_var($body['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
if ($ticket['status'] === 'draft' && !$isDraft) {
    $fields[] = '`status` = :status';
    $fields[] = '`submitted_at` = NOW()';
    $params[':status'] = 'new';

    $stmt3 = db()->prepare("
        INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
        VALUES (:tid, :uid, 'draft', 'new', 'Draft submitted by student.')
    ");
    $stmt3->execute([':tid' => $ticketId, ':uid' => $user['id']]);
}

if (empty($fields)) json_error('No changes provided.', 422);

$sql = 'UPDATE tickets SET ' . implode(', ', $fields) . ' WHERE id = :id';
db()->prepare($sql)->execute($params);

// Handle additional file uploads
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
        store_uploaded_file($file, $ticketId, $user['id']);
    }
}

log_activity($user['id'], 'ticket.updated', 'ticket', $ticketId, "Ticket #{$ticket['reference']} updated.");

json_success(['id' => $ticketId], 'Ticket updated successfully.');
