<?php
// ============================================================
// Retest reminders  ->  /api/reminders.php?action=...
//
// Customers whose test and tag is coming due get a reminder email - but only
// when Ben sends it. Every morning a cron job emails Ben a list of the sites
// reaching REMINDER_DAYS_BEFORE days (or overdue) that haven't had a
// reminder; he opens the app's Reminders panel, checks, and taps Send.
//
//   due          GET   [days]           admin / token  -> sites due within N days or overdue
//   preview      GET   jobId            admin / token  -> {to, subject, html}
//   send         POST  jobIds[], force, to{jobId: email}  -> result per job (one email per site)
//   optouts      GET                    admin / token  -> unsubscribed addresses
//   optin        POST  email            admin / token  -> undo an unsubscribe (customer asked)
//   unsubscribe  GET/POST  t            public         -> confirm page, then opt out
//
//   php reminders.php digest            (cron)  -> emails ADMIN_EMAIL the new ones
//
// "Due" means: the LATEST job for each client + site (so a site retested
// since doesn't count), with a next test date in the window. A reminder is
// recorded per job + due date, so each due date gets at most one reminder
// unless Ben deliberately sends again.
//
// Tables (created on first use): tt_reminders, tt_reminder_optout.
// ============================================================

declare(strict_types=1);

// Cron: `php reminders.php digest` - set the action before _lib.php reads it.
$ZS_CLI = PHP_SAPI === 'cli';
if ($ZS_CLI) {
    $_GET['action'] = $argv[1] ?? '';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_mail.php';

if (!$ZS_CLI) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
    header('Access-Control-Max-Age: 86400');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
}

const REMINDER_DAYS_BEFORE = 7;                 // Ben's choice: a week before
const REMINDER_OVERDUE_DAYS = 120;              // stop listing sites this long overdue
const REMINDER_PHONE = '0411 866 761';
const REMINDER_MAX_PER_SEND = 50;

function rem_site_url(): string {
    return rtrim(defined('SITE_URL') ? SITE_URL : 'https://zoltanstudios.au', '/');
}

// ---------------------------------------------------------------- auth
/** A signed-in admin, or a test-and-tag API token. CSRF applies to session writes. */
function rem_require_auth(bool $isWrite): void
{
    $u = current_user();
    if ($u) {
        if ((int)($u['is_admin'] ?? 0) !== 1) json_error(403, 'Administrator access required.');
        if ($isWrite) require_csrf();
        return;
    }
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($h === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) if (strcasecmp($k, 'Authorization') === 0) { $h = (string)$v; break; }
    }
    if (preg_match('/Bearer\s+(\S+)/i', (string)$h, $m)) {
        $s = db()->prepare('SELECT id FROM api_tokens WHERE token_hash = ? AND scope = ?');
        $s->execute([hash('sha256', $m[1]), 'testtag_push']);
        $tok = $s->fetch();
        if ($tok) {
            db()->prepare('UPDATE api_tokens SET last_used = ? WHERE id = ?')->execute([now(), $tok['id']]);
            return;
        }
        json_error(401, 'Invalid API token.');
    }
    json_error(401, 'Please sign in to the admin panel, or configure a valid API token.');
}

function rem_ensure_schema(): void
{
    static $done = false;
    if ($done) return;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_reminders (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        job_id VARCHAR(64) NOT NULL,
        due_date VARCHAR(10) NOT NULL DEFAULT '',
        kind VARCHAR(10) NOT NULL DEFAULT 'customer',
        email VARCHAR(255) NOT NULL DEFAULT '',
        status VARCHAR(10) NOT NULL DEFAULT 'sent',
        error VARCHAR(255) NOT NULL DEFAULT '',
        unsub_token VARCHAR(64) NOT NULL DEFAULT '',
        created_at VARCHAR(40) NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_reminder_optout (
        email VARCHAR(255) NOT NULL PRIMARY KEY,
        source VARCHAR(20) NOT NULL DEFAULT 'link',
        created_at VARCHAR(40) NOT NULL DEFAULT '')");
    $done = true;
}

// ---------------------------------------------------------------- data
function rem_today(): string
{
    // Melbourne's date, whatever the server's clock zone is.
    return (new DateTime('now', new DateTimeZone('Australia/Melbourne')))->format('Y-m-d');
}

function rem_days_between(string $from, string $to): int
{
    $a = DateTime::createFromFormat('!Y-m-d', $from);
    $b = DateTime::createFromFormat('!Y-m-d', $to);
    if (!$a || !$b) return 0;
    return (int)round(($b->getTimestamp() - $a->getTimestamp()) / 86400);
}

// Stored times are UTC ("Y-m-d H:i:s"); show Melbourne's date.
function rem_local_date(string $utc): string
{
    try {
        $d = new DateTime($utc, new DateTimeZone('UTC'));
        $d->setTimezone(new DateTimeZone('Australia/Melbourne'));
        return $d->format('j M Y');
    } catch (Exception $e) {
        return substr($utc, 0, 10);
    }
}

function rem_nice_date(string $ymd): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $ymd);
    return $d ? $d->format('j M Y') : $ymd;
}

