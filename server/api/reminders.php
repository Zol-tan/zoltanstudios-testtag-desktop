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
//   reviews      GET                    admin / token  -> recent jobs to ask for a Google review
//   review_send  POST  jobIds[]         admin / token
//   repair_quote POST  jobId, to, lines[], note   admin / token  -> emails a repair quote
//   booking_info GET   [t]              public         -> what book.html pre-fills (from a reminder's token)
//   book         POST  name, email, phone, site, date, time, items, notes, [t]   public
//                                                       -> a pending booking request (Business Suite
//                                                          > Booking Requests) + emails to Ben and the customer
//
//   bookings     GET                    admin / token  -> booking requests (website + reminder links)
//   booking_set  POST  id, status (confirmed|declined), [date], [time], [message], [jobId]
//                                                       -> updates the calendar event, emails the customer
//   quote_send   POST  [bookingId], to, name, company, site, lines[{label,qty,price}], note
//                                                       -> emails a quote with a link to accept it online
//   quotes       GET                    admin / token
//   quote_info   GET   q                public         -> what quote.html shows
//   quote_respond POST q, decision (accept|decline), [message]   public
//   nearby       GET   site, [days], [km], [exclude]   admin / token
//                                                       -> customers due soon near that address
//                                                          (suburb locations from OpenStreetMap, cached)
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
const REVIEW_URL = 'https://g.page/r/CZAb_fi8Ca-EECE/review';
const REVIEW_AFTER_DAYS = 1;       // ask a day after the job
const REVIEW_WINDOW_DAYS = 60;     // ...and not for jobs older than this

// Published rates (test-and-tag.html) - keep in step with TT_PRICES in the app.
const TT_RATE = ['callOut' => 30.00, 'standard' => 5.00, 'power_tool' => 8.00, 'three_phase' => 12.00,
                 'rcd' => 10.00, 'microwave' => 12.00, 'fixedRcd' => 10.00, 'light' => 10.00];
