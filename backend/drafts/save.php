<?php
/**
 * POST /backend/drafts/save.php
 * Quick-save a new draft without full validation.
 * Body: { type, category_id, subject?, description?, priority?, subcategory_id? }
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$user = require_auth('student');
$body = require_input(['type', 'category_id']);

$type = in_array($body['type'], ['request','complaint']) ? $body['type'] : null;
if (!$type) json_error('Type must be request or complaint.', 422);

$categoryId    = (int)$body['category_id'];
$subcategoryId = !empty($body['subcategory_id']) ? (int)$body['subcategory_id'] : null;
$subject       = $body['subject']     ?? 'Untitled Draft';
$description   = $body['description'] ?? '';
$priority      = in_array($body['priority'] ?? 'normal', ['low','normal','high','urgent'])
                    ? ($body['priority'] ?? 'normal') : 'normal';

$stmt = db()->prepare("SELECT id FROM categories WHERE id=:id AND type=:type AND is_active=1");
$stmt->execute([':id' => $categoryId, ':type' => $type]);
if (!$stmt->fetch()) json_error('Invalid or inactive category.', 422);

$reference = generate_ticket_reference();
db()->prepare("
    INSERT INTO tickets (reference,user_id,category_id,subcategory_id,type,priority,subject,description,status)
    VALUES(:ref,:uid,:cat,:sub,:type,:priority,:subject,:desc,'draft')
")->execute([
    ':ref' => $reference, ':uid' => $user['id'], ':cat' => $categoryId,
    ':sub' => $subcategoryId, ':type' => $type, ':priority' => $priority,
    ':subject' => $subject, ':desc' => $description,
]);
$ticketId = (int)db()->lastInsertId();

db()->prepare("INSERT INTO ticket_status_history (ticket_id,changed_by,from_status,to_status,note) VALUES(:tid,:uid,NULL,'draft','Draft saved.')")
    ->execute([':tid' => $ticketId, ':uid' => $user['id']]);

log_activity($user['id'],'ticket.draft_saved','ticket',$ticketId,"Draft saved: $reference");
json_success(['id' => $ticketId, 'reference' => $reference], 'Draft saved.', 201);
