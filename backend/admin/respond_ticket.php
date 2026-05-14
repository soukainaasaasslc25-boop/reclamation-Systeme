<?php
/**
 * POST /backend/admin/respond_ticket.php
 * Admin reply on a ticket with optional internal note and optional attachments.
 *
 * Body (multipart): ticket_id, message, is_internal? (boolean), files[]?
 */
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$admin = require_auth('admin');
$body  = require_input(['ticket_id', 'message']);

$ticketId   = (int) $body['ticket_id'];
$message    = trim((string) $body['message']);
$isInternal = filter_var($body['is_internal'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

if ($message === '') {
    json_error('Message cannot be empty.', 422);
}

// ── Load ticket ────────────────────────────────────────────
$stmt = db()->prepare("SELECT * FROM tickets WHERE id = :id AND status != 'draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) {
    json_error('Ticket not found.', 404);
}

// ── Validate uploads (no disk writes yet) ──────────────────
$fileSlots = [];
if (!empty($_FILES['files'])) {
    $files = $_FILES['files'];
    $count = is_array($files['name']) ? count($files['name']) : 1;
    if ($count > 5) {
        json_error('Maximum 5 files allowed.', 422);
    }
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

$pdo         = db();
$savedPaths  = [];
$responseId  = null;
$uploadedMeta = [];

try {
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }

    // ── Persist response row ─────────────────────────────────
    $pdo->prepare('
        INSERT INTO ticket_responses (ticket_id, sender_id, message, is_internal)
        VALUES (:tid, :sid, :msg, :internal)
    ')->execute([
        ':tid'      => $ticketId,
        ':sid'      => $admin['id'],
        ':msg'      => $message,
        ':internal' => $isInternal,
    ]);
    $responseId = (int) $pdo->lastInsertId();

    // ── Attachments (move + DB row inside same transaction) ─
    $uploadedMeta = [];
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
                (:tid, :rid, :uid, :oname, :sname, :path, :mime, :size)
        ')->execute([
            ':tid'   => $ticketId,
            ':rid'   => $responseId,
            ':uid'   => $admin['id'],
            ':oname' => $oname,
            ':sname' => $storedName,
            ':path'  => $relativePath,
            ':mime'  => $mimeType,
            ':size'  => $file['size'],
        ]);

        $uploadedMeta[] = [
            'id'             => (int) $pdo->lastInsertId(),
            'original_name'  => $oname,
            'stored_name'    => $storedName,
            'file_path'      => $relativePath,
            'mime_type'      => $mimeType,
            'file_size'      => $file['size'],
        ];
    }

    // ── Activity log (same connection / transaction) ─────────
    log_activity_pdo(
        $pdo,
        $admin['id'],
        'ticket.response_added',
        'ticket',
        $ticketId,
        ($isInternal ? 'Internal note' : 'Response') . " added to #{$ticket['reference']}",
        ['response_id' => $responseId, 'internal' => (bool) $isInternal]
    );

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach ($savedPaths as $p) {
        if (is_string($p) && is_file($p)) {
            @unlink($p);
        }
    }
    error_log($e->getMessage());
    json_error('Could not save response. Please try again.', 500);
}

// ── Student notification (after successful commit) ──────────
if (!$isInternal) {
    push_notification(
        (int) $ticket['user_id'],
        'ticket.response_added',
        'New Response on Your Ticket',
        "An administrator has responded to ticket #{$ticket['reference']}.",
        $ticketId
    );
}

json_success(['response_id' => $responseId, 'files' => $uploadedMeta], 'Response sent.', 201);
