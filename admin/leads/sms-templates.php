<?php
/**
 * Manage saved SMS templates (JSON/AJAX). POST only, CSRF protected.
 *
 *   action=save    [id] title body   → create (no id) or update (id)
 *   action=delete  id                → delete
 *
 * Every response: {ok:bool, error?:string, id?:int, templates:[...]}
 * Templates are shared by all lead staff.
 */
require_once __DIR__ . '/../includes/auth.php';
require_access('leads');
require_once __DIR__ . '/sms-helpers.php';

header('Content-Type: application/json; charset=utf-8');

function leads_sms_tpl_reply(array $data, int $code = 200): never
{
    http_response_code($code);
    $data['templates'] = leads_sms_templates_all();
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    leads_sms_tpl_reply(['ok' => false, 'error' => 'POST required.'], 405);
}
if (!csrf_verify()) {
    leads_sms_tpl_reply(['ok' => false, 'error' => 'Session expired. Reload the page and try again.'], 403);
}
if (!leads_is_staff()) {
    leads_sms_tpl_reply(['ok' => false, 'error' => 'You do not have permission to manage SMS templates.'], 403);
}
if (!leads_sms_ensure_templates_table()) {
    leads_sms_tpl_reply(['ok' => false, 'error' => 'Could not create the templates table. Check database permissions.'], 500);
}

$user   = auth_user();
$action = (string)($_POST['action'] ?? '');
$id     = (int)($_POST['id'] ?? 0);

if ($action === 'save') {
    $title = trim((string)($_POST['title'] ?? ''));
    $body  = trim((string)($_POST['body']  ?? ''));

    if ($title === '') {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Template name is required.'], 422);
    }
    if (mb_strlen($title) > 100) {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Template name is too long (max 100 characters).'], 422);
    }
    if ($body === '') {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Message is empty, nothing to save.'], 422);
    }
    if (mb_strlen($body) > 640) {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Message is too long (max 640 characters).'], 422);
    }

    if ($id > 0) {
        $chk = db()->prepare('SELECT id FROM lead_sms_templates WHERE id = ?');
        $chk->execute([$id]);
        if (!$chk->fetchColumn()) {
            leads_sms_tpl_reply(['ok' => false, 'error' => 'Template not found.'], 404);
        }
        db()->prepare('UPDATE lead_sms_templates SET title = ?, body = ? WHERE id = ?')
            ->execute([$title, $body, $id]);
    } else {
        db()->prepare('INSERT INTO lead_sms_templates (title, body, created_by) VALUES (?,?,?)')
            ->execute([$title, $body, $user ? (int)$user['id'] : null]);
        $id = (int)db()->lastInsertId();
    }
    leads_sms_tpl_reply(['ok' => true, 'id' => $id]);
}

if ($action === 'delete') {
    $stmt = db()->prepare('SELECT created_by FROM lead_sms_templates WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Template not found.'], 404);
    }
    $is_owner = $user && $row['created_by'] !== null && (int)$row['created_by'] === (int)$user['id'];
    if (!leads_can_delete() && !$is_owner) {
        leads_sms_tpl_reply(['ok' => false, 'error' => 'Only the creator or someone with delete permission can remove this template.'], 403);
    }
    db()->prepare('DELETE FROM lead_sms_templates WHERE id = ?')->execute([$id]);
    leads_sms_tpl_reply(['ok' => true]);
}

leads_sms_tpl_reply(['ok' => false, 'error' => 'Unknown action.'], 400);
