<?php
/**
 * POST /backend/tickets/update_ticket.php
 * Student: update own ticket only if status is draft or new.
 * Body: id, category_id?, subcategory_id?, subject?, description?, priority?, is_draft?, files[] (multipart)
 * Draft → submitted: send is_draft=false while ticket status is draft.
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$user = require_auth('student');
$body = require_input(['id']);

$ticketId = (int) $body['id'];

$stmt = db()->prepare('SELECT * FROM tickets WHERE id = :id LIMIT 1');
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();

if (!$ticket) {
    json_error('Ticket not found.', 404);
}
if ((int) $ticket['user_id'] !== (int) $user['id']) {
    json_error('Access denied.', 403);
}
if (!in_array($ticket['status'], ['new', 'draft'], true)) {
    json_error('This ticket can no longer be edited.', 403);
}

$isDraftFlag = filter_var($body['is_draft'] ?? true, FILTER_VALIDATE_BOOLEAN);
if ($ticket['status'] === 'draft' && !$isDraftFlag) {
    $chk = db()->prepare('
        SELECT student_status
        FROM   student_profiles
        WHERE  user_id = :id
        LIMIT  1
    ');
    $chk->execute([':id' => $user['id']]);
    $row = $chk->fetch();
    if (!$row || $row['student_status'] !== 'active') {
        json_error('Your student profile is not active. You cannot submit tickets. Contact administration.', 403);
    }
}

$type = $ticket['type'];

$fields = [];
$params = [':id' => $ticketId];

foreach (['subject', 'description', 'priority'] as $field) {
    if (isset($body[$field]) && $body[$field] !== '') {
        $fields[] = "`$field` = :$field";
        $params[":$field"] = $body[$field];
    }
}

if (isset($body['category_id'])) {
    $cid = (int) $body['category_id'];
    $stmt2 = db()->prepare('SELECT id FROM categories WHERE id = :cid AND type = :type AND is_active = 1');
    $stmt2->execute([':cid' => $cid, ':type' => $type]);
    if (!$stmt2->fetch()) {
        json_error('Invalid category for this ticket type.', 422);
    }
    $fields[]       = '`category_id` = :category_id';
    $params[':category_id'] = $cid;
}

if (array_key_exists('subcategory_id', $body)) {
    $fields[] = '`subcategory_id` = :subcategory_id';
    $params[':subcategory_id'] = !empty($body['subcategory_id']) ? (int) $body['subcategory_id'] : null;
}

if (isset($params[':category_id']) && array_key_exists('subcategory_id', $body) && !empty($body['subcategory_id'])) {
    $sv = db()->prepare('
        SELECT id FROM subcategories
        WHERE id = :sid AND category_id = :cid AND is_active = 1
        LIMIT 1
    ');
    $sv->execute([
        ':sid' => (int) $body['subcategory_id'],
        ':cid' => (int) ($params[':category_id'] ?? $ticket['category_id']),
    ]);
    if (!$sv->fetch()) {
        json_error('Invalid or inactive subcategory for the selected category.', 422);
    }
} elseif (!isset($params[':category_id']) && array_key_exists('subcategory_id', $body) && !empty($body['subcategory_id'])) {
    $sv = db()->prepare('
        SELECT id FROM subcategories
        WHERE id = :sid AND category_id = :cid AND is_active = 1
        LIMIT 1
    ');
    $sv->execute([':sid' => (int) $body['subcategory_id'], ':cid' => (int) $ticket['category_id']]);
    if (!$sv->fetch()) {
        json_error('Invalid or inactive subcategory for the selected category.', 422);
    }
}

if ($ticket['status'] === 'draft' && !$isDraftFlag) {
    $fields[]              = '`status` = :newstatus';
    $fields[]              = '`submitted_at` = NOW()';
    $params[':newstatus'] = 'new';

    db()->prepare('
        INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
        VALUES (:tid, :uid, \'draft\', \'new\', \'Draft submitted by student.\')
    ')->execute([':tid' => $ticketId, ':uid' => $user['id']]);
}

$hasFiles = !empty($_FILES['files']);
if (empty($fields) && !$hasFiles) {
    json_error('No changes provided.', 422);
}

if (!empty($fields)) {
    $sql = 'UPDATE tickets SET ' . implode(', ', $fields) . ' WHERE id = :id';
    db()->prepare($sql)->execute($params);
}

if ($hasFiles) {
    $files = $_FILES['files'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    for ($i = 0; $i < $count; $i++) {
        $file = [
            'name'     => is_array($files['name']) ? $files['name'][$i] : $files['name'],
            'type'     => is_array($files['type']) ? $files['type'][$i] : $files['type'],
            'tmp_name' => is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'],
            'error'    => is_array($files['error']) ? $files['error'][$i] : $files['error'],
            'size'     => is_array($files['size']) ? $files['size'][$i] : $files['size'],
        ];
        store_uploaded_file($file, $ticketId, $user['id']);
    }
}

log_activity($user['id'], 'ticket.updated', 'ticket', $ticketId, "Ticket #{$ticket['reference']} updated.");

json_success(['id' => $ticketId], 'Ticket updated successfully.');
