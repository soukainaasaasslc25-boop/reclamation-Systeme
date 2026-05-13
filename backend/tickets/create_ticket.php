<?php
/**
 * POST /backend/tickets/create_ticket.php
 * Student: create request or complaint (multipart or JSON).
 * Body: type (request|complaint), category_id, subcategory_id?, subject, description,
 *       priority?, is_draft?, files[] (multipart)
 *
 * Flow: validate input & files → DB transaction (reference, ticket, history, files, activity log).
 */

require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$user = require_auth('student');

$body = get_body();
$type = $body['type'] ?? null;
if (!in_array($type, ['request', 'complaint'], true)) {
    json_error('Type must be request or complaint.', 422);
}
if (empty($body['category_id'])) {
    json_error('Missing required fields: category_id', 422, ['category_id']);
}

$categoryId    = (int) $body['category_id'];
$subcategoryId = !empty($body['subcategory_id']) ? (int) $body['subcategory_id'] : null;
$isDraft       = filter_var($body['is_draft'] ?? false, FILTER_VALIDATE_BOOLEAN);

$subject     = trim((string) ($body['subject'] ?? ''));
$description = trim((string) ($body['description'] ?? ''));
if ($isDraft) {
    if ($subject === '') {
        $subject = 'Untitled draft';
    }
} elseif ($subject === '' || $description === '') {
    json_error('Title and description are required to submit a ticket.', 422);
}

if (mb_strlen($subject) > 255) {
    json_error('Subject is too long.', 422);
}

$priority = in_array($body['priority'] ?? 'normal', ['low', 'normal', 'high', 'urgent'], true)
    ? ($body['priority'] ?? 'normal')
    : 'normal';

