<?php
// ============================================================
// Minimal mailer - no Composer, no PHPMailer.
// Uses authenticated SMTP when SMTP_ENABLED is true,
// otherwise falls back to PHP mail().
// ============================================================

declare(strict_types=1);

function send_mail(string $to, string $subject, string $htmlBody, string $textBody = ''): bool
{
    if ($textBody === '') {
        $textBody = trim(html_entity_decode(strip_tags(
            preg_replace('/<br\s*\/?>/i', "\n", $htmlBody)
        )));
    }

    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $boundary = 'zs_' . bin2hex(random_bytes(12));
    $body = "--$boundary\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $textBody . "\r\n\r\n"
        . "--$boundary\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n\r\n"
        . $htmlBody . "\r\n\r\n"
        . "--$boundary--\r\n";

    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';

    if (!SMTP_ENABLED) {
        $headers = "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n"
            . 'From: ' . SMTP_FROM_NAME . ' <' . SMTP_FROM . ">\r\n"
            . 'Reply-To: ' . SMTP_FROM . "\r\n";
        return @mail($to, $encodedSubject, $body, $headers);
    }

    return smtp_send($to, $encodedSubject, $body, $boundary);
}

function smtp_send(string $to, string $encodedSubject, string $body, string $boundary): bool
{
    $host = SMTP_SECURE === 'ssl' ? 'ssl://' . SMTP_HOST : SMTP_HOST;
    $fp = @fsockopen($host, SMTP_PORT, $errno, $errstr, 15);
    if (!$fp) {
        error_log("[portal-mail] connect failed: $errstr ($errno)");
        return false;
    }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $data = '';
        while ($line = fgets($fp, 515)) {
            $data .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $data;
    };
    $cmd = function (string $c, string $expect) use ($fp, $read): bool {
        if ($c !== '') {
            fwrite($fp, $c . "\r\n");
        }
        $resp = $read();
        if (strncmp($resp, $expect, strlen($expect)) !== 0) {
            error_log("[portal-mail] expected $expect got: " . trim($resp));
            return false;
        }
        return true;
    };

    $ok = $cmd('', '220')
        && $cmd('EHLO ' . parse_url(SITE_URL, PHP_URL_HOST), '250');

    if ($ok && SMTP_SECURE === 'tls') {
        $ok = $cmd('STARTTLS', '220')
            && stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
            && $cmd('EHLO ' . parse_url(SITE_URL, PHP_URL_HOST), '250');
    }

    $ok = $ok
        && $cmd('AUTH LOGIN', '334')
        && $cmd(base64_encode(SMTP_USER), '334')
        && $cmd(base64_encode(SMTP_PASS), '235')
        && $cmd('MAIL FROM:<' . SMTP_FROM . '>', '250')
        && $cmd('RCPT TO:<' . $to . '>', '250')
        && $cmd('DATA', '354');

    if ($ok) {
        $headers = 'From: ' . SMTP_FROM_NAME . ' <' . SMTP_FROM . ">\r\n"
            . "To: <$to>\r\n"
            . "Subject: $encodedSubject\r\n"
            . 'Date: ' . date('r') . "\r\n"
            . 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . parse_url(SITE_URL, PHP_URL_HOST) . ">\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n";

        // Dot-stuffing per RFC 5321
        $payload = preg_replace('/^\./m', '..', $headers . $body);
        fwrite($fp, $payload . "\r\n.\r\n");
        $ok = $cmd('', '250');
    }

    @fwrite($fp, "QUIT\r\n");
    @fclose($fp);
    return $ok;
}

function email_template(string $heading, string $bodyHtml, string $ctaText = '', string $ctaUrl = ''): string
{
    $cta = '';
    if ($ctaText !== '' && $ctaUrl !== '') {
        $cta = '<p style="margin:28px 0;"><a href="' . htmlspecialchars($ctaUrl, ENT_QUOTES) . '" '
            . 'style="background:#1A2B47;color:#ffffff;text-decoration:none;padding:12px 26px;'
            . 'border-radius:8px;font-weight:700;display:inline-block;">'
            . htmlspecialchars($ctaText, ENT_QUOTES) . '</a></p>';
    }

    return '<!DOCTYPE html><html><body style="margin:0;padding:24px;background:#F8F9FB;'
        . 'font-family:Segoe UI,Helvetica,Arial,sans-serif;color:#1A2B47;">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #DDE3ED;'
        . 'border-radius:12px;padding:32px;">'
        . '<h1 style="margin:0 0 16px;font-size:20px;">' . htmlspecialchars($heading, ENT_QUOTES) . '</h1>'
        . '<div style="font-size:15px;line-height:1.6;">' . $bodyHtml . '</div>'
        . $cta
        . '<hr style="border:none;border-top:1px solid #DDE3ED;margin:28px 0 14px;">'
        . '<p style="font-size:11px;color:#6B7794;margin:0;">ZoltanStudios &middot; '
        . ADMIN_EMAIL . ' &middot; Melbourne, Victoria<br>ABN: 56 246 826 225</p>'
        . '</div></body></html>';
}
