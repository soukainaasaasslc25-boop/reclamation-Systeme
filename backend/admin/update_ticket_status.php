<?php
/**
 * POST /backend/admin/update_ticket_status.php
 * Controlled status transitions + rejection handling.
 *
 * Allowed:
 *   new           → opened
 *   opened        → in_progress
 *   in_progress   → completed
 *   (non-draft)   → rejected
 *
 * Body: { id, status, note?, rejection_reason? }
 */
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$admin = require_auth('admin');
$body  = require_input(['id', 'status']);

$ticketId  = (int) $body['id'];
$newStatus = $body['status'];
$note      = isset($body['note']) ? trim((string) $body['note']) : null;
$note      = $note === '' ? null : $note;
$reason    = isset($body['rejection_reason']) ? trim((string) $body['rejection_reason']) : null;

$allowedTargets = ['opened', 'in_progress', 'completed', 'rejected'];
if (!in_array($newStatus, $allowedTargets, true)) {
    json_error('Invalid target status.', 422);
}

if ($newStatus === 'rejected' && ($reason === null || $reason === '')) {
    json_error('Rejection reason is required.', 422);
}

// ── Load ticket ──────────────────────────────────────────────
$stmt = db()->prepare("SELECT * FROM tickets WHERE id = :id AND status != 'draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) {
    json_error('Ticket not found.', 404);
}

$oldStatus = $ticket['status'];
if ($oldStatus === $newStatus) {
    json_error('Ticket already has this status.', 409);
}

// ── Transition rules ───────────────────────────────────────
$isReject = ($newStatus === 'rejected');
if (!$isReject) {
    $allowed = match ($oldStatus) {
        'new'           => ['opened'],
        'opened'        => ['in_progress'],
        'in_progress'   => ['completed'],
        default         => [],
    };
    if (!in_array($newStatus, $allowed, true)) {
        json_error('This status change is not allowed.', 422);
    }
}

$pdo = db();

try {
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }

    // ── Build UPDATE for tickets ─────────────────────────────
    $setParts = ['`status` = :status', '`updated_at` = NOW()'];
    $params    = [':status' => $newStatus, ':id' => $ticketId];

    if ($newStatus === 'opened') {
        $setParts[] = '`opened_at` = COALESCE(`opened_at`, NOW())';
    }
    if ($newStatus === 'completed') {
        $setParts[] = '`resolved_at` = NOW()';
    }
    if ($newStatus === 'rejected') {
        $setParts[]        = '`rejection_reason` = :reason';
        $params[':reason'] = $reason;
    } else {
        $setParts[] = '`rejection_reason` = NULL';
    }

    $sql = 'UPDATE tickets SET ' . implode(', ', $setParts) . ' WHERE id = :id';
    $pdo->prepare($sql)->execute($params);

    // ── Status history ───────────────────────────────────────
    $pdo->prepare('
        INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
        VALUES (:tid, :uid, :from_st, :to_st, :note)
    ')->execute([
        ':tid'    => $ticketId,
        ':uid'    => $admin['id'],
        ':from_st' => $oldStatus,
        ':to_st'   => $newStatus,
        ':note'    => $note,
    ]);

    // ── Activity log ─────────────────────────────────────────
    log_activity_pdo(
        $pdo,
        $admin['id'],
        'ticket.status_changed',
        'ticket',
        $ticketId,
        "Status changed from {$oldStatus} to {$newStatus} on #{$ticket['reference']}",
        ['from' => $oldStatus, 'to' => $newStatus, 'reason' => $reason]
    );

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    json_error('Could not update ticket status. Please try again.', 500);
}

// ── Notify student (post-commit; non-fatal if helper swallows errors) ──
$statusLabels = [
    'opened'       => 'Opened',
    'in_progress'  => 'In Progress',
    'completed'    => 'Completed',
    'rejected'     => 'Rejected',
];
$label        = $statusLabels[$newStatus] ?? $newStatus;
$notifBody    = "Your ticket #{$ticket['reference']} status changed to: {$label}.";
if ($newStatus === 'rejected') {
    $notifBody .= " Reason: {$reason}";
}

push_notification(
    (int) $ticket['user_id'],
    'ticket.status_changed',
    'Ticket Status Updated',
    $notifBody,
    $ticketId
);

json_success(['id' => $ticketId, 'status' => $newStatus], 'Status updated successfully.');
