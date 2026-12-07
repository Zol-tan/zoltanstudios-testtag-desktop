<?php
// ============================================================
// Email a certificate to a client  ->  /api/email.php?action=...
//
//   send   POST  jobId, to, [subject], [message], [kind], [paperwork], [summary]
//                kind = certificate | record | generator   (default certificate)
//                paperwork = true attaches the paperwork pack (insurance etc.)
//                summary = {items, passed, failed, outOfService} -> a short compliance summary
//   paperwork_list    POST                    -> the paperwork pack's documents
//   paperwork_save    POST  name, dataUrl     -> add a PDF / image (max 3 MB)
//   paperwork_delete  POST  id
//
// Auth mirrors capture.php: a logged-in admin session, or a Bearer API
// token with the 'testtag_push' scope (used by the desktop / mobile shell,
// which runs on its own origin and so sends no session cookie).
//
// The certificate HTML is built by the front end and posted here, so the
// emailed document is byte-for-byte what the tester saw on screen.
// ============================================================

declare(strict_types=1);
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_mail.php';
require_once __DIR__ . '/_files.php';

// CORS - the desktop shell sends an Authorization header, which triggers a
// preflight before the POST.
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
header('Access-Control-Max-Age: 86400');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Address certificates are sent from. Must be a real mailbox on this domain
// or most providers will reject or spam-bin the message.
const MAIL_FROM_ADDRESS = 'zoltan@zoltanstudios.au';
const MAIL_FROM_NAME    = 'ZoltanStudios';
const MAX_ATTACH_BYTES  = 4000000;

// ---------------------------------------------------------------- auth
function email_bearer_token(): string
{
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if ($hdr === '' && function_exists('apache_request_headers')) {
        foreach (apache_request_headers() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) { $hdr = (string)$v; break; }
        }
    }
    return preg_match('/Bearer\s+(\S+)/i', (string)$hdr, $m) ? $m[1] : '';
}

function email_token_valid(): bool
{
    $token = email_bearer_token();
    if ($token === '') return false;
    $s = db()->prepare('SELECT * FROM api_tokens WHERE token_hash = ? AND scope = ?');
    $s->execute([hash('sha256', $token), 'testtag_push']);
    $tok = $s->fetch();
    if (!$tok) return false;
    db()->prepare('UPDATE api_tokens SET last_used = ? WHERE id = ?')->execute([now(), $tok['id']]);
    return true;
}

function email_require_auth(): void
{
    if (current_user()) { require_csrf(); return; }
    if (email_token_valid()) return;
    json_error(401, 'Please sign in to the admin panel, or configure a valid API token.');
}

// ---------------------------------------------------------------- sending
/**
 * Sends an HTML email with one HTML file attached.
 *
 * _mail.php's send_mail() takes only (to, subject, body) and can't attach a
 * file, so the MIME message is built here and handed to mail() directly.
 */
function send_mail_with_attachment(
    string $to,
    string $subject,
    string $htmlBody,
    string $attachmentName,
    string $attachmentContent,
    string $attachmentMime = 'text/html'
): bool {
    return send_mail_with_attachments($to, $subject, $htmlBody,
        [['name' => $attachmentName, 'content' => $attachmentContent, 'mime' => $attachmentMime]]);
}

/** Same, with any number of attachments: [['name'=>, 'content'=>, 'mime'=>], ...]. */
function send_mail_with_attachments(string $to, string $subject, string $htmlBody, array $files): bool
{
    $boundary = '=_zs_' . bin2hex(random_bytes(12));
    $from = sprintf('%s <%s>', MAIL_FROM_NAME, MAIL_FROM_ADDRESS);

    $headers = [
        'From: ' . $from,
        'Reply-To: ' . MAIL_FROM_ADDRESS,
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
        'X-Mailer: ZoltanStudios Test and Tag',
    ];

    $eol = "\r\n";
    $body  = 'This is a multi-part message in MIME format.' . $eol . $eol;

    // Readable part
    $body .= '--' . $boundary . $eol;
    $body .= 'Content-Type: text/html; charset=UTF-8' . $eol;
    $body .= 'Content-Transfer-Encoding: base64' . $eol . $eol;
    $body .= chunk_split(base64_encode($htmlBody)) . $eol;

    // Attachments
    foreach ($files as $f) {
        $name = preg_replace('/[^A-Za-z0-9._ -]+/', '-', (string)$f['name']);
        $body .= '--' . $boundary . $eol;
        $body .= 'Content-Type: ' . $f['mime'] . '; name="' . $name . '"' . $eol;
        $body .= 'Content-Transfer-Encoding: base64' . $eol;
        $body .= 'Content-Disposition: attachment; filename="' . $name . '"' . $eol . $eol;
        $body .= chunk_split(base64_encode((string)$f['content'])) . $eol;
    }

    $body .= '--' . $boundary . '--' . $eol;

    return @mail($to, $subject, $body, implode($eol, $headers), '-f' . MAIL_FROM_ADDRESS);
}