if (!$isDraft) {
    $chk = db()->prepare('
        SELECT sp.student_status, u.is_active
        FROM   student_profiles sp
        JOIN   users u ON u.id = sp.user_id
        WHERE  sp.user_id = :id
        LIMIT  1
    ');
    $chk->execute([':id' => $user['id']]);
    $row = $chk->fetch();
    if (
        !$row
        || (int) $row['is_active'] !== 1
        || $row['student_status'] !== 'active'
    ) {
        json_error('Your account is inactive. Contact administration.', 403);
    }
}

$stmt = db()->prepare('SELECT id FROM categories WHERE id = :id AND type = :type AND is_active = 1');
$stmt->execute([':id' => $categoryId, ':type' => $type]);
if (!$stmt->fetch()) {
    json_error('Invalid or inactive category for this ticket type.', 422);
}

if ($subcategoryId !== null) {
    $sv = db()->prepare('
        SELECT id FROM subcategories
        WHERE id = :sid AND category_id = :cid AND is_active = 1
        LIMIT 1
    ');
    $sv->execute([':sid' => $subcategoryId, ':cid' => $categoryId]);
    if (!$sv->fetch()) {
        json_error('Invalid or inactive subcategory for the selected category.', 422);
    }
}

$status = $isDraft ? 'draft' : 'new';

// ── Normalize & validate uploads before transaction (no disk writes yet) ──
$fileSlots = [];
if (!empty($_FILES['files'])) {
    $files = $_FILES['files'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    if ($count > 5) {
        json_error('Maximum 5 files allowed.', 422);
    }
    // Per-file size & MIME: validate_uploaded_file_security() enforces MAX_FILE_SIZE (10MB)
    for ($i = 0; $i < $count; $i++) {
        $file = [
            'name'     => is_array($files['name']) ? $files['name'][$i] : $files['name'],
            'type'     => is_array($files['type']) ? $files['type'][$i] : $files['type'],
            'tmp_name' => is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'],
            'error'    => is_array($files['error']) ? $files['error'][$i] : $files['error'],
            'size'     => is_array($files['size']) ? $files['size'][$i] : $files['size'],
        ];
        $mime           = validate_uploaded_file_security($file);
        $fileSlots[] = ['file' => $file, 'mime' => $mime];
    }
}

$pdo          = db();
$savedPaths   = [];
$uploadedMeta = [];
$ticketId     = null;
$reference    = null;

try {
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }

    $reference = generate_ticket_reference($pdo);

    $stmt = $pdo->prepare('
        INSERT INTO tickets
            (reference, user_id, category_id, subcategory_id, type, priority,
             subject, description, status, submitted_at)
        VALUES
            (:ref, :uid, :cat, :sub, :type, :priority,
             :subject, :desc, :status, :submitted)
    ');
    $stmt->execute([
        ':ref'       => $reference,
        ':uid'       => $user['id'],
        ':cat'       => $categoryId,
        ':sub'       => $subcategoryId,
        ':type'      => $type,
        ':priority'  => $priority,
        ':subject'   => $subject,
        ':desc'      => $description,
        ':status'    => $status,
        ':submitted' => $isDraft ? null : date('Y-m-d H:i:s'),
    ]);

    $ticketId = (int) $pdo->lastInsertId();

    $note = $isDraft ? 'Ticket saved as draft.' : 'Ticket submitted by student.';
    $pdo->prepare('
        INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
        VALUES (:tid, :uid, NULL, :status, :note)
    ')->execute([
        ':tid'    => $ticketId,
        ':uid'    => $user['id'],
        ':status' => $status,
        ':note'   => $note,
    ]);

    foreach ($fileSlots as $slot) {
        $file     = $slot['file'];
        $mimeType = $slot['mime'];
        $safeExt  = mime_to_safe_extension($mimeType);
        if (!is_string($safeExt) || trim($safeExt) === '') {
            throw new RuntimeException('Unsupported file type.');
        }
        $storedName = bin2hex(random_bytes(16)) . '.' . $safeExt;
        $destDir    = UPLOAD_DIR . date('Y/m/');
        if (!is_dir($destDir)) {
            if (!mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                throw new RuntimeException('Upload directory creation failed.');
            }
        }
        $destPath     = $destDir . $storedName;
        $relativePath = 'uploads/' . date('Y/m/') . $storedName;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            throw new RuntimeException('Failed to save uploaded file.');
        }
        $savedPaths[] = $destPath;

        $oname = basename((string) $file['name']);
        $pdo->prepare('
            INSERT INTO ticket_files
                (ticket_id, response_id, uploaded_by, original_name, stored_name, file_path, mime_type, file_size)
            VALUES
                (:tid, NULL, :uid, :oname, :sname, :path, :mime, :size)
        ')->execute([
            ':tid'   => $ticketId,
            ':uid'   => $user['id'],
            ':oname' => $oname,
            ':sname' => $storedName,
            ':path'  => $relativePath,
            ':mime'  => $mimeType,
            ':size'  => $file['size'],
        ]);

        $uploadedMeta[] = [
            'id'            => (int) $pdo->lastInsertId(),
            'original_name' => $oname,
            'stored_name'   => $storedName,
            'file_path'     => $relativePath,
            'mime_type'     => $mimeType,
            'file_size'     => $file['size'],
        ];
    }

    $logType = $isDraft ? 'ticket.draft_created' : 'ticket.created';
    log_activity_pdo(
        $pdo,
        $user['id'],
        $logType,
        'ticket',
        $ticketId,
        ($isDraft ? 'Draft' : 'Ticket') . " created: $reference",
        ['reference' => $reference, 'type' => $type]
    );

    $notifBody = "Your ticket {$reference} has been created successfully.";
    $pdo->prepare('
        INSERT INTO notifications (user_id, ticket_id, type, title, body)
        VALUES (:uid, :tid, :type, :title, :body)
    ')->execute([
        ':uid'   => $user['id'],
        ':tid'   => $ticketId,
        ':type'  => 'ticket_created',
        ':title' => 'Ticket created',
        ':body'  => $notifBody,
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    error_log($e->getMessage());
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($savedPaths as $p) {
        if (is_string($p) && is_file($p)) {
            @unlink($p);
        }
    }
    json_error('Could not create ticket. Please try again.', 500);
}

json_success([
    'id'        => $ticketId,
    'reference' => $reference,
    'status'    => $status,
    'type'      => $type,
    'files'     => $uploadedMeta,
], $isDraft ? 'Draft saved successfully.' : 'Ticket submitted successfully.', 201);