const TT_RATE_LABEL = ['standard' => 'standard items', 'power_tool' => 'power tools', 'three_phase' => '3-phase items',
                       'rcd' => 'portable RCDs', 'microwave' => 'microwaves', 'fixedRcd' => 'safety switches', 'light' => 'emergency lights'];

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
    try { $pdo->query('SELECT extra_json FROM tt_jobs LIMIT 0'); }
    catch (PDOException $e) { $pdo->exec('ALTER TABLE tt_jobs ADD COLUMN extra_json LONGTEXT NULL'); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_public_hits (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        bucket VARCHAR(20) NOT NULL DEFAULT '',
        ip VARCHAR(64) NOT NULL DEFAULT '',
        created_at VARCHAR(40) NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_bookings (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        event_id VARCHAR(64) NOT NULL DEFAULT '',
        source VARCHAR(10) NOT NULL DEFAULT 'website',
        job_id VARCHAR(64) NOT NULL DEFAULT '',
        name VARCHAR(120) NOT NULL DEFAULT '',
        company VARCHAR(120) NOT NULL DEFAULT '',
        email VARCHAR(255) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        site VARCHAR(255) NOT NULL DEFAULT '',
        pref_date VARCHAR(10) NOT NULL DEFAULT '',
        pref_time VARCHAR(10) NOT NULL DEFAULT 'any',
        items VARCHAR(60) NOT NULL DEFAULT '',
        services VARCHAR(255) NOT NULL DEFAULT '',
        notes TEXT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'pending',
        new_job_id VARCHAR(64) NOT NULL DEFAULT '',
        created_at VARCHAR(40) NOT NULL DEFAULT '',
        updated_at VARCHAR(40) NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_quotes (
        id VARCHAR(64) NOT NULL PRIMARY KEY,
        token VARCHAR(64) NOT NULL DEFAULT '',
        booking_id VARCHAR(64) NOT NULL DEFAULT '',
        email VARCHAR(255) NOT NULL DEFAULT '',
        name VARCHAR(120) NOT NULL DEFAULT '',
        company VARCHAR(120) NOT NULL DEFAULT '',
        site VARCHAR(255) NOT NULL DEFAULT '',
        lines_json TEXT NULL,
        total DECIMAL(10,2) NOT NULL DEFAULT 0,
        note TEXT NULL,
        status VARCHAR(12) NOT NULL DEFAULT 'sent',
        reply TEXT NULL,
        created_at VARCHAR(40) NOT NULL DEFAULT '',
        responded_at VARCHAR(40) NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS tt_geocache (
        place VARCHAR(160) NOT NULL PRIMARY KEY,
        lat DOUBLE NULL,
        lng DOUBLE NULL,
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
                                site_address, test_date, next_test_date, retest_months, job_type, extra_json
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
    $countItems = $pdo->prepare('SELECT item_type, COUNT(*) AS n FROM tt_items WHERE job_id = ? GROUP BY item_type');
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
        $byType = [];
        foreach ($countItems->fetchAll() as $c) {
            $t = (string)$c['item_type'];
            if (!isset(TT_RATE[$t]) || in_array($t, ['callOut', 'fixedRcd', 'light'], true)) $t = 'standard';
            $byType[$t] = ($byType[$t] ?? 0) + (int)$c['n'];
        }
        $items = array_sum($byType);
        $est = rem_estimate($byType, json_decode((string)($j['extra_json'] ?? ''), true) ?: []);

        $sent->execute([$j['id'], $due]);
        $reminded = null; $failed = null; $digested = false; $booked = null;
        foreach ($sent->fetchAll() as $s) {
            if ($s['kind'] === 'digest') { $digested = true; continue; }
            if ($s['kind'] === 'booking') { $booked = $s['created_at']; continue; }
            if ($s['kind'] !== 'customer') continue;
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
            'estimate' => $est['total'],
            'estimateParts' => $est['parts'],
            'bookedAt' => $booked,
            'remindedAt' => $reminded,
            'failedAt' => $failed,
            'digested' => $digested,
            'optedOut' => $email !== '' && isset($optouts[$email]),
        ];
    }
    usort($rows, function ($a, $b) { return $a['daysUntil'] <=> $b['daysUntil'] ?: strcmp($a['clientName'], $b['clientName']); });
    return $rows;
}

// ---------------------------------------------------------------- estimates
/**
 * What the last visit would cost at today's published rates: call-out, items
 * by pricing type, plus the fixed safety switches and emergency lights from
 * the job's extras. Returns ['total' => float, 'parts' => "45 standard items, 2 power tools ..."].
 */
function rem_estimate(array $byType, array $extra): array
{
    $counts = $byType;
    $fixed = 0;
    foreach ((array)($extra['fixedRcd']['rows'] ?? []) as $row) {
        if (is_array($row) && in_array((string)($row['method'] ?? ''), ['time', 'push'], true)) $fixed++;
    }
    if ($fixed) $counts['fixedRcd'] = $fixed;
    $lights = 0;
    foreach ((array)($extra['emergencyLights']['rows'] ?? []) as $row) {
        if (is_array($row) && in_array((string)($row['result'] ?? ''), ['pass', 'fail'], true)) $lights++;
    }
    if ($lights) $counts['light'] = $lights;
    $n = array_sum($counts);
    if ($n === 0) return ['total' => 0.0, 'parts' => ''];
    $total = TT_RATE['callOut'];
    $parts = [];
    foreach (['standard', 'power_tool', 'three_phase', 'rcd', 'microwave', 'fixedRcd', 'light'] as $k) {
        if (empty($counts[$k])) continue;
        $total += $counts[$k] * TT_RATE[$k];
        $parts[] = $counts[$k] . ' ' . TT_RATE_LABEL[$k];
    }
    return ['total' => round($total, 2), 'parts' => implode(', ', $parts)];
}

function rem_money(float $v): string
{
    return '$' . number_format($v, 2);
}

// ---------------------------------------------------------------- email
function rem_email(array $r, string $unsubUrl, string $bookUrl = ''): array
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
        . (!$isGen && ($r['estimate'] ?? 0) > 0
            ? '<li><strong>Estimate for the same again:</strong> about ' . $h(rem_money((float)$r['estimate']))
              . ' (' . $h(rem_money(TT_RATE['callOut'])) . ' call-out, ' . $h($r['estimateParts']) . '; no GST)</li>' : '')
        . '</ul>'
        . '<p>Pick a day that suits with the button below, reply to this email, or call ' . $h(REMINDER_PHONE) . '.</p>'
        . '<p style="font-size:12px;color:#6B7794;margin-top:22px">You\'re getting this because ZoltanStudios tests and tags equipment for you. '
        . '<a href="' . $h($unsubUrl) . '" style="color:#6B7794">Stop these emails</a>.</p>';

    $html = email_template($overdue ? 'Your ' . $what . ' is overdue' : 'Your ' . $what . ' is due soon', $body,
        'Book your retest', $bookUrl !== '' ? $bookUrl : rem_site_url() . '/book.html');
    return ['subject' => $subject, 'html' => $html];
}

function rem_record(string $jobId, string $due, string $kind, string $email, string $status, string $error, string $unsub): void
{
    db()->prepare('INSERT INTO tt_reminders (id, job_id, due_date, kind, email, status, error, unsub_token, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([new_id(), $jobId, $due, $kind, $email, $status, substr($error, 0, 255), $unsub, now()]);
}

// ---------------------------------------------------------------- public helpers
/** Per-IP limit for the public booking form (the session throttle is easy to dodge). */
function rem_ip_throttle(string $bucket, int $max, int $windowSeconds): void
{
    rem_ensure_schema();
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    $since = gmdate('Y-m-d H:i:s', time() - $windowSeconds);
    $s = db()->prepare('SELECT COUNT(*) AS n FROM tt_public_hits WHERE bucket = ? AND ip = ? AND created_at >= ?');
    $s->execute([$bucket, $ip, $since]);
    if ((int)($s->fetch()['n'] ?? 0) >= $max) json_error(429, 'Too many requests - please try again later, or call ' . REMINDER_PHONE . '.');
    db()->prepare('INSERT INTO tt_public_hits (id, bucket, ip, created_at) VALUES (?, ?, ?, ?)')->execute([new_id(), $bucket, $ip, gmdate('Y-m-d H:i:s')]);
    db()->prepare('DELETE FROM tt_public_hits WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 86400 * 7)]);
}

/** The reminder (and its job's row) a booking link's token came from, or null. */
function rem_token_job(string $t): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $t)) return null;
    rem_ensure_schema();
    $s = db()->prepare("SELECT job_id, email FROM tt_reminders WHERE unsub_token = ? AND kind = 'customer'");
    $s->execute([$t]);
    $rem = $s->fetch();
    if (!$rem) return null;
    $rows = rem_due_rows(0, (string)$rem['job_id']);
    if (!$rows) return null;
    $r = $rows[0];
    if ($r['email'] === '') $r['email'] = (string)$rem['email'];
    return $r;
}

// ---------------------------------------------------------------- quotes + locations
function rem_quote_by_token(string $t): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/', $t)) return null;
    $s = db()->prepare('SELECT * FROM tt_quotes WHERE token = ?');
    $s->execute([$t]);
    return $s->fetch() ?: null;
}

/** "Unit 2, 14 Smith St, Coburg VIC 3058" -> "coburg vic 3058": the suburb is precise enough to plan a day. */
function rem_norm_place(string $address): string
{
    $a = strtolower(trim(preg_replace('/\s+/', ' ', $address)));
    if (preg_match('/([a-z][a-z\' .-]*?)[ ,]+(?:vic(?:toria)?[ ,]*)?(3\d{3})\b/', $a, $m)) {
        $parts = preg_split('/\s*,\s*/', trim($m[1]));
        $sub = trim(preg_replace('/^.*?\b[a-z]+\s+(st|street|rd|road|ave|avenue|ct|court|dr|drive|pde|parade|hwy|highway|pl|place|cres|crescent|bvd|blvd|boulevard|ln|lane|way|tce|terrace|cl|close)\b\.?\s+/', '', end($parts)));
        return trim($sub . ' vic ' . $m[2]);
    }
    $parts = array_values(array_filter(array_map('trim', explode(',', $a))));
    return count($parts) > 1 ? end($parts) . ' vic' : $a;
}

/**
 * [lat, lng] for an address's suburb, false if it can't be found, or null if
 * it hasn't been looked up yet and this request has used its lookups.
 * Lookups go to OpenStreetMap's Nominatim (free, 1 per second, cached here for good).
 */
