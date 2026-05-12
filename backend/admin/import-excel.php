<?php
/**
 * POST /backend/admin/import-excel.php
 * Upload an Excel/CSV file and bulk-import students.
 * Expected columns: first_name, last_name, email, student_id, department, program, academic_year, phone
 */
require_once __DIR__ . '/../config/auth.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_error('Method not allowed.', 405);
$admin = require_auth('admin');

if (empty($_FILES['file'])) json_error('No file uploaded.', 422);

$file = $_FILES['file'];
$ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

if (!in_array($ext, ['csv', 'xlsx', 'xls'])) {
    json_error('Only CSV and Excel files are supported.', 422);
}

// ── CSV parsing (built-in, no dependency) ─────────────────
$rows = [];
if ($ext === 'csv') {
    $handle = fopen($file['tmp_name'], 'r');
    $headers = array_map('trim', fgetcsv($handle));
    while (($row = fgetcsv($handle)) !== false) {
        if (count($row) === count($headers)) {
            $rows[] = array_combine($headers, array_map('trim', $row));
        }
    }
    fclose($handle);
} else {
    // For Excel files, require PhpSpreadsheet (composer).
    // If not installed, return a helpful error.
    $spreadsheetLib = __DIR__ . '/../../vendor/autoload.php';
    if (!file_exists($spreadsheetLib)) {
        json_error('Excel import requires PhpSpreadsheet. Install via: composer require phpoffice/phpspreadsheet', 501);
    }
    require_once $spreadsheetLib;
    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file['tmp_name']);
    $sheet       = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
    $headers     = array_map('trim', array_shift($sheet));
    foreach ($sheet as $r) {
        if (array_filter($r)) {
            $rows[] = array_combine($headers, array_map('trim', $r));
        }
    }
}

$required = ['first_name', 'last_name', 'email', 'student_id'];
$roleId   = db()->query("SELECT id FROM roles WHERE name='student'")->fetchColumn();
$created  = 0; $skipped = 0; $errors = [];

db()->beginTransaction();
try {
    foreach ($rows as $i => $row) {
        $line = $i + 2; // 1-indexed + header row
        foreach ($required as $f) {
            if (empty($row[$f])) {
                $errors[] = "Row $line: missing field '$f'.";
                $skipped++;
                continue 2;
            }
        }
        if (!validate_email($row['email'])) {
            $errors[] = "Row $line: invalid email '{$row['email']}'.";
            $skipped++; continue;
        }
        $dup = db()->prepare("SELECT id FROM users WHERE email=:e OR student_id=:s LIMIT 1");
        $dup->execute([':e' => $row['email'], ':s' => $row['student_id']]);
        if ($dup->fetch()) { $skipped++; continue; }

        // Default password = student_id (student must change on first login)
        $hash = password_hash($row['student_id'], PASSWORD_BCRYPT, ['cost' => 12]);

        db()->prepare("
            INSERT INTO users (role_id,first_name,last_name,email,password_hash,student_id,department,program,academic_year,phone,is_active)
            VALUES(:rid,:fn,:ln,:email,:hash,:sid,:dept,:prog,:year,:phone,1)
        ")->execute([
            ':rid'   => $roleId,                ':fn'    => $row['first_name'],
            ':ln'    => $row['last_name'],       ':email' => $row['email'],
            ':hash'  => $hash,                  ':sid'   => $row['student_id'],
            ':dept'  => $row['department']    ?? null,
            ':prog'  => $row['program']       ?? null,
            ':year'  => $row['academic_year'] ?? null,
            ':phone' => $row['phone']         ?? null,
        ]);
        $created++;
    }
    db()->commit();
} catch (Throwable $e) {
    db()->rollBack();
    json_error('Import failed: ' . $e->getMessage(), 500);
}

log_activity($admin['id'], 'students.imported', null, null,
    "Bulk import: $created created, $skipped skipped.",
    ['created' => $created, 'skipped' => $skipped]);

json_success([
    'created' => $created,
    'skipped' => $skipped,
    'errors'  => $errors,
], "$created student(s) imported successfully.");
