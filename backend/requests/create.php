<?php
/**
 * POST /backend/requests/create.php
 * Body (multipart/form-data or JSON):
 *   category_id, subcategory_id?, subject, description, priority?
 *   is_draft? (boolean)
 *   files[]  (optional file uploads)
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);

$user = require_auth('student');

$body = require_input(['category_id', 'subject', 'description']);

$categoryId    = (int) $body['category_id'];
$subcategoryId = !empty($body['subcategory_id']) ? (int) $body['subcategory_id'] : null;
$subject       = $body['subject'];
$description   = $body['description'];
$priority      = in_array($body['priority'] ?? 'normal', ['low','normal','high','urgent'])
                    ? ($body['priority'] ?? 'normal') : 'normal';
$isDraft       = filter_var($body['is_draft'] ?? false, FILTER_VALIDATE_BOOLEAN);

// Validate category belongs to 'request' type
$stmt = db()->prepare("SELECT id FROM categories WHERE id = :id AND type = 'request' AND is_active = 1");
$stmt->execute([':id' => $categoryId]);
if (!$stmt->fetch()) json_error('Invalid or inactive request category.', 422);

$status    = $isDraft ? 'draft' : 'new';
$reference = generate_ticket_reference();

$stmt = db()->prepare("
    INSERT INTO tickets
        (reference, user_id, category_id, subcategory_id, type, priority,
         subject, description, status, submitted_at)
    VALUES
        (:ref, :uid, :cat, :sub, 'request', :priority,
         :subject, :desc, :status, :submitted)
");
$stmt->execute([
    ':ref'       => $reference,
    ':uid'       => $user['id'],
    ':cat'       => $categoryId,
    ':sub'       => $subcategoryId,
    ':priority'  => $priority,
    ':subject'   => $subject,
    ':desc'      => $description,
    ':status'    => $status,
    ':submitted' => $isDraft ? null : date('Y-m-d H:i:s'),
]);

$ticketId = (int) db()->lastInsertId();

// Record status history
$stmt2 = db()->prepare("
    INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
    VALUES (:tid, :uid, NULL, :status, :note)
");
$stmt2->execute([
    ':tid'    => $ticketId,
    ':uid'    => $user['id'],
    ':status' => $status,
    ':note'   => $isDraft ? 'Ticket saved as draft.' : 'Ticket submitted by student.',
]);

// Handle file uploads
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
        $uploadedFiles[] = store_uploaded_file($file, $ticketId, $user['id']);
    }
}

log_activity($user['id'], $isDraft ? 'ticket.draft_created' : 'ticket.created',
    'ticket', $ticketId,
    ($isDraft ? 'Draft' : 'Ticket') . " created: $reference",
    ['reference' => $reference, 'type' => 'request']
);

json_success([
    'id'        => $ticketId,
    'reference' => $reference,
    'status'    => $status,
    'files'     => $uploadedFiles,
], $isDraft ? 'Draft saved successfully.' : 'Request submitted successfully.', 201);
