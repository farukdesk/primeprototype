<?php
/**
 * Send SMS to one lead, a set of selected leads, or every lead matching the
 * current list filters. POST only (CSRF protected). Staff with edit access only.
 */
require_once __DIR__ . '/../includes/auth.php';
require_access('leads');
require_once __DIR__ . '/sms-helpers.php';

$user = auth_user();
$back = APP_URL . '/leads/index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($back);
}
csrf_check();

// Rebuild the list filters so we can send the user back to the same view.
parse_str((string)($_POST['filter_qs'] ?? ''), $fq);
$fq = is_array($fq) ? $fq : [];
$back_qs = http_build_query(array_filter(
    array_map(static fn($v) => is_scalar($v) ? (string)$v : '', $fq),
    static fn($v) => $v !== ''
));
$back_url = $back . ($back_qs !== '' ? '?' . $back_qs : '');

if (!leads_is_staff()) {
    flash_set('error', 'You do not have permission to send SMS to leads.');
    redirect($back_url);
}

$creds = leads_sms_credentials();
if (!$creds) {
    flash_set('error', 'SMS gateway is not configured. Add the FastSMS BD API key and sender ID in the Admissions or Accounting settings first.');
    redirect($back_url);
}

$template = trim((string)($_POST['message'] ?? ''));
if ($template === '') {
    flash_set('error', 'Please type a message.');
    redirect($back_url);
}
if (mb_strlen($template) > 640) {
    flash_set('error', 'Message is too long (max 640 characters).');
    redirect($back_url);
}

$mode        = ($_POST['mode'] ?? 'selected') === 'filtered' ? 'filtered' : 'selected';
$skip_closed = !empty($_POST['skip_closed']);

$conds  = [];
$params = [];

if ($mode === 'filtered') {
    [$conds, $params] = leads_sms_build_filter($fq);
} else {
    $ids = array_values(array_unique(array_filter(
        array_map('intval', (array)($_POST['ids'] ?? [])),
        static fn($v) => $v > 0
    )));
    if (!$ids) {
        flash_set('error', 'No leads selected.');
        redirect($back_url);
    }
    if (count($ids) > LEADS_SMS_MAX_RECIPIENTS) {
        flash_set('error', 'Too many leads selected (max ' . LEADS_SMS_MAX_RECIPIENTS . ' per send).');
        redirect($back_url);
    }
    $conds[] = 'l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    array_push($params, ...$ids);
}

if ($skip_closed) {
    $conds[] = "l.status NOT IN ('not_interested','converted')";
}

$sql = 'SELECT l.id, l.first_name, l.last_name, l.phone, l.lead_number,
               d.name AS dept_name, p.program_name
        FROM leads l
        LEFT JOIN dept_departments d       ON d.id = l.dept_id
        LEFT JOIN dept_academic_programs p ON p.id = l.program_id'
     . ($conds ? ' WHERE ' . implode(' AND ', $conds) : '')
     . ' ORDER BY l.id ASC LIMIT ' . (LEADS_SMS_MAX_RECIPIENTS + 1);

$stmt = db()->prepare($sql);
$stmt->execute($params);
$leads = $stmt->fetchAll();

if (!$leads) {
    flash_set('warning', 'No leads matched, nothing was sent.');
    redirect($back_url);
}
if (count($leads) > LEADS_SMS_MAX_RECIPIENTS) {
    flash_set('error', 'Too many recipients (more than ' . LEADS_SMS_MAX_RECIPIENTS . '). Narrow the filters and send in batches.');
    redirect($back_url);
}

set_time_limit(600);
ignore_user_abort(true);

$sent = $failed = $invalid = $duplicate = 0;
$first_error = '';
$seen = [];

foreach ($leads as $lead) {
    $lead_id = (int)$lead['id'];
    $msisdn  = leads_sms_normalize_msisdn((string)($lead['phone'] ?? ''));

    if ($msisdn === null) {
        $invalid++;
        continue;
    }
    if (isset($seen[$msisdn])) {   // same number on several leads: send once
        $duplicate++;
        continue;
    }
    $seen[$msisdn] = true;

    $message = leads_sms_render($template, $lead);
    if ($message === '') {
        $invalid++;
        continue;
    }

    [$ok, $detail] = leads_sms_send($creds, $msisdn, $message);

    try {
        leads_log(
            $lead_id,
            $ok ? 'sms_sent' : 'sms_failed',
            'sms',
            null,
            $message,
            ($ok ? 'SMS sent to ' : 'SMS failed to ') . $msisdn
                . ($ok ? '' : ' (' . $detail . ')')
                . ' by ' . ($user['full_name'] ?? 'staff')
        );
    } catch (Throwable $e) {
        // never let a logging problem stop the batch
    }

    if ($ok) {
        $sent++;
    } else {
        $failed++;
        if ($first_error === '') {
            $first_error = $detail;
        }
    }
}

$parts = ["<strong>{$sent}</strong> SMS sent"];
if ($failed)    $parts[] = "{$failed} failed" . ($first_error !== '' ? ' (' . h($first_error) . ')' : '');
if ($invalid)   $parts[] = "{$invalid} skipped (missing/invalid number)";
if ($duplicate) $parts[] = "{$duplicate} skipped (duplicate number)";

flash_set($sent > 0 && $failed === 0 ? 'success' : ($sent > 0 ? 'warning' : 'error'), implode(', ', $parts) . '.');
redirect($back_url);