function rem_geocode(string $address)
{
    static $budget = 6;
    $place = rem_norm_place($address);
    if ($place === '') return false;
    $s = db()->prepare('SELECT lat, lng FROM tt_geocache WHERE place = ?');
    $s->execute([$place]);
    if ($row = $s->fetch()) return $row['lat'] === null ? false : [(float)$row['lat'], (float)$row['lng']];
    if ($budget <= 0) return null;
    $budget--;
    static $last = 0.0;
    $wait = 1.1 - (microtime(true) - $last);
    if ($wait > 0) usleep((int)($wait * 1e6));
    $last = microtime(true);
    $base = getenv('ZS_GEOCODE_URL') ?: 'https://nominatim.openstreetmap.org/search';
    $url = $base . '?' . http_build_query(['q' => $place . ', australia', 'format' => 'json', 'limit' => 1, 'countrycodes' => 'au']);
    $ctx = stream_context_create(['http' => ['timeout' => 6, 'header' => "User-Agent: ZoltanStudios test-and-tag planner (zoltan@zoltanstudios.au)\r\n"]]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) return null;                    // network trouble: try again next time
    $d = json_decode($raw, true);
    $hit = is_array($d) && isset($d[0]['lat']) ? [(float)$d[0]['lat'], (float)$d[0]['lon']] : false;
    db()->prepare('INSERT INTO tt_geocache (place, lat, lng, created_at) VALUES (?,?,?,?)')
        ->execute([$place, $hit ? $hit[0] : null, $hit ? $hit[1] : null, now()]);
    return $hit;
}

/** send_mail() with files attached (same sender as the certificate emails). */
function rem_send_mail_files(string $to, string $subject, string $html, array $files): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
    $from = defined('SMTP_FROM') ? SMTP_FROM : 'zoltan@zoltanstudios.au';
    $fromName = defined('SMTP_FROM_NAME') ? SMTP_FROM_NAME : 'ZoltanStudios';
    $b = '=_zs_' . bin2hex(random_bytes(12));
    $eol = "\r\n";
    $body = 'This is a multi-part message in MIME format.' . $eol . $eol
        . '--' . $b . $eol . 'Content-Type: text/html; charset=UTF-8' . $eol . 'Content-Transfer-Encoding: base64' . $eol . $eol
        . chunk_split(base64_encode($html)) . $eol;
    foreach ($files as $f) {
        $body .= '--' . $b . $eol . 'Content-Type: ' . $f['mime'] . '; name="' . $f['name'] . '"' . $eol
            . 'Content-Transfer-Encoding: base64' . $eol . 'Content-Disposition: attachment; filename="' . $f['name'] . '"' . $eol . $eol
            . chunk_split(base64_encode($f['content'])) . $eol;
    }
    $body .= '--' . $b . '--' . $eol;
    $headers = ['From: ' . $fromName . ' <' . $from . '>', 'Reply-To: ' . $from, 'MIME-Version: 1.0',
                'Content-Type: multipart/mixed; boundary="' . $b . '"'];
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode($eol, $headers), '-f' . $from);
}

