<?php
/**
 * GET  /backend/admin/categories.php              — List all categories + subcategories
 * POST /backend/admin/categories.php              — Create category
 * POST /backend/admin/categories.php?action=sub  — Create subcategory
 * POST /backend/admin/categories.php?action=toggle&id=X — Toggle active
 */
require_once __DIR__ . '/../config/auth.php';
$user   = require_auth();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? null;

// ── GET: list (any user — needed for ticket forms) ────────
if ($method === 'GET') {
    $type = $_GET['type'] ?? null;         // 'request' | 'complaint'
    $where  = ['c.is_active = 1'];
    $params = [];
    if ($type) { $where[] = 'c.type = :type'; $params[':type'] = $type; }

    $wStr = 'WHERE ' . implode(' AND ', $where);
    $stmt = db()->prepare("
        SELECT c.id, c.type, c.name, c.description, c.icon, c.sort_order
        FROM   categories c $wStr ORDER BY c.sort_order ASC, c.name ASC
    ");
    $stmt->execute($params);
    $categories = $stmt->fetchAll();

    // Attach subcategories
    foreach ($categories as &$cat) {
        $s = db()->prepare("
            SELECT id, name, description, sort_order
            FROM   subcategories WHERE category_id=:cid AND is_active=1 ORDER BY sort_order ASC
        ");
        $s->execute([':cid' => $cat['id']]);
        $cat['subcategories'] = $s->fetchAll();
    }
    json_success($categories);
}

// ── Admin-only operations below ───────────────────────────
require_auth('admin');

// ── POST: create category ─────────────────────────────────
if ($method === 'POST' && !$action) {
    $body = require_input(['type','name']);
    if (!in_array($body['type'], ['request','complaint'])) json_error('Invalid type.', 422);

    db()->prepare("
        INSERT INTO categories (type, name, description, icon, sort_order)
        VALUES (:type, :name, :desc, :icon, :sort)
    ")->execute([
        ':type' => $body['type'], ':name' => $body['name'],
        ':desc' => $body['description'] ?? null, ':icon' => $body['icon'] ?? null,
        ':sort' => (int)($body['sort_order'] ?? 0),
    ]);
    json_success(['id' => (int)db()->lastInsertId()], 'Category created.', 201);
}

// ── POST ?action=sub: create subcategory ──────────────────
if ($method === 'POST' && $action === 'sub') {
    $body = require_input(['category_id','name']);
    db()->prepare("
        INSERT INTO subcategories (category_id, name, description, sort_order)
        VALUES (:cid, :name, :desc, :sort)
    ")->execute([
        ':cid'  => (int)$body['category_id'], ':name' => $body['name'],
        ':desc' => $body['description'] ?? null, ':sort' => (int)($body['sort_order'] ?? 0),
    ]);
    json_success(['id' => (int)db()->lastInsertId()], 'Subcategory created.', 201);
}

// ── POST ?action=toggle: toggle active ────────────────────
if ($method === 'POST' && $action === 'toggle') {
    $body   = require_input(['id','target']);  // target: category | subcategory
    $id     = (int)$body['id'];
    $target = $body['target'];

    if ($target === 'category') {
        $row = db()->prepare("SELECT id, is_active FROM categories WHERE id=:id");
        $row->execute([':id' => $id]); $row = $row->fetch();
        if (!$row) json_error('Category not found.', 404);
        db()->prepare("UPDATE categories SET is_active=:s WHERE id=:id")
            ->execute([':s' => $row['is_active'] ? 0 : 1, ':id' => $id]);
    } elseif ($target === 'subcategory') {
        $row = db()->prepare("SELECT id, is_active FROM subcategories WHERE id=:id");
        $row->execute([':id' => $id]); $row = $row->fetch();
        if (!$row) json_error('Subcategory not found.', 404);
        db()->prepare("UPDATE subcategories SET is_active=:s WHERE id=:id")
            ->execute([':s' => $row['is_active'] ? 0 : 1, ':id' => $id]);
    } else {
        json_error('Invalid target.', 422);
    }
    json_success(null, 'Toggled successfully.');
}

json_error('Bad request.', 400);
