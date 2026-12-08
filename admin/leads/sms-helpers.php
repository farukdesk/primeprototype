<?php
/**
 * Lead Management – SMS helpers (FastSMS BD)
 *
 * No SMS credentials are stored by the leads module. The gateway is already
 * configured elsewhere (Admissions / Accounting / Student Portal settings),
 * so we re-use whichever of those has an API key + sender ID.
 */

require_once __DIR__ . '/helpers.php';

/** Hard cap on recipients per send, keeps the request inside PHP time limits. */
const LEADS_SMS_MAX_RECIPIENTS = 500;

/**
 * Resolve the SMS gateway credentials.
 * Prefers a module where SMS is switched on; falls back to any module that
 * has both an API key and a sender ID. Returns null when nothing is set up.
 *
 * @return array{api_key:string,sender_id:string,source:string}|null
 */
function leads_sms_credentials(): ?array
{
    static $resolved = false, $creds = null;
    if ($resolved) {
        return $creds;
    }
    $resolved = true;

    $sources = [
        ['admissions_settings',     'Admissions'],
        ['acc_settings',            'Accounting'],
        ['student_portal_settings', 'Student Portal'],
    ];

    $fallback = null;
    foreach ($sources as [$table, $label]) {
        try {
            $rows = db()->query(
                "SELECT setting_key, setting_value FROM `{$table}`
                  WHERE setting_key IN ('sms_enabled','sms_api_key','sms_sender_id')"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            continue; // table missing in this install
        }

        $key    = trim((string)($rows['sms_api_key']   ?? ''));
        $sender = trim((string)($rows['sms_sender_id'] ?? ''));
        if ($key === '' || $sender === '') {
            continue;
        }

        $c = ['api_key' => $key, 'sender_id' => $sender, 'source' => $label];
        if (($rows['sms_enabled'] ?? '0') === '1') {
            return $creds = $c;
        }
        $fallback ??= $c;
    }

    return $creds = $fallback;
}

/**
 * Normalise a Bangladeshi mobile number to 8801XXXXXXXXX.
 * Accepts 017…, +88017…, 88017…, 17…; if several numbers are stored in one
 * field (separated by , ; / |) the first valid one is used.
 * Returns null when no valid number is found.
 */
function leads_sms_normalize_msisdn(string $phone): ?string
{
    foreach (preg_split('/[,;\/|]+/', $phone) ?: [] as $token) {
        $d = preg_replace('/\D/', '', $token);
        if ($d === '' || $d === null) {
            continue;
        }
        if (str_starts_with($d, '00880')) {
            $d = substr($d, 2);
        }
        if (str_starts_with($d, '880')) {
            // already international
        } elseif (str_starts_with($d, '0')) {
            $d = '880' . substr($d, 1);
        } elseif (strlen($d) === 10 && $d[0] === '1') {
            $d = '880' . $d;
        }
        if (preg_match('/^8801[3-9]\d{8}$/', $d)) {
            return $d;
        }
    }
    return null;
}

/**
 * Replace {{placeholders}} in the message with the lead's data.
 * Supported: {{name}} {{first_name}} {{last_name}} {{lead_number}} {{program}} {{department}}
 */
function leads_sms_render(string $template, array $lead): string
{
    $first = trim((string)($lead['first_name'] ?? ''));
    $last  = trim((string)($lead['last_name']  ?? ''));
    $vars  = [
        '{{name}}'        => trim($first . ' ' . $last),
        '{{first_name}}'  => $first,
        '{{last_name}}'   => $last,
        '{{lead_number}}' => (string)($lead['lead_number'] ?? ''),
        '{{program}}'     => (string)($lead['program_name'] ?? ''),
        '{{department}}'  => (string)($lead['dept_name'] ?? ''),
    ];
    return trim(strtr($template, $vars));
}

/**
 * Send one SMS through FastSMS BD.
 *
 * @return array{0:bool,1:string} [success, gateway response / error detail]
 */
function leads_sms_send(array $creds, string $msisdn, string $message): array
{
    $url = 'https://smsapi.fastsmsbd.com/smsapiv3?' . http_build_query([
        'apikey'  => $creds['api_key'],
        'sender'  => $creds['sender_id'],
        'msisdn'  => $msisdn,
        'smstext' => $message,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp  = curl_exec($ch);
    $errno = curl_errno($ch);
    $err   = curl_error($ch);
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || $resp === false) {
        return [false, 'Connection error: ' . $err];
    }
    if ($code < 200 || $code >= 300) {
        return [false, 'Gateway returned HTTP ' . $code];
    }
    return [true, mb_substr(trim((string)$resp), 0, 200)];
}

// ── Saved message templates ──────────────────────────────────────────────────────────────────

/**
 * Create the template table on first use (idempotent).
 * Returns false if the table could not be created (e.g. no CREATE privilege).
 */
function leads_sms_ensure_templates_table(): bool
{
    static $ok = null;
    if ($ok !== null) {
        return $ok;
    }
    try {
        db()->exec(
            'CREATE TABLE IF NOT EXISTS lead_sms_templates (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                title      VARCHAR(100) NOT NULL,
                body       TEXT NOT NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return $ok = true;
    } catch (Throwable $e) {
        return $ok = false;
    }
}

/**
 * All saved templates, A–Z by title.
 *
 * @return array<int,array{id:int,title:string,body:string,created_by:?int}>
 */
function leads_sms_templates_all(): array
{
    if (!leads_sms_ensure_templates_table()) {
        return [];
    }
    try {
        $rows = db()->query(
            'SELECT id, title, body, created_by FROM lead_sms_templates ORDER BY title ASC, id ASC'
        )->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
    return array_map(static fn(array $r): array => [
        'id'         => (int)$r['id'],
        'title'      => (string)$r['title'],
        'body'       => (string)$r['body'],
        'created_by' => $r['created_by'] !== null ? (int)$r['created_by'] : null,
    ], $rows);
}

/**
 * Build WHERE conditions for the leads list from a filter array
 * (same keys and rules as admin/leads/index.php).
 *
 * @return array{0:string[],1:array} [conditions, params]
 */
function leads_sms_build_filter(array $q): array
{
    $get = static fn(string $k): string => isset($q[$k]) && is_scalar($q[$k]) ? trim((string)$q[$k]) : '';

    $where  = [];
    $params = [];

    $search = $get('search');
    if ($search !== '') {
        $like    = '%' . $search . '%';
        $where[] = '(l.lead_number LIKE ? OR l.first_name LIKE ? OR l.last_name LIKE ? OR l.email LIKE ? OR l.phone LIKE ? OR l.current_city LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like, $like);
    }

    $status = $get('status');
    if (array_key_exists($status, leads_all_statuses())) {
        $where[]  = 'l.status = ?';
        $params[] = $status;
    }

    $source = $get('source');
    if (in_array($source, ['online', 'campus_visit', 'agent', 'f2f_marketing', 'facebook', 'admission_fair'], true)) {
        $where[]  = 'l.source = ?';
        $params[] = $source;
    }

    $dept = (int)$get('dept');
    if ($dept > 0) {
        $where[]  = 'l.dept_id = ?';
        $params[] = $dept;
    }

    $sem = $get('semester');
    if ($sem !== '') {
        $where[]  = 'l.preferred_semester = ?';
        $params[] = $sem;
    }

    $degree = $get('degree');
    if (in_array($degree, ['bachelor', 'master'], true)) {
        $where[]  = 'l.degree_type = ?';
        $params[] = $degree;
    }

    $uid = (int)$get('user_id');
    if ($uid > 0) {
        $where[]  = 'EXISTS (SELECT 1 FROM lead_assignments la WHERE la.lead_id = l.id AND la.user_id = ?)';
        $params[] = $uid;
    }

    $followup = $get('followup');
    if ($followup === 'today') {
        $where[] = 'l.next_followup_date = CURDATE()';
    } elseif ($followup === 'overdue') {
        $where[] = "(l.next_followup_date < CURDATE() AND l.status NOT IN ('converted','not_interested'))";
    }

    $date_col = $get('date_field') === 'updated' ? 'l.updated_at' : 'l.created_at';
    $from     = $get('date_from');
    $to       = $get('date_to');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = '';
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    if ($from !== '') {
        $where[]  = 'DATE(' . $date_col . ') >= ?';
        $params[] = $from;
    }
    if ($to !== '') {
        $where[]  = 'DATE(' . $date_col . ') <= ?';
        $params[] = $to;
    }

    return [$where, $params];
}