function rem_km(array $a, array $b): float
{
    $r = 6371.0;
    $dLat = deg2rad($b[0] - $a[0]); $dLng = deg2rad($b[1] - $a[1]);
    $x = sin($dLat / 2) ** 2 + cos(deg2rad($a[0])) * cos(deg2rad($b[0])) * sin($dLng / 2) ** 2;
    return 2 * $r * asin(min(1.0, sqrt($x)));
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
        $mail = rem_email($r, rem_site_url() . '/api/reminders.php?action=unsubscribe&t=preview', rem_site_url() . '/book.html?t=preview');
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
            $mail = rem_email($r, rem_site_url() . '/api/reminders.php?action=unsubscribe&t=' . $token, rem_site_url() . '/book.html?t=' . $token);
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
        $s = db()->prepare("SELECT email FROM tt_reminders WHERE unsub_token = ? AND unsub_token <> '' AND kind IN ('customer', 'review', 'repair')");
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
            rem_page('You\'re unsubscribed', '<p>We won\'t send retest reminders or other emails like this to <strong>' . $shown . '</strong> any more.</p>'
                . '<p>Changed your mind? Just reply to any of our emails.</p>');
        }
        rem_page('Stop these emails?', '<p>Stop sending retest reminders and other emails like this to <strong>' . $shown . '</strong>?</p>'
            . '<form method="post"><input type="hidden" name="t" value="' . htmlspecialchars($t, ENT_QUOTES) . '">'
            . '<button type="submit" style="background:#1A2B47;color:#fff;border:0;border-radius:8px;padding:12px 22px;font-weight:700;font-size:15px;cursor:pointer">Yes, stop these emails</button></form>');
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

    // ---- Google review requests -------------------------------------------
    // Jobs tested 1-60 days ago, one per customer email, that haven't been
    // asked in the last year. Ben picks and sends; nothing goes automatically.
    case 'reviews': {
        rem_require_auth(false);
        rem_ensure_schema();
        $today = rem_today();
        $from = (new DateTime($today))->modify('-' . REVIEW_WINDOW_DAYS . ' days')->format('Y-m-d');
        $to = (new DateTime($today))->modify('-' . REVIEW_AFTER_DAYS . ' days')->format('Y-m-d');
        $s = db()->prepare("SELECT id, cert_number, client_id, client_name, client_company, client_email, site_address, test_date
                              FROM tt_jobs WHERE test_date >= ? AND test_date <= ? ORDER BY test_date DESC");
        $s->execute([$from, $to]);
        $optouts = rem_optouts();
        $asked = [];
        $q = db()->prepare("SELECT email, MAX(created_at) AS at FROM tt_reminders WHERE kind = 'review' AND status = 'sent' AND created_at >= ? GROUP BY email");
        $q->execute([gmdate('Y-m-d H:i:s', time() - 365 * 86400)]);
        foreach ($q->fetchAll() as $a) $asked[strtolower((string)$a['email'])] = $a['at'];
        $u = db()->prepare('SELECT email, first_name FROM users WHERE id = ?');
        $seen = [];
        $rows = [];
        foreach ($s->fetchAll() as $j) {
            $email = strtolower(trim((string)$j['client_email']));
            $first = '';
            if (trim((string)$j['client_id']) !== '') {
                $u->execute([$j['client_id']]);
                if ($x = $u->fetch()) { if ($email === '') $email = strtolower(trim((string)$x['email'])); $first = (string)$x['first_name']; }
            }
            $key = $email !== '' ? $email : 'job:' . $j['id'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $rows[] = [
                'jobId' => $j['id'], 'certNumber' => (string)$j['cert_number'],
                'clientName' => (string)$j['client_name'], 'clientCompany' => (string)$j['client_company'], 'firstName' => $first,
                'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '',
                'siteAddress' => (string)$j['site_address'], 'testDate' => (string)$j['test_date'],
                'askedAt' => $asked[$email] ?? null,
                'optedOut' => $email !== '' && isset($optouts[$email]),
            ];
        }
        json_ok(['reviewUrl' => REVIEW_URL, 'rows' => $rows]);
        break;
    }

    case 'review_send': {
        rem_require_auth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        $ids = input()['jobIds'] ?? [];
        if (!is_array($ids) || !$ids) json_error(400, 'Pick at least one customer.');
        if (count($ids) > REMINDER_MAX_PER_SEND) json_error(400, 'Send at most ' . REMINDER_MAX_PER_SEND . ' at a time.');
        $optouts = rem_optouts();
        $get = db()->prepare('SELECT id, client_id, client_name, client_email, site_address, test_date FROM tt_jobs WHERE id = ?');
        $u = db()->prepare('SELECT email, first_name FROM users WHERE id = ?');
        $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
        $results = [];
        foreach ($ids as $id) {
            $get->execute([(string)$id]);
            $j = $get->fetch();
            if (!$j) { $results[] = ['jobId' => $id, 'status' => 'skipped', 'reason' => 'Job not found']; continue; }
            $email = strtolower(trim((string)$j['client_email']));
            $first = '';
            if (trim((string)$j['client_id']) !== '') {
                $u->execute([$j['client_id']]);
                if ($x = $u->fetch()) { if ($email === '') $email = strtolower(trim((string)$x['email'])); $first = (string)$x['first_name']; }
            }
            $base = ['jobId' => $id, 'clientName' => $j['client_name'], 'to' => $email];
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $results[] = $base + ['status' => 'skipped', 'reason' => 'No email address']; continue; }
            if (isset($optouts[$email])) { $results[] = $base + ['status' => 'skipped', 'reason' => 'Unsubscribed']; continue; }
            if ($first === '') $first = trim((string)strtok(trim((string)$j['client_name']), ' '));
            $token = bin2hex(random_bytes(16));
            $unsub = rem_site_url() . '/api/reminders.php?action=unsubscribe&t=' . $token;
            $body = '<p>Hi ' . $h($first !== '' ? $first : 'there') . ',</p>'
                . '<p>Thanks for having ZoltanStudios test and tag your equipment' . ($j['site_address'] ? ' at ' . $h($j['site_address']) : '') . '.</p>'
                . '<p>If you were happy with the job, a quick Google review would really help a small local business. It only takes a minute.</p>'
                . '<p style="font-size:12px;color:#6B7794;margin-top:22px">Anything not right? Just reply to this email. '
                . '<a href="' . $h($unsub) . '" style="color:#6B7794">Stop these emails</a>.</p>';
            $ok = send_mail($email, 'How did we go? - ZoltanStudios', email_template('How did we go?', $body, 'Leave a Google review', REVIEW_URL));
            rem_record((string)$id, '', 'review', $email, $ok ? 'sent' : 'failed', $ok ? '' : 'mail server refused', $token);
            $results[] = $base + ($ok ? ['status' => 'sent'] : ['status' => 'failed', 'reason' => 'The mail server refused it']);
        }
        json_ok(['results' => $results]);
        break;
    }

    // ---- Repair quote for failed items -------------------------------------
    // lines: [{tag, description, fault, part, partPrice, labour}] - prices as
    // Ben set them in the app (part sell price + labour he typed).
    case 'repair_quote': {
        rem_require_auth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        rem_ensure_schema();
        $in = input();
        $to = strtolower(trim((string)($in['to'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) json_error(400, 'A valid customer email address is needed.');
        if (isset(rem_optouts()[$to])) json_error(400, "$to has unsubscribed from our emails. Send this one from your own email instead.");
        $lines = is_array($in['lines'] ?? null) ? $in['lines'] : [];
        if (!$lines) json_error(400, 'Add at least one item to the quote.');
        $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
        $total = 0.0;
        $rowsHtml = '';
        foreach ($lines as $l) {
            if (!is_array($l)) continue;
            $part = max(0, (float)($l['partPrice'] ?? 0));
            $lab = max(0, (float)($l['labour'] ?? 0));
            $sub = round($part + $lab, 2);
            $total += $sub;
            $rowsHtml .= '<tr><td style="padding:8px 6px;border-bottom:1px solid #DDE3ED;vertical-align:top">'
                . '<strong>' . $h($l['description'] ?? 'Item') . '</strong>' . (!empty($l['tag']) ? ' <span style="color:#6B7794">(' . $h($l['tag']) . ')</span>' : '')
                . (!empty($l['fault']) ? '<br><span style="color:#b91c1c;font-size:13px">Fault: ' . $h($l['fault']) . '</span>' : '')
                . '<br><span style="font-size:13px">' . (!empty($l['part']) ? $h($l['part']) . ' ' . $h(rem_money($part)) : 'No part') . ($lab > 0 ? ' + labour ' . $h(rem_money($lab)) : '') . '</span></td>'
                . '<td style="padding:8px 6px;border-bottom:1px solid #DDE3ED;text-align:right;vertical-align:top;white-space:nowrap">' . $h(rem_money($sub)) . '</td></tr>';
        }
        $jobId = (string)($in['jobId'] ?? '');
        $j = null;
        if ($jobId !== '') { $s = db()->prepare('SELECT client_name, site_address, cert_number, test_date FROM tt_jobs WHERE id = ?'); $s->execute([$jobId]); $j = $s->fetch() ?: null; }
        $first = $j ? trim((string)strtok(trim((string)$j['client_name']), ' ')) : '';
        $token = bin2hex(random_bytes(16));
        $note = trim((string)($in['note'] ?? ''));
        $body = '<p>Hi ' . $h($first !== '' ? $first : 'there') . ',</p>'
            . '<p>' . ($j ? 'When we tested your equipment' . ($j['site_address'] ? ' at ' . $h($j['site_address']) : '') . ' on ' . $h(rem_nice_date((string)$j['test_date'])) . ', ' : '')
            . 'the items below failed and were tagged out of service. They must not be used until they\'re repaired or replaced. Here\'s what the repairs would cost:</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rowsHtml
            . '<tr><td style="padding:10px 6px;text-align:right"><strong>Total</strong></td><td style="padding:10px 6px;text-align:right"><strong>' . $h(rem_money($total)) . '</strong></td></tr></table>'
            . '<p style="font-size:12px;color:#6B7794">No GST. Each repaired item is retested and retagged.</p>'
            . ($note !== '' ? '<p>' . nl2br($h($note)) . '</p>' : '')
            . '<p>To go ahead, just reply to this email or call ' . $h(REMINDER_PHONE) . '.</p>'
            . '<p style="font-size:12px;color:#6B7794;margin-top:22px"><a href="' . $h(rem_site_url() . '/api/reminders.php?action=unsubscribe&t=' . $token) . '" style="color:#6B7794">Stop these emails</a>.</p>';
        $subject = 'Repair quote for failed equipment' . ($j && $j['cert_number'] ? ' (' . $j['cert_number'] . ')' : '') . ' - ZoltanStudios';
        // Photos of the faults, attached (email clients block inline data: images).
        $files = [];
        foreach (array_slice(is_array($in['photos'] ?? null) ? $in['photos'] : [], 0, 6) as $i => $p) {
            $data = (string)($p['dataUrl'] ?? '');
            if (!preg_match('#^data:image/jpeg;base64,#', $data)) continue;
            $raw = base64_decode(substr($data, 23), true);
            if ($raw === false || strlen($raw) > 900000 || @getimagesizefromstring($raw) === false) continue;
            $nm = preg_replace('/[^A-Za-z0-9-]+/', '-', (string)($p['name'] ?? '')) ?: 'photo';
            $files[] = ['name' => trim($nm, '-') . '-' . ($i + 1) . '.jpg', 'content' => $raw, 'mime' => 'image/jpeg'];
        }
        if ($files) $body .= '<p style="font-size:13px;color:#475569">Photos of the faults are attached.</p>';
        $ok = $files ? rem_send_mail_files($to, $subject, email_template('Repair quote', $body), $files)
                     : send_mail($to, $subject, email_template('Repair quote', $body));
        rem_record($jobId, '', 'repair', $to, $ok ? 'sent' : 'failed', $ok ? '' : 'mail server refused', $token);
        if (!$ok) json_error(500, 'The mail server refused it - check mail settings in cPanel.');
        json_ok(['to' => $to, 'total' => round($total, 2)]);
        break;
    }

    // ---- Booking page (public) ----------------------------------------------
    case 'booking_info': {
        $r = rem_token_job(trim((string)field('t', '')));
        if (!$r) json_ok(['known' => false, 'phone' => REMINDER_PHONE]);
        json_ok([
            'known' => true, 'phone' => REMINDER_PHONE,
            'name' => $r['clientName'], 'company' => $r['clientCompany'], 'email' => $r['email'], 'phoneOnFile' => $r['phone'],
            'site' => $r['siteAddress'], 'itemCount' => $r['itemCount'], 'estimate' => $r['estimate'], 'estimateParts' => $r['estimateParts'],
            'callOut' => TT_RATE['callOut'], 'lastTestDate' => $r['testDate'], 'dueDate' => $r['nextTestDate'],
            'isGenerator' => $r['jobType'] === 'generator_inspection',
        ]);
        break;
    }

    case 'book': {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        $in = input();
        if (trim((string)($in['website'] ?? '')) !== '') json_ok(['ok' => true]);   // honeypot: pretend it worked
        rem_ip_throttle('book', 6, 3600);
        $name = trim(strip_tags((string)($in['name'] ?? '')));
        $email = strtolower(trim((string)($in['email'] ?? '')));
        $phone = trim(strip_tags((string)($in['phone'] ?? '')));
        $site = trim(strip_tags((string)($in['site'] ?? '')));
        $date = trim((string)($in['date'] ?? ''));
        $time = in_array($in['time'] ?? '', ['morning', 'afternoon', 'any'], true) ? $in['time'] : 'any';
        $items = trim(strip_tags((string)($in['items'] ?? '')));
        $notes = trim(strip_tags((string)($in['notes'] ?? '')));
        $company = trim(strip_tags((string)($in['company'] ?? '')));
        $svcNames = ['tags' => 'Test and tag', 'rcd' => 'Safety switches (RCDs)', 'lights' => 'Emergency lights', 'threephase' => '3-phase equipment'];
        $services = [];
        foreach ((array)($in['services'] ?? []) as $sv) if (isset($svcNames[$sv])) $services[$sv] = $svcNames[$sv];
        if ($name === '' || $site === '') json_error(400, 'Please add your name and the site address.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) && $phone === '') json_error(400, 'Please add an email address or phone number so we can confirm.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) json_error(400, 'That email address doesn\'t look right.');
        $d = DateTime::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date || $date <= rem_today()) json_error(400, 'Please pick a date from tomorrow on.');
        foreach (['name' => 120, 'company' => 120, 'phone' => 40, 'site' => 255, 'items' => 60, 'notes' => 2000] as $k => $max) {
            if (strlen($$k) > $max) json_error(400, 'Please shorten the ' . $k . '.');
        }
        $r = rem_token_job(trim((string)($in['t'] ?? '')));
        $who = $r && trim((string)($r['clientCompany'] ?: '')) !== '' ? $r['clientCompany'] : ($company !== '' ? $company : $name);

        // events.user_id is required (and a foreign key): the customer's
        // portal account if the job has one, otherwise the admin's own.
        $userId = '';
        if ($r) {
            $s = db()->prepare('SELECT client_id FROM tt_jobs WHERE id = ?');
            $s->execute([$r['jobId']]);
            $userId = trim((string)($s->fetchColumn() ?: ''));
        }
        if ($userId === '') $userId = (string)(db()->query('SELECT id FROM users WHERE is_admin = 1 ORDER BY created_at LIMIT 1')->fetchColumn() ?: '');
        if ($userId === '') json_error(500, 'Bookings aren\'t set up yet - please call ' . REMINDER_PHONE . '.');

        $when = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'any' => 'Any time'][$time];
        $noteText = "Booking request from " . ($r ? 'a retest reminder email' : 'the website') . "\n"
            . "Name: $name\n" . ($company !== '' ? "Business: $company\n" : '') . ($email !== '' ? "Email: $email\n" : '') . ($phone !== '' ? "Phone: $phone\n" : '')
            . "Site: $site\nPreferred: " . rem_nice_date($date) . " ($when)\n"
            . ($services ? 'Wants: ' . implode(', ', $services) . "\n" : '')
            . ($items !== '' ? "Items (approx): $items\n" : '')
            . ($r ? 'Last job: ' . $r['certNumber'] . ', ' . rem_nice_date($r['testDate']) . ', ' . $r['itemCount'] . ' items'
                    . ($r['estimate'] > 0 ? ', estimate ' . rem_money((float)$r['estimate']) : '') . "\n" : '')
            . ($notes !== '' ? "Notes: $notes\n" : '');
        $eventId = new_id();
        db()->prepare('INSERT INTO events (id, user_id, title, event_date, event_time, status, notes, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$eventId, $userId, 'Test & tag booking request - ' . $who, $date, $time === 'afternoon' ? '12:30' : '08:00', 'pending', $noteText, now()]);
        if ($r) rem_record($r['jobId'], $r['nextTestDate'], 'booking', $email, 'sent', '', '');
        db()->prepare('INSERT INTO tt_bookings (id, event_id, source, job_id, name, company, email, phone, site, pref_date, pref_time, items, services, notes, status, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([new_id(), $eventId, $r ? 'reminder' : 'website', $r ? $r['jobId'] : '', $name, $company !== '' ? $company : ($r ? (string)$r['clientCompany'] : ''),
                       $email, $phone, $site, $date, $time, $items, implode(',', array_keys($services)), $notes, 'pending', now(), now()]);

        $h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES); };
        @send_mail(ADMIN_EMAIL, 'New booking request: ' . $who . ' - ' . rem_nice_date($date),
            email_template('New booking request', '<pre style="font-family:inherit;white-space:pre-wrap">' . $h($noteText) . '</pre>'
                . '<p>Confirm or decline it in the Business Suite under Booking Requests.</p>'));
        if ($email !== '' && !isset(rem_optouts()[$email])) {
            @send_mail($email, 'We\'ve got your booking request - ZoltanStudios',
                email_template('Thanks - request received', '<p>Hi ' . $h(trim((string)strtok($name, ' '))) . ',</p>'
                    . '<p>We\'ve got your request for test and tag at <strong>' . $h($site) . '</strong> on <strong>' . $h(rem_nice_date($date)) . '</strong> (' . $h(strtolower($when)) . ').</p>'
                    . '<p>We\'ll confirm the time with you shortly. Need to change something? Reply to this email or call ' . $h(REMINDER_PHONE) . '.</p>'));
        }
        json_ok(['ok' => true, 'date' => $date]);
        break;
    }

    // ============================================================ bookings
    case 'bookings': {
        rem_require_auth(false);
        rem_ensure_schema();
        $since = gmdate('Y-m-d H:i:s', time() - 86400 * 365);
        $s = db()->prepare('SELECT * FROM tt_bookings WHERE created_at >= ? ORDER BY created_at DESC LIMIT 300');
        $s->execute([$since]);
        $q = db()->prepare('SELECT id, status, total, created_at, responded_at FROM tt_quotes WHERE booking_id = ? ORDER BY created_at DESC LIMIT 1');
        $j = db()->prepare('SELECT cert_number, test_date FROM tt_jobs WHERE id = ?');
        $out = [];
        foreach ($s->fetchAll() as $b) {
            $q->execute([$b['id']]);
            $quote = $q->fetch() ?: null;
            $last = null;
            if ($b['job_id'] !== '') { $j->execute([$b['job_id']]); $last = $j->fetch() ?: null; }
            $out[] = [
                'id' => $b['id'], 'source' => $b['source'], 'status' => $b['status'],
                'name' => $b['name'], 'company' => $b['company'], 'email' => $b['email'], 'phone' => $b['phone'],
                'site' => $b['site'], 'date' => $b['pref_date'], 'time' => $b['pref_time'], 'items' => $b['items'],
                'services' => $b['services'] === '' ? [] : explode(',', $b['services']), 'notes' => (string)$b['notes'],
                'lastJobId' => $b['job_id'], 'lastCert' => $last ? (string)$last['cert_number'] : '',
                'lastTestDate' => $last ? (string)$last['test_date'] : '', 'newJobId' => $b['new_job_id'],
                'createdAt' => $b['created_at'],
                'quote' => $quote ? ['id' => $quote['id'], 'status' => $quote['status'], 'total' => (float)$quote['total'],
                                     'sentAt' => $quote['created_at'], 'respondedAt' => $quote['responded_at']] : null,
            ];
        }
        json_ok(['rows' => $out]);
        break;
    }

    case 'booking_set': {
        rem_require_auth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        rem_ensure_schema();
        $in = input();
        $s = db()->prepare('SELECT * FROM tt_bookings WHERE id = ?');
        $s->execute([(string)($in['id'] ?? '')]);
        $b = $s->fetch();
        if (!$b) json_error(404, 'Booking not found.');
        // No status: just link the job / move the date, leave the status and don't email.
        $explicit = trim((string)($in['status'] ?? '')) !== '';
        $status = $explicit ? (string)$in['status'] : (string)$b['status'];
        if (!in_array($status, ['confirmed', 'declined', 'pending', 'quoted', 'accepted'], true)) json_error(400, 'Unknown status.');
        if ($explicit && !in_array($status, ['confirmed', 'declined', 'pending'], true)) json_error(400, 'Unknown status.');
        $date = trim((string)($in['date'] ?? '')) ?: $b['pref_date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) json_error(400, 'Pick a date.');
        $time = in_array($in['time'] ?? '', ['morning', 'afternoon', 'any'], true) ? $in['time'] : $b['pref_time'];
        $at = trim((string)($in['at'] ?? ''));          // optional exact time, e.g. 09:30
        if ($at !== '' && !preg_match('/^\d{2}:\d{2}$/', $at)) $at = '';
        $msg = trim(strip_tags((string)($in['message'] ?? '')));
        $jobId = trim((string)($in['jobId'] ?? '')) ?: $b['new_job_id'];
        db()->prepare('UPDATE tt_bookings SET status = ?, pref_date = ?, pref_time = ?, new_job_id = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $date, $time, $jobId, now(), $b['id']]);
        if ($b['event_id'] !== '' && $explicit) {
            db()->prepare('UPDATE events SET status = ?, event_date = ?, event_time = ? WHERE id = ?')
                ->execute([$status === 'declined' ? 'cancelled' : $status, $date, $at !== '' ? $at : ($time === 'afternoon' ? '12:30' : '08:00'), $b['event_id']]);
        }
        $mailed = false;
        $email = strtolower((string)$b['email']);
        if ($explicit && in_array($status, ['confirmed', 'declined'], true) && filter_var($email, FILTER_VALIDATE_EMAIL) && !isset(rem_optouts()[$email]) && empty($in['silent'])) {
            $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES); };
            $first = trim((string)strtok((string)$b['name'], ' '));
            $when = $at !== '' ? 'around ' . date('g:i a', strtotime('2000-01-01 ' . $at))
                  : ['morning' => 'in the morning (8am to 12pm)', 'afternoon' => 'in the afternoon (12pm to 4pm)', 'any' => 'during the day'][$time];
            if ($status === 'confirmed') {
                $body = '<p>Hi ' . $h($first) . ',</p><p>You\'re booked in for test and tag at <strong>' . $h($b['site']) . '</strong> on <strong>'
                    . $h(rem_nice_date($date)) . '</strong>, ' . $h($when) . '.</p>'
                    . ($msg !== '' ? '<p>' . nl2br($h($msg)) . '</p>' : '')
                    . '<p>Please make sure the equipment is reachable and switched off where it\'s safe to do so. Need to change the day? Reply to this email or call ' . $h(REMINDER_PHONE) . '.</p>';
                $mailed = @send_mail($email, 'Booking confirmed: ' . rem_nice_date($date) . ' - ZoltanStudios', email_template('You\'re booked in', $body));
            } else {
                $body = '<p>Hi ' . $h($first) . ',</p><p>Thanks for your booking request for ' . $h($b['site']) . '. Unfortunately we can\'t make '
                    . $h(rem_nice_date((string)$b['pref_date'])) . ' work.</p>'
                    . ($msg !== '' ? '<p>' . nl2br($h($msg)) . '</p>' : '')
                    . '<p>Please call ' . $h(REMINDER_PHONE) . ' or reply to this email and we\'ll find another time.</p>';
                $mailed = @send_mail($email, 'About your booking request - ZoltanStudios', email_template('About your booking', $body));
            }
        }
        json_ok(['id' => $b['id'], 'status' => $status, 'date' => $date, 'emailed' => (bool)$mailed]);
        break;
    }

    // ============================================================ quotes
    case 'quote_send': {
        rem_require_auth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        rem_ensure_schema();
        $in = input();
        $to = strtolower(trim((string)($in['to'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) json_error(400, 'Add a valid email address.');
        if (isset(rem_optouts()[$to])) json_error(400, 'That address has unsubscribed from our emails. Call them instead, or resubscribe them in Reminders if they asked.');
        $lines = [];
        foreach ((array)($in['lines'] ?? []) as $l) {
            $label = trim(strip_tags((string)($l['label'] ?? '')));
            $qty = max(0, (float)($l['qty'] ?? 0));
            $price = max(0, round((float)($l['price'] ?? 0), 2));
            if ($label === '' || $qty <= 0) continue;
            $lines[] = ['label' => mb_substr($label, 0, 120), 'qty' => $qty, 'price' => $price, 'amount' => round($qty * $price, 2)];
        }
        if (!$lines) json_error(400, 'Add at least one line to the quote.');
        if (count($lines) > 40) json_error(400, 'That quote has too many lines.');
        $total = round(array_sum(array_column($lines, 'amount')), 2);
        $name = trim(strip_tags((string)($in['name'] ?? '')));
        $company = trim(strip_tags((string)($in['company'] ?? '')));
        $site = trim(strip_tags((string)($in['site'] ?? '')));
        $note = trim(strip_tags((string)($in['note'] ?? '')));
        $bookingId = trim((string)($in['bookingId'] ?? ''));
        $id = new_id();
        $token = bin2hex(random_bytes(16));
        db()->prepare('INSERT INTO tt_quotes (id, token, booking_id, email, name, company, site, lines_json, total, note, status, created_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $token, $bookingId, $to, $name, $company, $site, json_encode($lines), $total, $note, 'sent', now()]);
        if ($bookingId !== '') db()->prepare("UPDATE tt_bookings SET status = 'quoted', updated_at = ? WHERE id = ? AND status = 'pending'")->execute([now(), $bookingId]);

        $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES); };
        $url = rem_site_url() . '/quote.html?q=' . $token;
        $rows = '';
        foreach ($lines as $l) {
            $qty = rtrim(rtrim(number_format($l['qty'], 2, '.', ''), '0'), '.');
            $rows .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #E3E8F0">' . $h($l['label']) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #E3E8F0;text-align:right">' . $h($qty) . ' &times; ' . rem_money($l['price']) . '</td>'
                . '<td style="padding:6px 8px;border-bottom:1px solid #E3E8F0;text-align:right">' . rem_money($l['amount']) . '</td></tr>';
        }
        $body = '<p>Hi ' . $h(trim((string)strtok($name !== '' ? $name : 'there', ' '))) . ',</p>'
            . '<p>Thanks for getting in touch. Here\'s our quote for test and tag' . ($site !== '' ? ' at <strong>' . $h($site) . '</strong>' : '') . '.</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px">' . $rows
            . '<tr><td colspan="2" style="padding:8px;text-align:right"><strong>Total</strong></td><td style="padding:8px;text-align:right"><strong>' . rem_money($total) . '</strong></td></tr></table>'
            . '<p style="color:#6B7794;font-size:13px">No GST is charged. Final price is based on the items actually tested on the day.</p>'
            . ($note !== '' ? '<p>' . nl2br($h($note)) . '</p>' : '')
            . '<p style="margin:22px 0"><a href="' . $h($url) . '" style="background:#2563EB;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">View and accept the quote</a></p>'
            . '<p>Questions? Reply to this email or call ' . $h(REMINDER_PHONE) . '. This quote is valid for 30 days.</p>';
        $ok = @send_mail($to, 'Your test and tag quote - ZoltanStudios', email_template('Your quote', $body));
        if (!$ok) json_error(500, 'The quote was saved but the email could not be sent. Check the mail settings.');
        json_ok(['id' => $id, 'total' => $total, 'url' => $url]);
        break;
    }

    case 'quotes': {
        rem_require_auth(false);
        rem_ensure_schema();
        $rows = db()->query('SELECT id, booking_id, email, name, company, site, total, status, reply, created_at, responded_at FROM tt_quotes ORDER BY created_at DESC LIMIT 200')->fetchAll();
        json_ok(['rows' => array_map(function ($q) {
            return ['id' => $q['id'], 'bookingId' => $q['booking_id'], 'email' => $q['email'], 'name' => $q['name'], 'company' => $q['company'],
                    'site' => $q['site'], 'total' => (float)$q['total'], 'status' => $q['status'], 'reply' => (string)$q['reply'],
                    'sentAt' => $q['created_at'], 'respondedAt' => $q['responded_at']];
        }, $rows)]);
        break;
    }

    case 'quote_info': {
        rem_ensure_schema();
        $q = rem_quote_by_token(trim((string)field('q', '')));
        if (!$q) json_error(404, 'We couldn\'t find that quote. Please call ' . REMINDER_PHONE . '.');
        json_ok([
            'name' => $q['name'], 'company' => $q['company'], 'site' => $q['site'],
            'lines' => json_decode((string)$q['lines_json'], true) ?: [], 'total' => (float)$q['total'], 'note' => (string)$q['note'],
            'status' => $q['status'], 'sentAt' => rem_local_date((string)$q['created_at']),
            'expired' => $q['status'] === 'sent' && strtotime((string)$q['created_at'] . ' UTC') < time() - 86400 * 30,
            'phone' => REMINDER_PHONE,
        ]);
        break;
    }

    case 'quote_respond': {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        rem_ensure_schema();
        $in = input();
        rem_ip_throttle('quote', 10, 3600);
        $q = rem_quote_by_token(trim((string)($in['q'] ?? '')));
        if (!$q) json_error(404, 'We couldn\'t find that quote. Please call ' . REMINDER_PHONE . '.');
        $decision = (string)($in['decision'] ?? '');
        if (!in_array($decision, ['accept', 'decline'], true)) json_error(400, 'Choose accept or decline.');
        if ($q['status'] !== 'sent') json_error(409, 'This quote has already been ' . $q['status'] . '. Call ' . REMINDER_PHONE . ' if something has changed.');
        if (strtotime((string)$q['created_at'] . ' UTC') < time() - 86400 * 30) json_error(410, 'This quote has expired. Please call ' . REMINDER_PHONE . ' for an updated one.');
        $msg = mb_substr(trim(strip_tags((string)($in['message'] ?? ''))), 0, 1000);
        $status = $decision === 'accept' ? 'accepted' : 'declined';
        db()->prepare('UPDATE tt_quotes SET status = ?, reply = ?, responded_at = ? WHERE id = ?')->execute([$status, $msg, now(), $q['id']]);
        if ($q['booking_id'] !== '') db()->prepare('UPDATE tt_bookings SET status = ?, updated_at = ? WHERE id = ? AND status IN (\'pending\',\'quoted\')')
            ->execute([$status === 'accepted' ? 'accepted' : 'declined', now(), $q['booking_id']]);
        $h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES); };
        $who = $q['company'] !== '' ? $q['company'] : $q['name'];
        @send_mail(ADMIN_EMAIL, 'Quote ' . $status . ': ' . $who . ' (' . rem_money((float)$q['total']) . ')',
            email_template('Quote ' . $status, '<p><strong>' . $h($who) . '</strong> ' . $status . ' the quote for ' . $h($q['site']) . ' (' . rem_money((float)$q['total']) . ').</p>'
                . ($msg !== '' ? '<p>Their note: ' . nl2br($h($msg)) . '</p>' : '')
                . '<p>Email: ' . $h($q['email']) . '</p>'
                . ($status === 'accepted' ? '<p>Confirm a day with them from the app\'s Bookings panel.</p>' : '')));
        if ($status === 'accepted' && !isset(rem_optouts()[strtolower($q['email'])])) {
            @send_mail($q['email'], 'Quote accepted - ZoltanStudios', email_template('Thanks - quote accepted',
                '<p>Hi ' . $h(trim((string)strtok($q['name'] !== '' ? $q['name'] : 'there', ' '))) . ',</p><p>Thanks for accepting the quote (' . rem_money((float)$q['total']) . '). '
                . 'We\'ll be in touch shortly to lock in a day. Questions? Reply to this email or call ' . $h(REMINDER_PHONE) . '.</p>'));
        }
        json_ok(['status' => $status]);
        break;
    }

    // ============================================================ nearby
    case 'nearby': {
        rem_require_auth(false);
        rem_ensure_schema();
        $site = trim((string)field('site', ''));
        if ($site === '') json_error(400, 'An address is required.');
        $days = max(1, min(180, (int)field('days', 60)));
        $km = max(1, min(50, (float)field('km', 10)));
        $exclude = trim((string)field('exclude', ''));
        $here = rem_geocode($site);
        if (!$here) json_ok(['located' => false, 'rows' => [], 'pending' => 0, 'credit' => '© OpenStreetMap contributors']);
        $out = []; $pending = 0;
        foreach (rem_due_rows($days) as $r) {
            if ($exclude !== '' && $r['jobId'] === $exclude) continue;
            if (rem_norm_place($r['siteAddress']) === rem_norm_place($site) && strcasecmp(trim($r['siteAddress']), trim($site)) === 0) continue;
            $there = rem_geocode($r['siteAddress']);
            if ($there === null) { $pending++; continue; }
            if ($there === false) continue;
            $d = rem_km($here, $there);
            if ($d > $km) continue;
            $out[] = ['jobId' => $r['jobId'], 'clientName' => $r['clientName'], 'clientCompany' => $r['clientCompany'],
                      'siteAddress' => $r['siteAddress'], 'nextTestDate' => $r['nextTestDate'], 'daysUntil' => $r['daysUntil'],
                      'itemCount' => $r['itemCount'], 'estimate' => $r['estimate'], 'email' => $r['email'], 'phone' => $r['phone'],
                      'km' => round($d, 1), 'remindedAt' => $r['remindedAt'], 'bookedAt' => $r['bookedAt']];
        }
        usort($out, function ($a, $b) { return $a['km'] <=> $b['km']; });
        json_ok(['located' => true, 'rows' => $out, 'pending' => $pending, 'credit' => '© OpenStreetMap contributors']);
        break;
    }

    default:
        json_error(400, 'Unknown action.');
}
