<?php
/**
 * POST /backend/admin/assign_ticket.php
 * Assign or unassign a handling administrator on a ticket.
 *
 * Body: { ticket_id, assigned_to } — assigned_to may be null or omitted to clear assignment.
 */
require_once __DIR__ . '/../config/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method not allowed.', 405);
}

$admin = require_auth('admin');
$body  = get_body();

if (empty($body['ticket_id'])) {
    json_error('Missing required fields: ticket_id', 422, ['ticket_id']);
}

$ticketId = (int) $body['ticket_id'];
$rawAssign  = $body['assigned_to'] ?? null;
$assigneeId = ($rawAssign === null || $rawAssign === '') ? null : (int) $rawAssign;

if ($ticketId < 1) {
    json_error('Invalid ticket_id.', 422);
}

// ── Load ticket ──────────────────────────────────────────────
$stmt = db()->prepare("SELECT * FROM tickets WHERE id = :id AND status != 'draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) {
    json_error('Ticket not found.', 404);
}

$previousAssignee = $ticket['assigned_to'] !== null ? (int) $ticket['assigned_to'] : null;

// ── Validate assignee is an admin user (when set) ────────────
if ($assigneeId !== null) {
    if ($assigneeId < 1) {
        json_error('Invalid assigned_to.', 422);
    }
    $chk = db()->prepare('
        SELECT u.id
        FROM   users u
        JOIN   roles r ON r.id = u.role_id
        WHERE  u.id = :id AND r.name = \'admin\' AND u.is_active = 1
        LIMIT  1
    ');
    $chk->execute([':id' => $assigneeId]);
    if (!$chk->fetch()) {
        json_error('Assignee must be an active administrator.', 422);
    }
}

if ($previousAssignee === $assigneeId) {
    json_error('Assignment unchanged.', 409);
}

$pdo = db();

try {
    if (!$pdo->inTransaction()) {
        $pdo->beginTransaction();
    }

    $pdo->prepare('UPDATE tickets SET assigned_to = :aid, updated_at = NOW() WHERE id = :tid')->execute([
        ':aid' => $assigneeId,
        ':tid' => $ticketId,
    ]);

    $meta = [
        'from' => $previousAssignee,
        'to'   => $assigneeId,
    ];
    log_activity_pdo(
        $pdo,
        $admin['id'],
        'ticket.assigned',
        'ticket',
        $ticketId,
        $assigneeId
            ? "Ticket #{$ticket['reference']} assigned to admin user #{$assigneeId}"
            : "Ticket #{$ticket['reference']} unassigned",
        $meta
    );

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log($e->getMessage());
    json_error('Could not update assignment. Please try again.', 500);
}

// ── Notify newly assigned admin ─────────────────────────────
if ($assigneeId !== null && $assigneeId !== (int) $admin['id']) {
    push_notification(
        $assigneeId,
        'ticket.assigned_to_you',
        'Ticket assigned to you',
        "Ticket {$ticket['reference']} has been assigned to you.",
        $ticketId
    );
}

json_success([
    'ticket_id'   => $ticketId,
    'assigned_to' => $assigneeId,
], 'Assignment updated successfully.');