function rem_optouts(): array
{
    $out = [];
    foreach (db()->query('SELECT email FROM tt_reminder_optout')->fetchAll() as $r) $out[strtolower($r['email'])] = true;
    return $out;
}

/**
 * Every client + site's latest job, with its next test date in the window
 * [today - REMINDER_OVERDUE_DAYS, today + $days]. $onlyJob limits it to one job.
 */
function rem_due_rows(int $days, ?string $onlyJob = null): array
{
    rem_ensure_schema();
    $pdo = db();
    $jobs = $pdo->query("SELECT id, cert_number, client_id, client_name, client_company, client_email, client_phone,
                                site_address, test_date, next_test_date, retest_months, job_type
                           FROM tt_jobs
                          WHERE next_test_date IS NOT NULL AND next_test_date <> ''")->fetchAll();

    // Latest job per client + site.
    $latest = [];
    foreach ($jobs as $j) {
        $who = trim((string)$j['client_id']) !== '' ? 'id:' . $j['client_id'] : 'name:' . strtolower(trim((string)$j['client_name']));
        $key = $who . '|' . strtolower(preg_replace('/\s+/', ' ', trim((string)$j['site_address'])));
        if (!isset($latest[$key]) || strcmp((string)$j['test_date'], (string)$latest[$key]['test_date']) > 0) $latest[$key] = $j;
    }

    $today = rem_today();
    $optouts = rem_optouts();
    $userEmail = $pdo->prepare('SELECT email, first_name FROM users WHERE id = ?');
    $countItems = $pdo->prepare('SELECT COUNT(*) AS n FROM tt_items WHERE job_id = ?');
    $sent = $pdo->prepare("SELECT kind, status, created_at, email FROM tt_reminders WHERE job_id = ? AND due_date = ? ORDER BY created_at");

    $rows = [];
    foreach ($latest as $j) {
        if ($onlyJob !== null && $j['id'] !== $onlyJob) continue;
        $due = (string)$j['next_test_date'];
        $daysUntil = rem_days_between($today, $due);
        if ($onlyJob === null && ($daysUntil > $days || $daysUntil < -REMINDER_OVERDUE_DAYS)) continue;

        $email = strtolower(trim((string)$j['client_email']));
        $firstName = '';
        if (trim((string)$j['client_id']) !== '') {
            $userEmail->execute([$j['client_id']]);
            if ($u = $userEmail->fetch()) {
                if ($email === '') $email = strtolower(trim((string)$u['email']));
                $firstName = trim((string)$u['first_name']);
            }
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';

        $countItems->execute([$j['id']]);
        $items = (int)($countItems->fetch()['n'] ?? 0);

        $sent->execute([$j['id'], $due]);
        $reminded = null; $failed = null; $digested = false;
        foreach ($sent->fetchAll() as $s) {
            if ($s['kind'] === 'digest') { $digested = true; continue; }
            if ($s['status'] === 'sent') $reminded = $s['created_at'];
            else $failed = $s['created_at'];
        }

        $rows[] = [
            'jobId' => $j['id'],
            'certNumber' => (string)$j['cert_number'],
            'clientName' => (string)$j['client_name'],
            'clientCompany' => (string)$j['client_company'],
            'firstName' => $firstName,
            'email' => $email,
            'phone' => (string)$j['client_phone'],
            'siteAddress' => (string)$j['site_address'],
            'testDate' => (string)$j['test_date'],
            'nextTestDate' => $due,
            'daysUntil' => $daysUntil,
            'retestMonths' => (int)$j['retest_months'],
            'jobType' => (string)($j['job_type'] ?? 'test_tag') ?: 'test_tag',
            'itemCount' => $items,
            'remindedAt' => $reminded,
            'failedAt' => $failed,
            'digested' => $digested,
            'optedOut' => $email !== '' && isset($optouts[$email]),
        ];
    }
    usort($rows, function ($a, $b) { return $a['daysUntil'] <=> $b['daysUntil'] ?: strcmp($a['clientName'], $b['clientName']); });
    return $rows;
}

// ---------------------------------------------------------------- email
function rem_email(array $r, string $unsubUrl): array
{
    $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
    // Portal first name, else the first word of the client's name ("Sam Lee" -> "Sam").
    $first = trim((string)strtok(trim($r['clientName']), ' '));
    $name = $r['firstName'] !== '' ? $r['firstName'] : ($first !== '' ? $first : 'there');
    $due = rem_nice_date($r['nextTestDate']);
    $overdue = $r['daysUntil'] < 0;
    $isGen = $r['jobType'] === 'generator_inspection';
    $what = $isGen ? 'generator inspection' : 'test and tag';

    $subject = $overdue
        ? "Your $what was due on $due - ZoltanStudios"
        : "Your $what is due on $due - ZoltanStudios";

    $where = $r['siteAddress'] !== '' ? ' at <strong>' . $h($r['siteAddress']) . '</strong>' : '';
    $body = '<p>Hi ' . $h($name) . ',</p>'
        . '<p>' . ($isGen ? 'The generator we inspected' : 'The electrical equipment we tested and tagged') . $where
        . ' on ' . $h(rem_nice_date($r['testDate'])) . ' '
        . ($overdue ? 'was due for its next ' . ($isGen ? 'inspection' : 'test') . ' on <strong>' . $h($due) . '</strong>.'
                    : 'is due for its next ' . ($isGen ? 'inspection' : 'test') . ' by <strong>' . $h($due) . '</strong>.')
        . '</p><ul style="line-height:1.7">'
        . ($r['certNumber'] !== '' ? '<li><strong>Last certificate:</strong> ' . $h($r['certNumber']) . '</li>' : '')
        . (!$isGen && $r['itemCount'] > 0 ? '<li><strong>Items tested last time:</strong> ' . (int)$r['itemCount'] . '</li>' : '')
        . ($r['retestMonths'] > 0 ? '<li><strong>Retest interval:</strong> every ' . (int)$r['retestMonths'] . ' months</li>' : '')
        . '</ul>'
        . '<p>To book a time, reply to this email or call ' . $h(REMINDER_PHONE) . '.</p>'
        . '<p style="font-size:12px;color:#6B7794;margin-top:22px">You\'re getting this because ZoltanStudios tests and tags equipment for you. '
        . '<a href="' . $h($unsubUrl) . '" style="color:#6B7794">Stop retest reminders</a>.</p>';

    $html = email_template($overdue ? 'Your ' . $what . ' is overdue' : 'Your ' . $what . ' is due soon', $body,
        'Book your retest', rem_site_url() . '/test-and-tag.html');
    return ['subject' => $subject, 'html' => $html];
}

function rem_record(string $jobId, string $due, string $kind, string $email, string $status, string $error, string $unsub): void
{
    db()->prepare('INSERT INTO tt_reminders (id, job_id, due_date, kind, email, status, error, unsub_token, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([new_id(), $jobId, $due, $kind, $email, $status, substr($error, 0, 255), $unsub, now()]);
}

// ---------------------------------------------------------------- unsubscribe page
function rem_page(string $title, string $html): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . htmlspecialchars($title, ENT_QUOTES) . ' - ZoltanStudios</title></head>'
        . '<body style="margin:0;padding:24px;background:#F8F9FB;font-family:Segoe UI,Helvetica,Arial,sans-serif;color:#1A2B47">'
        . '<div style="max-width:480px;margin:40px auto;background:#fff;border:1px solid #DDE3ED;border-radius:12px;padding:28px">'
        . '<h1 style="font-size:20px;margin:0 0 12px">' . htmlspecialchars($title, ENT_QUOTES) . '</h1>' . $html
        . '</div></body></html>';
    exit;
}

// ---------------------------------------------------------------- routes
switch (action()) {

    case 'due': {
        rem_require_auth(false);
        $days = max(0, min(365, (int)field('days', 30)));
        json_ok(['today' => rem_today(), 'daysBefore' => REMINDER_DAYS_BEFORE, 'rows' => rem_due_rows($days)]);
        break;
    }

    case 'preview': {
        rem_require_auth(false);
        $rows = rem_due_rows(0, trim((string)field('jobId', '')));
        if (!$rows) json_error(404, 'Job not found.');
        $r = $rows[0];
        $mail = rem_email($r, rem_site_url() . '/api/reminders.php?action=unsubscribe&t=preview');
        json_ok(['to' => $r['email'], 'subject' => $mail['subject'], 'html' => $mail['html']]);
        break;
    }

    case 'send': {
        rem_require_auth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        $ids = input()['jobIds'] ?? [];
        if (!is_array($ids) || !$ids) json_error(400, 'Pick at least one customer.');
        if (count($ids) > REMINDER_MAX_PER_SEND) json_error(400, 'Send at most ' . REMINDER_MAX_PER_SEND . ' at a time.');
        $force = !empty(input()['force']);
        // Addresses typed in the app for customers with no email on file: {jobId: email}
        $toOverride = input()['to'] ?? [];
        if (!is_array($toOverride)) $toOverride = [];
        $optouts = rem_optouts();
        $results = [];
        foreach ($ids as $id) {
            $id = trim((string)$id);
            $rows = rem_due_rows(0, $id);
            if (!$rows) { $results[] = ['jobId' => $id, 'status' => 'skipped', 'reason' => 'Job not found']; continue; }
            $r = $rows[0];
            $typed = strtolower(trim((string)($toOverride[$id] ?? '')));
            if ($typed !== '') {
                if (!filter_var($typed, FILTER_VALIDATE_EMAIL)) { $results[] = ['jobId' => $id, 'clientName' => $r['clientName'], 'status' => 'skipped', 'reason' => "$typed isn't a valid email address"]; continue; }
                $r['email'] = $typed;
                $r['optedOut'] = isset($optouts[$typed]);
            }
            $base = ['jobId' => $id, 'clientName' => $r['clientName'], 'to' => $r['email']];
            if ($r['email'] === '') { $results[] = $base + ['status' => 'skipped', 'reason' => 'No email address']; continue; }
            if ($r['optedOut']) { $results[] = $base + ['status' => 'skipped', 'reason' => 'Unsubscribed from reminders']; continue; }
            if ($r['remindedAt'] && !$force) { $results[] = $base + ['status' => 'skipped', 'reason' => 'Already reminded ' . rem_local_date((string)$r['remindedAt'])]; continue; }
            $token = bin2hex(random_bytes(16));
            $mail = rem_email($r, rem_site_url() . '/api/reminders.php?action=unsubscribe&t=' . $token);
            $ok = send_mail($r['email'], $mail['subject'], $mail['html']);
            rem_record($id, $r['nextTestDate'], 'customer', $r['email'], $ok ? 'sent' : 'failed', $ok ? '' : 'mail server refused', $token);
            $results[] = $base + ($ok ? ['status' => 'sent'] : ['status' => 'failed', 'reason' => 'The mail server refused it - check mail settings in cPanel']);
        }
        json_ok(['results' => $results]);
        break;
    }

    case 'optouts': {
        rem_require_auth(false);
        rem_ensure_schema();
        json_ok(db()->query('SELECT email, source, created_at AS createdAt FROM tt_reminder_optout ORDER BY created_at DESC')->fetchAll());
        break;
    }

    case 'optin': {
        rem_require_auth(true);
        rem_ensure_schema();
        $email = strtolower(trim((string)field('email', '')));
        db()->prepare('DELETE FROM tt_reminder_optout WHERE email = ?')->execute([$email]);
        json_ok(['email' => $email]);
        break;
    }

    // Public. GET shows a button; only the POST opts out, so email link
    // scanners that "click" every link can't unsubscribe anyone.
    case 'unsubscribe': {
        rem_ensure_schema();
        throttle('reminder_unsub', 30, 600);
        $t = trim((string)field('t', ''));
        $s = db()->prepare("SELECT email FROM tt_reminders WHERE unsub_token = ? AND unsub_token <> '' AND kind = 'customer'");
        $s->execute([$t]);
        $row = $t !== '' && preg_match('/^[a-f0-9]{32}$/', $t) ? $s->fetch() : false;
        if (!$row) rem_page('Link not recognised', '<p>This link isn\'t valid. To stop reminders, just reply to the email and ask.</p>');
        $email = strtolower((string)$row['email']);
        $shown = htmlspecialchars($email, ENT_QUOTES);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $ins = db()->prepare('SELECT email FROM tt_reminder_optout WHERE email = ?');
            $ins->execute([$email]);
            if (!$ins->fetch()) {
                db()->prepare('INSERT INTO tt_reminder_optout (email, source, created_at) VALUES (?, ?, ?)')->execute([$email, 'link', now()]);
            }
            rem_page('You\'re unsubscribed', '<p>We won\'t send retest reminders to <strong>' . $shown . '</strong> any more.</p>'
                . '<p>Changed your mind? Just reply to any of our emails.</p>');
        }
        rem_page('Stop retest reminders?', '<p>Stop sending test and tag retest reminders to <strong>' . $shown . '</strong>?</p>'
            . '<form method="post"><input type="hidden" name="t" value="' . htmlspecialchars($t, ENT_QUOTES) . '">'
            . '<button type="submit" style="background:#1A2B47;color:#fff;border:0;border-radius:8px;padding:12px 22px;font-weight:700;font-size:15px;cursor:pointer">Yes, stop reminders</button></form>');
        break;
    }

    // Cron, or Ben from the app: tell Ben who's reached the reminder point.
    case 'digest': {
        if (!$ZS_CLI) rem_require_auth(true);
        $rows = array_values(array_filter(rem_due_rows(REMINDER_DAYS_BEFORE), function ($r) {
            return !$r['remindedAt'] && !$r['digested'] && !$r['optedOut'];
        }));
        if (!$rows) {
            if ($ZS_CLI) exit(0);
            json_ok(['sent' => false, 'count' => 0]);
        }
        $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
        $list = '<ul style="line-height:1.7;padding-left:18px">';
        foreach ($rows as $r) {
            $when = $r['daysUntil'] < 0 ? 'overdue ' . (-$r['daysUntil']) . ' days' : ($r['daysUntil'] === 0 ? 'due today' : 'due in ' . $r['daysUntil'] . ' days');
            $list .= '<li><strong>' . $h($r['clientCompany'] ?: $r['clientName']) . '</strong>'
                . ($r['siteAddress'] !== '' ? ' - ' . $h($r['siteAddress']) : '') . ' - ' . $h($when)
                . ($r['email'] === '' ? ' <span style="color:#b45309">(no email - phone ' . $h($r['phone'] ?: 'not on file') . ')</span>' : '')
                . '</li>';
        }
        $list .= '</ul>';
        $n = count($rows);
        $html = email_template($n === 1 ? '1 customer is due for a retest' : "$n customers are due for a retest",
            '<p>These sites reach their retest date within ' . REMINDER_DAYS_BEFORE . ' days (or are overdue) and haven\'t had a reminder yet:</p>' . $list
            . '<p>Nothing has been sent to them. Open Reminders in the test and tag app to check and send.</p>',
            'Review and send reminders', rem_site_url() . '/testtag-app.html#reminders');
        $ok = send_mail(ADMIN_EMAIL, ($n === 1 ? '1 retest reminder' : "$n retest reminders") . ' ready to send', $html);
        if ($ok) foreach ($rows as $r) rem_record($r['jobId'], $r['nextTestDate'], 'digest', ADMIN_EMAIL, 'sent', '', '');
        if ($ZS_CLI) { fwrite($ok ? STDOUT : STDERR, $ok ? "Digest sent ($n)\n" : "Digest could not be sent\n"); exit($ok ? 0 : 1); }
        json_ok(['sent' => $ok, 'count' => $n]);
        break;
    }

    default:
        json_error(400, 'Unknown action.');
}
