<?php
/**
 * GET /backend/admin/export.php
 * Query params: format=csv|pdf, type?, status?, date_from?, date_to?
 *
 * CSV: built-in (no dependency)
 * PDF: requires mPDF  (composer require mpdf/mpdf)
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_error('Method not allowed.', 405);
require_auth('admin');

$format   = strtolower($_GET['format'] ?? 'csv');
$type     = $_GET['type']      ?? null;
$status   = $_GET['status']    ?? null;
$dateFrom = $_GET['date_from'] ?? null;
$dateTo   = $_GET['date_to']   ?? null;

// Build query
$where  = ["t.status != 'draft'"];
$params = [];
if ($type)     { $where[] = "t.type=:type";          $params[':type']   = $type; }
if ($status)   { $where[] = "t.status=:status";      $params[':status'] = $status; }
if ($dateFrom) { $where[] = "t.submitted_at>=:df";   $params[':df']     = $dateFrom . ' 00:00:00'; }
if ($dateTo)   { $where[] = "t.submitted_at<=:dt";   $params[':dt']     = $dateTo   . ' 23:59:59'; }

$whereStr = 'WHERE ' . implode(' AND ', $where);
$stmt = db()->prepare("
    SELECT t.reference, t.type, t.status, t.priority, t.subject,
           t.submitted_at, t.resolved_at,
           c.name AS category,
           CONCAT(u.first_name,' ',u.last_name) AS student_name,
           u.email AS student_email, u.student_id,
           CONCAT(a.first_name,' ',a.last_name) AS assigned_to
    FROM   tickets t
    JOIN   categories c ON c.id=t.category_id
    JOIN   users u ON u.id=t.user_id
    LEFT JOIN users a ON a.id=t.assigned_to
    $whereStr
    ORDER BY t.submitted_at DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$headers = ['Reference','Type','Status','Priority','Category','Subject',
            'Student Name','Student Email','Student ID','Assigned To',
            'Submitted At','Resolved At'];

// ── CSV ───────────────────────────────────────────────────
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tickets_export_' . date('Ymd_His') . '.csv"');
    // Remove JSON header set by helpers
    header_remove('Content-Type');
    header('Content-Type: text/csv; charset=utf-8');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM for Excel
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, [
            $row['reference'], $row['type'], $row['status'], $row['priority'],
            $row['category'], $row['subject'], $row['student_name'],
            $row['student_email'], $row['student_id'], $row['assigned_to'],
            $row['submitted_at'], $row['resolved_at'],
        ]);
    }
    fclose($out);
    exit;
}

// ── PDF ───────────────────────────────────────────────────
if ($format === 'pdf') {
    $autoload = __DIR__ . '/../../vendor/autoload.php';
    if (!file_exists($autoload)) {
        json_error('PDF export requires mPDF. Install: composer require mpdf/mpdf', 501);
    }
    require_once $autoload;

    $html  = '<html><head><style>';
    $html .= 'body{font-family:Arial,sans-serif;font-size:10px;}';
    $html .= 'table{width:100%;border-collapse:collapse;}';
    $html .= 'th{background:#1e3a5f;color:#fff;padding:5px;}';
    $html .= 'td{border:1px solid #ccc;padding:4px;}';
    $html .= 'tr:nth-child(even){background:#f5f5f5;}';
    $html .= '</style></head><body>';
    $html .= '<h2 style="color:#1e3a5f">Tickets Export — ' . date('d/m/Y H:i') . '</h2>';
    $html .= '<table><thead><tr>';
    foreach ($headers as $h) $html .= "<th>$h</th>";
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $html .= '<tr>';
        foreach ([$r['reference'],$r['type'],$r['status'],$r['priority'],$r['category'],
                  $r['subject'],$r['student_name'],$r['student_email'],$r['student_id'],
                  $r['assigned_to'],$r['submitted_at'],$r['resolved_at']] as $cell) {
            $html .= '<td>' . htmlspecialchars((string)$cell) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></body></html>';

    $mpdf = new \Mpdf\Mpdf(['orientation' => 'L', 'margin_left' => 5, 'margin_right' => 5]);
    $mpdf->WriteHTML($html);
    $mpdf->Output('tickets_export_' . date('Ymd_His') . '.pdf', 'D');
    exit;
}

json_error('Unsupported format. Use csv or pdf.', 400);