function paperwork_rows(): array
{
    files_ensure_schema();
    return db()->query("SELECT * FROM zs_files WHERE owner_type = 'paperwork' ORDER BY created_at")->fetchAll();
}

// ---------------------------------------------------------------- routes
switch (action()) {

    case 'send': {
        email_require_auth();

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            json_error(405, 'POST required.');
        }

        $in = input();

        $to = strtolower(trim((string)($in['to'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            json_error(400, 'A valid client email address is required.');
        }

        // The front end renders the document to PDF in the browser (the
        // certificate uses flexbox, which server-side PHP PDF libraries
        // can't lay out) and posts it here base64-encoded.
        $pdfB64 = (string)($in['pdfBase64'] ?? '');
        $html   = (string)($in['html'] ?? '');

        if ($pdfB64 !== '') {
            $attachment = base64_decode($pdfB64, true);
            if ($attachment === false || $attachment === '') {
                json_error(400, 'The attached document could not be decoded.');
            }
            if (strncmp($attachment, '%PDF', 4) !== 0) {
                json_error(400, 'The attached document is not a valid PDF.');
            }
            $attachMime = 'application/pdf';
        } elseif ($html !== '') {
            $attachment = $html;
            $attachMime = 'text/html';
        } else {
            json_error(400, 'No document was supplied to send.');
        }

        if (strlen($attachment) > MAX_ATTACH_BYTES) {
            json_error(413, 'That document is too large to email. Try removing some photos.');
        }

        $kind    = (string)($in['kind'] ?? 'certificate');
        $certNo  = trim((string)($in['certNumber'] ?? ''));
        $client  = trim((string)($in['clientName'] ?? ''));
        $site    = trim((string)($in['siteAddress'] ?? ''));
        $nextDue = trim((string)($in['nextTestDue'] ?? ''));
        $note    = trim((string)($in['message'] ?? ''));

        $labels = [
            'certificate' => 'Test and Tag Compliance Certificate',
            'record'      => 'Test and Tag Job Record',
            'generator'   => 'Generator Inspection Report',
        ];
        $label = $labels[$kind] ?? $labels['certificate'];

        $subject = (string)($in['subject'] ?? '')
            ?: ($label . ($certNo !== '' ? ' - ' . $certNo : '') . ' - ZoltanStudios');

        // Filename the client sees. Keep it descriptive; they may keep it for years.
        $filename = trim((string)($in['filename'] ?? ''));
        if ($filename === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', $client !== '' ? $client : 'client');
            $ext = $attachMime === 'application/pdf' ? '.pdf' : '.html';
            $filename = strtolower(trim((string)$kind, '-')) . '-'
                      . ($certNo !== '' ? $certNo . '-' : '')
                      . trim((string)$safe, '-') . $ext;
        }

        // Body. email_template() gives the same styling as the portal's other
        // mail, so this looks like it came from the same business.
        $intro = '<p>Hi' . ($client !== '' ? ' ' . htmlspecialchars($client, ENT_QUOTES) : '') . ',</p>'
               . '<p>Your ' . htmlspecialchars(strtolower($label), ENT_QUOTES)
               . ' is attached to this email.</p>';

        $facts = '<ul style="line-height:1.7">';
        if ($certNo !== '')  $facts .= '<li><strong>Certificate number:</strong> ' . htmlspecialchars($certNo, ENT_QUOTES) . '</li>';
        if ($site !== '')    $facts .= '<li><strong>Site:</strong> ' . htmlspecialchars($site, ENT_QUOTES) . '</li>';
        if ($nextDue !== '') $facts .= '<li><strong>Next test due:</strong> ' . htmlspecialchars($nextDue, ENT_QUOTES) . '</li>';
        $facts .= '</ul>';

        $sum = is_array($in['summary'] ?? null) ? $in['summary'] : null;
        if ($sum && (int)($sum['items'] ?? 0) > 0) {
            $failed = (int)($sum['failed'] ?? 0);
            $facts .= '<table style="border-collapse:collapse;font-size:14px;margin:6px 0 12px">'
                . '<tr><td style="padding:3px 14px 3px 0">Items tested</td><td><strong>' . (int)$sum['items'] . '</strong></td></tr>'
                . '<tr><td style="padding:3px 14px 3px 0">Passed</td><td><strong style="color:#15803D">' . (int)($sum['passed'] ?? 0) . '</strong></td></tr>'
                . '<tr><td style="padding:3px 14px 3px 0">Failed / tagged out</td><td><strong style="color:' . ($failed ? '#B91C1C' : '#15803D') . '">' . $failed . '</strong></td></tr>'
                . '</table>'
                . ($failed ? '<p>Failed items have been tagged out of service and must not be used until repaired or replaced. Ask us for a repair quote.</p>'
                           : '<p>Everything tested passed. Your site is compliant until the next test date above.</p>');
        }
        if (!empty($in['paperwork'])) {
            $facts .= '<p style="font-size:13px;color:#475569">Also attached: our public liability insurance and qualifications, for your records.</p>';
        }

        $custom = $note !== ''
            ? '<p>' . nl2br(htmlspecialchars($note, ENT_QUOTES)) . '</p>'
            : '';

        $siteUrl = rtrim(defined('SITE_URL') ? SITE_URL : 'https://zoltanstudios.au', '/');
        $portalUrl = $siteUrl . '/certificate.html';

        $outro = '<p>The attached PDF can be opened, printed or filed as-is. '
               . 'Keep it with your safety records.</p>'
               . '<p style="margin-top:10px"><strong>Need another copy later?</strong><br />'
               . 'Download it any time at <a href="' . htmlspecialchars($portalUrl, ENT_QUOTES) . '">'
               . htmlspecialchars($portalUrl, ENT_QUOTES) . '</a> using your email address and the certificate number above.</p>'
               . '<p style="margin-top:14px">Any questions, just reply to this email.</p>';

        $bodyHtml = function_exists('email_template')
            ? email_template($label, $intro . $facts . $custom . $outro, '', '')
            : ('<div style="font-family:Arial,sans-serif;font-size:14px;color:#1e293b">'
               . $intro . $facts . $custom . $outro . '</div>');

        $files = [['name' => $filename, 'content' => $attachment, 'mime' => $attachMime]];
        if (!empty($in['paperwork'])) {
            $size = strlen($attachment);
            foreach (paperwork_rows() as $r) {
                $path = files_dir() . '/' . $r['filename'];
                if (!is_file($path)) continue;
                $size += (int)$r['bytes'];
                if ($size > MAX_ATTACH_BYTES * 2) break;      // keep the whole email under ~8 MB
                $files[] = ['name' => $r['note'], 'content' => (string)file_get_contents($path), 'mime' => $r['mime']];
            }
        }
        $ok = send_mail_with_attachments($to, $subject, $bodyHtml, $files);
        if (!$ok) {
            json_error(500, 'The server could not send that email. Check the mail settings in cPanel.');
        }

        json_ok(['to' => $to, 'subject' => $subject, 'filename' => $filename]);
        break;
    }

    // ------------------------------------------------ paperwork pack
    case 'paperwork_list': {
        email_require_auth();
        json_ok(['docs' => array_map(function ($r) {
            return ['id' => $r['id'], 'name' => $r['note'], 'bytes' => (int)$r['bytes'], 'mime' => $r['mime'], 'addedAt' => $r['created_at']];
        }, paperwork_rows())]);
        break;
    }

    case 'paperwork_save': {
        email_require_auth();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        $in = input();
        $name = trim((string)($in['name'] ?? ''));
        $data = (string)($in['dataUrl'] ?? '');
        if (!preg_match('#^data:(application/pdf|image/png|image/jpeg);base64,#', $data, $m)) json_error(400, 'Add a PDF, JPG or PNG.');
        $raw = base64_decode(substr($data, strpos($data, ',') + 1), true);
        if ($raw === false || $raw === '') json_error(400, 'That file could not be read.');
        if (strlen($raw) > 3000000) json_error(413, 'That file is over 3 MB. Save a smaller copy and try again.');
        $mime = $m[1];
        if ($mime === 'application/pdf' && strncmp($raw, '%PDF', 4) !== 0) json_error(400, 'That isn\'t a valid PDF.');
        if ($mime !== 'application/pdf' && @getimagesizefromstring($raw) === false) json_error(400, 'That isn\'t a valid image.');
        if (count(paperwork_rows()) >= 6) json_error(400, 'The pack holds up to 6 documents. Remove one first.');
        $ext = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime];
        $base = trim(preg_replace('/[^A-Za-z0-9 ._-]+/', '', preg_replace('/\.(pdf|png|jpe?g)$/i', '', $name))) ?: 'document';
        $id = new_id();
        $file = $id . '.' . $ext;
        if (@file_put_contents(files_dir() . '/' . $file, $raw) === false) json_error(500, 'Could not store the file on the server.');
        files_ensure_schema();
        db()->prepare('INSERT INTO zs_files (id, owner_type, owner_id, owner_ref, kind, note, filename, mime, bytes, created_at, version, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, 'paperwork', 'pack', '', 'document', mb_substr($base, 0, 80) . '.' . $ext, $file, $mime, strlen($raw), now(), $id, now()]);
        json_ok(['id' => $id]);
        break;
    }

    case 'paperwork_delete': {
        email_require_auth();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_error(405, 'POST required.');
        $id = (string)(input()['id'] ?? '');
        foreach (paperwork_rows() as $r) {
            if ($r['id'] !== $id) continue;
            @unlink(files_dir() . '/' . $r['filename']);
            db()->prepare('DELETE FROM zs_files WHERE id = ?')->execute([$id]);
            json_ok(['deleted' => $id]);
        }
        json_error(404, 'Document not found.');
        break;
    }

    default:
        json_error(400, 'Unknown action.');
}
