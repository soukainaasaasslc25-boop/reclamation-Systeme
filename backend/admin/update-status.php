<?php
/**
 * POST /backend/admin/update-status.php
 * Body: { id, status, note?, rejection_reason?, assigned_to? }
 *
 * Valid transitions:
 *   new         → opened | rejected
 *   opened      → in_progress | rejected
 *   in_progress → completed | rejected
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$admin = require_auth('admin');
$body  = require_input(['id', 'status']);

$ticketId  = (int)$body['id'];
$newStatus = $body['status'];
$note      = $body['note']             ?? null;
$reason    = $body['rejection_reason'] ?? null;
$assignTo  = isset($body['assigned_to']) ? (int)$body['assigned_to'] : null;

$allowedStatuses = ['opened', 'in_progress', 'completed', 'rejected'];
if (!in_array($newStatus, $allowedStatuses)) json_error("Invalid status: $newStatus", 422);
if ($newStatus === 'rejected' && empty($reason)) json_error('Rejection reason is required.', 422);

$stmt = db()->prepare("SELECT * FROM tickets WHERE id=:id AND status!='draft' LIMIT 1");
$stmt->execute([':id' => $ticketId]);
$ticket = $stmt->fetch();
if (!$ticket) json_error('Ticket not found.', 404);

$oldStatus = $ticket['status'];
if ($oldStatus === $newStatus) json_error('Ticket already has this status.', 409);

// Build update fields
$fields = ['`status`=:status', '`updated_at`=NOW()'];
$params = [':status' => $newStatus, ':id' => $ticketId];

if ($newStatus === 'opened')      { $fields[] = '`opened_at`=NOW()'; }
if ($newStatus === 'completed')   { $fields[] = '`resolved_at`=NOW()'; }
if ($newStatus === 'rejected')    { $fields[] = '`rejection_reason`=:reason'; $params[':reason'] = $reason; }
if ($assignTo !== null)           { $fields[] = '`assigned_to`=:assigned'; $params[':assigned'] = $assignTo; }

db()->prepare('UPDATE tickets SET ' . implode(',', $fields) . ' WHERE id=:id')->execute($params);

// Record status history
db()->prepare("
    INSERT INTO ticket_status_history (ticket_id, changed_by, from_status, to_status, note)
    VALUES (:tid, :uid, :from, :to, :note)
")->execute([':tid' => $ticketId, ':uid' => $admin['id'],
             ':from' => $oldStatus, ':to' => $newStatus, ':note' => $note]);

// Notify student
$statusLabels = [
    'opened'      => 'Opened',
    'in_progress' => 'In Progress',
    'completed'   => 'Completed',
    'rejected'    => 'Rejected',
];
$notifBody = "Your ticket #{$ticket['reference']} status changed to: " . ($statusLabels[$newStatus] ?? $newStatus);
if ($newStatus === 'rejected') $notifBody .= ". Reason: $reason";

push_notification(
    $ticket['user_id'],
    'ticket.status_changed',
    'Ticket Status Updated',
    $notifBody,
    $ticketId
);

log_activity($admin['id'], 'ticket.status_changed', 'ticket', $ticketId,
    "Status changed from $oldStatus to $newStatus on #{$ticket['reference']}",
    ['from' => $oldStatus, 'to' => $newStatus, 'reason' => $reason]
);

json_success(['id' => $ticketId, 'status' => $newStatus], 'Status updated successfully.');
