<?php
/**
 * Global Helper Functions
 * -----------------------------------------------
 * Shared utilities used across all backend endpoints.
 */

// ── Bootstrap ──────────────────────────────────────────────
require_once __DIR__ . '/database.php';

// Ensure every response is JSON
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: http://localhost');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ── Response Helpers ───────────────────────────────────────

function json_success(mixed $data = null, string $message = 'OK', int $code = 200): void {
    http_response_code($code);
    echo json_encode([
        'success' => true,
        'message' => $message,
        'data'    => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function json_error(string $message, int $code = 400, mixed $errors = null): void {
    http_response_code($code);
    $payload = ['success' => false, 'message' => $message];
    if ($errors !== null) $payload['errors'] = $errors;
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Input Helpers ──────────────────────────────────────────

/**
 * Parse JSON body OR fall back to $_POST.
 */
function get_body(): array {
    $raw = file_get_contents('php://input');
    if (!empty($raw)) {
        $decoded = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE) return $decoded;
    }
    return $_POST;
}

function input(string $key, mixed $default = null): mixed {
    $body = get_body();
    $value = $body[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $value;
}

function require_input(array $fields): array {
    $body = get_body();
    $missing = [];
    $values  = [];

    foreach ($fields as $field) {
        $val = $body[$field] ?? $_GET[$field] ?? null;
        if ($val === null || (is_string($val) && trim($val) === '')) {
            $missing[] = $field;
        } else {
            $values[$field] = is_string($val) ? trim($val) : $val;
        }
    }

    if (!empty($missing)) {
        json_error('Missing required fields: ' . implode(', ', $missing), 422, $missing);
    }

    return $values;
}

// ── Ticket Reference Generator ─────────────────────────────
// Uses ticket_reference_sequence + LAST_INSERT_ID for concurrency-safe monotonic refs.

function generate_ticket_reference(?PDO $pdo = null): string {
    $pdo  = $pdo ?? db();
    $year = (int) date('Y');

    $pdo->prepare('INSERT IGNORE INTO ticket_reference_sequence (year, last_no) VALUES (:year, 0)')
        ->execute([':year' => $year]);
    $pdo->prepare('
        UPDATE ticket_reference_sequence
        SET last_no = LAST_INSERT_ID(last_no + 1)
        WHERE year = :year
    ')->execute([':year' => $year]);

    $next = (int) $pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    if ($next < 1) {
        json_error('Could not allocate ticket reference.', 500);
    }

    return sprintf('TKT-%d-%06d', $year, $next);
}

// ── Pagination Helper ──────────────────────────────────────

function paginate(string $countSql, string $dataSql, array $params, int $page, int $perPage): array {
    $page    = max(1, $page);
    $perPage = min(100, max(1, $perPage));
    $offset  = ($page - 1) * $perPage;

    $stmt = db()->prepare($countSql);
    $stmt->execute($params);
    $total = (int) $stmt->fetchColumn();

    $stmt = db()->prepare($dataSql . " LIMIT $perPage OFFSET $offset");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    return [
        'items'        => $rows,
        'total'        => $total,
        'per_page'     => $perPage,
        'current_page' => $page,
        'last_page'    => (int) ceil($total / $perPage),
    ];
}

// ── Activity Log Writer ────────────────────────────────────

function log_activity(
    ?int   $userId,
    string $action,
    ?string $entityType = null,
    ?int   $entityId   = null,
    ?string $description = null,
    array  $metadata   = []
): void {
    try {
        log_activity_pdo(db(), $userId, $action, $entityType, $entityId, $description, $metadata);
    } catch (Throwable $e) {
        // Logging should never crash the main request
    }
}

/**
 * Activity log insert using an explicit PDO connection (e.g. inside a transaction).
 * Throws on failure so the caller can roll back.
 */
function log_activity_pdo(
    PDO    $pdo,
    ?int   $userId,
    string $action,
    ?string $entityType = null,
    ?int   $entityId   = null,
    ?string $description = null,
    array  $metadata   = []
): void {
    $stmt = $pdo->prepare('
        INSERT INTO activity_logs
            (user_id, action, entity_type, entity_id, description, metadata, ip_address, user_agent)
        VALUES
            (:uid, :action, :etype, :eid, :desc, :meta, :ip, :ua)
    ');
    $stmt->execute([
        ':uid'    => $userId,
        ':action' => $action,
        ':etype'  => $entityType,
        ':eid'    => $entityId,
        ':desc'   => $description,
        ':meta'   => !empty($metadata) ? json_encode($metadata, JSON_UNESCAPED_UNICODE) : null,
        ':ip'     => $_SERVER['REMOTE_ADDR'] ?? null,
        ':ua'     => $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);
}

// ── Notification Writer ────────────────────────────────────

function push_notification(
    int    $userId,
    string $type,
    string $title,
    string $body,
    ?int   $ticketId = null
): void {
    try {
        $stmt = db()->prepare("
            INSERT INTO notifications (user_id, ticket_id, type, title, body)
            VALUES (:uid, :tid, :type, :title, :body)
        ");
        $stmt->execute([
            ':uid'   => $userId,
            ':tid'   => $ticketId,
            ':type'  => $type,
            ':title' => $title,
            ':body'  => $body,
        ]);
    } catch (Throwable $e) {
        // Non-fatal
    }
}

// ── Validation Helpers ─────────────────────────────────────

function validate_email(string $email): bool {
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

function is_admin(): bool {
    return (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin');
}

function is_student(): bool {
    return (isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'student');
}

function current_user_id(): ?int {
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

// ── File Upload Helper ─────────────────────────────────────

define('UPLOAD_DIR', __DIR__ . '/../../backend/uploads/');
define('MAX_FILE_SIZE', 10 * 1024 * 1024); // 10 MB
define('ALLOWED_MIME_TYPES', [
    'application/pdf',
    'image/jpeg',
    'image/png',
    'image/gif',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'text/plain',
]);

/** Map detected MIME to a safe stored file extension (never trust client extension). */
function mime_to_safe_extension(string $mimeType): string {
    static $map = [
        'application/pdf' => 'pdf',
        'image/jpeg'        => 'jpg',
        'image/png'         => 'png',
        'image/gif'         => 'gif',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain'        => 'txt',
    ];
    return $map[$mimeType] ?? 'bin';
}

/** Dangerous / executable extensions (any segment of the filename). */
function attachment_deny_extensions(): array {
    return [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'phps',
        'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'sh', 'cgi', 'pl', 'htaccess', 'htpasswd',
        'jsp', 'asp', 'aspx', 'js', 'html', 'htm', 'svg',
    ];
}

/**
 * Validate an uploaded file for ticket attachments. Returns detected MIME or ends request with json_error.
 */
function validate_uploaded_file_security(array $file): string {
    if (!isset($file['error'], $file['tmp_name'], $file['name'], $file['size'])) {
        json_error('Invalid upload payload.', 422);
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        json_error('File upload error: ' . $file['error'], 422);
    }
    if ($file['size'] > MAX_FILE_SIZE) {
        json_error('File exceeds maximum size of 10 MB.', 422);
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        json_error('Invalid upload source.', 422);
    }

    $base = basename((string) $file['name']);
    if ($base === '' || str_contains($base, "\0")) {
        json_error('Invalid file name.', 422);
    }
    if ($base !== $file['name']) {
        json_error('Path segments in file name are not allowed.', 422);
    }

    $deny = attachment_deny_extensions();
    $parts = array_map('strtolower', explode('.', $base));
    foreach ($parts as $seg) {
        if ($seg !== '' && in_array($seg, $deny, true)) {
            json_error('This file type is not allowed for security reasons.', 422);
        }
    }

    $finfo    = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if ($mimeType === false || !in_array($mimeType, ALLOWED_MIME_TYPES, true)) {
        json_error('File type not allowed: ' . ($mimeType ?: 'unknown'), 422);
    }

    return $mimeType;
}

function store_uploaded_file(array $file, int $ticketId, int $uploadedBy, ?int $responseId = null, ?PDO $pdoConn = null): array {
    $mimeType = validate_uploaded_file_security($file);

    $safeExt    = mime_to_safe_extension($mimeType);
    $storedName = bin2hex(random_bytes(16)) . '.' . $safeExt;
    $destDir    = UPLOAD_DIR . date('Y/m/');

    if (!is_dir($destDir)) {
        mkdir($destDir, 0755, true);
    }

    $destPath = $destDir . $storedName;
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        json_error('Failed to save uploaded file.', 500);
    }

    $relativePath = 'uploads/' . date('Y/m/') . $storedName;

    $pdo  = $pdoConn ?? db();
    $stmt = $pdo->prepare('
        INSERT INTO ticket_files
            (ticket_id, response_id, uploaded_by, original_name, stored_name, file_path, mime_type, file_size)
        VALUES
            (:tid, :rid, :uid, :oname, :sname, :path, :mime, :size)
    ');
    $stmt->execute([
        ':tid'   => $ticketId,
        ':rid'   => $responseId,
        ':uid'   => $uploadedBy,
        ':oname' => basename((string) $file['name']),
        ':sname' => $storedName,
        ':path'  => $relativePath,
        ':mime'  => $mimeType,
        ':size'  => $file['size'],
    ]);

    return [
        'id'            => (int) $pdo->lastInsertId(),
        'original_name' => basename((string) $file['name']),
        'stored_name'   => $storedName,
        'file_path'     => $relativePath,
        'mime_type'     => $mimeType,
        'file_size'     => $file['size'],
    ];
}
