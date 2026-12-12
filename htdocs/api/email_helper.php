<?php
require_once __DIR__ . '/../app_bootstrap.php';

function appBaseUrl(): string {
    if (defined('APP_BASE_URL') && '' !== trim((string)APP_BASE_URL)) {
        $configured = rtrim(trim((string)APP_BASE_URL), '/');
        if (filter_var($configured, FILTER_VALIDATE_URL) && in_array(parse_url($configured, PHP_URL_SCHEME), ['https', 'http'], true)) {
            return $configured;
        }
    }

    // SERVER_NAME is preferred over the untrusted Host header to prevent host-header injection in emails.
    $host = strtolower(trim((string)($_SERVER['SERVER_NAME'] ?? '')));
    $host = preg_replace('/:\\d+$/', '', $host) ?: '';
    if ('' === $host || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host)) {
        return '';
    }

    $scheme = (!empty($_SERVER['HTTPS']) && 'off' !== strtolower((string)$_SERVER['HTTPS'])) ? 'https' : 'http';
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = rtrim(dirname(dirname($script)), '/');
    if ('.' === $basePath || '/' === $basePath) $basePath = '';
    return $scheme . '://' . $host . $basePath;
}

function smtpConfigured(): bool {
    return '' !== trim(SMTP_HOST) && '' !== trim(SMTP_USER) && '' !== trim(SMTP_PASS) && '' !== trim(SMTP_FROM_EMAIL);
}


function emailDailySendLimit(): int {
    if (defined('EMAIL_DAILY_SEND_LIMIT')) {
        return max(1, (int)constant('EMAIL_DAILY_SEND_LIMIT'));
    }
    return 500;
}

function emailWarningThreshold(): int {
    if (defined('EMAIL_WARNING_THRESHOLD')) {
        return max(1, min(emailDailySendLimit(), (int)constant('EMAIL_WARNING_THRESHOLD')));
    }
    return min(emailDailySendLimit(), 350);
}

function emailCriticalThreshold(): int {
    if (defined('EMAIL_CRITICAL_THRESHOLD')) {
        return max(emailWarningThreshold(), min(emailDailySendLimit(), (int)constant('EMAIL_CRITICAL_THRESHOLD')));
    }
    return min(emailDailySendLimit(), 450);
}

function ensureEmailDeliveryLogTable(PDO $dbh): void {
    static $ready = false;
    if ($ready) return;
    $dbh->exec(
        "CREATE TABLE IF NOT EXISTS email_delivery_log (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            status ENUM('sent','failed') NOT NULL,
            recipient_hash CHAR(64) NOT NULL,
            recipient_domain VARCHAR(190) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_email_delivery_created_status (created_at, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

function recordEmailDelivery(string $recipient, bool $success): void {
    try {
        $dbh = getDb();
        ensureEmailDeliveryLogTable($dbh);
        $normalized = strtolower(trim($recipient));
        $at = strrpos($normalized, '@');
        $domain = false === $at ? null : substr($normalized, $at + 1);
        $stmt = $dbh->prepare(
            'INSERT INTO email_delivery_log (status, recipient_hash, recipient_domain)
             VALUES (:status, :recipient_hash, :recipient_domain)'
        );
        $stmt->execute([
            ':status' => $success ? 'sent' : 'failed',
            ':recipient_hash' => hash('sha256', $normalized),
            ':recipient_domain' => $domain,
        ]);

        if (1 === random_int(1, 100)) {
            $dbh->exec("DELETE FROM email_delivery_log WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 90 DAY)");
        }
    } catch (Throwable $e) {
        error_log('Email delivery logging failed: ' . $e->getMessage());
    }
}

function emailUsageSummary(PDO $dbh): array {
    $limit = emailDailySendLimit();
    $warning = emailWarningThreshold();
    $critical = emailCriticalThreshold();
    $summary = [
        'available' => true,
        'window_hours' => 24,
        'sent_24h' => 0,
        'failed_24h' => 0,
        'limit' => $limit,
        'warning_threshold' => $warning,
        'critical_threshold' => $critical,
        'remaining' => $limit,
        'percent' => 0,
        'level' => 'normal',
        'tracking_started_at' => null,
        'last_sent_at' => null,
    ];

    try {
        ensureEmailDeliveryLogTable($dbh);
        $row = $dbh->query(
            "SELECT
                COALESCE(SUM(CASE WHEN status = 'sent' AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END), 0) AS sent_24h,
                COALESCE(SUM(CASE WHEN status = 'failed' AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END), 0) AS failed_24h,
                MIN(created_at) AS tracking_started_at,
                MAX(CASE WHEN status = 'sent' THEN created_at ELSE NULL END) AS last_sent_at
             FROM email_delivery_log"
        )->fetch();
        if ($row) {
            $summary['sent_24h'] = (int)($row['sent_24h'] ?? 0);
            $summary['failed_24h'] = (int)($row['failed_24h'] ?? 0);
            $summary['tracking_started_at'] = $row['tracking_started_at'] ?: null;
            $summary['last_sent_at'] = $row['last_sent_at'] ?: null;
        }
    } catch (Throwable $e) {
        error_log('Email usage summary failed: ' . $e->getMessage());
        $summary['available'] = false;
        return $summary;
    }

    $sent = (int)$summary['sent_24h'];
    $summary['remaining'] = max(0, $limit - $sent);
    $summary['percent'] = min(100, (int)round(($sent / max(1, $limit)) * 100));
    if ($sent >= $critical) {
        $summary['level'] = 'critical';
    } elseif ($sent >= $warning) {
        $summary['level'] = 'warning';
    }
    return $summary;
}

function mailFromAddress(): string {
    if ('' !== trim(SMTP_FROM_EMAIL)) {
        return trim(SMTP_FROM_EMAIL);
    }

    $host = parse_url(appBaseUrl(), PHP_URL_HOST) ?: '';
    if ('' === $host || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $host)) {
        return 'noreply@example.com';
    }

    return 'noreply@' . strtolower($host);
}

function encodeMailSubject(string $subject): string {
    return '=?UTF-8?B?' . base64_encode($subject) . '?=';
}

function passwordResetEmailHtml(string $username, string $code): string {
    $safeName = htmlspecialchars($username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeAppName = htmlspecialchars(APP_NAME, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    return '<!doctype html>'
        . '<html lang="he" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"></head>'
        . '<body style="margin:0;padding:0;background:#f6f8fa;color:#24292f;font-family:Arial,Helvetica,sans-serif;direction:rtl;text-align:right">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f6f8fa"><tr><td style="padding:32px 16px">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #d0d7de;border-radius:12px">'
        . '<tr><td style="padding:32px 32px 24px;border-bottom:1px solid #d8dee4"><p style="margin:0;color:#57606a;font-size:14px;line-height:20px">' . $safeAppName . '</p>'
        . '<h1 style="margin:8px 0 0;color:#24292f;font-size:24px;line-height:32px;font-weight:600">אימות שינוי הסיסמה</h1></td></tr>'
        . '<tr><td style="padding:28px 32px 32px"><p style="margin:0 0 16px;font-size:16px;line-height:24px">שלום ' . $safeName . ',</p>'
        . '<p style="margin:0 0 24px;font-size:16px;line-height:24px">התקבלה בקשה לשינוי הסיסמה. כדי להמשיך, יש להזין את קוד האימות הבא באתר:</p>'
        . '<div dir="ltr" aria-label="קוד אימות" style="margin:0 0 24px;padding:16px 20px;background:#f6f8fa;border:1px solid #d0d7de;border-radius:8px;color:#24292f;font-family:Consolas,Monaco,monospace;font-size:30px;font-weight:700;letter-spacing:8px;line-height:36px;text-align:center">' . $safeCode . '</div>'
        . '<p style="margin:0 0 16px;color:#57606a;font-size:14px;line-height:21px">הקוד תקף ל-' . (int)PASSWORD_RESET_TTL_MINUTES . ' דקות. לאחר 3 ניסיונות שגויים יישלח קוד חדש.</p>'
        . '<p style="margin:0;color:#57606a;font-size:14px;line-height:21px">אם לא ביקשת לשנות סיסמה, אפשר להתעלם מהודעה זו.</p>'
        . '</td></tr></table>'
        . '<p style="max-width:560px;margin:18px auto 0;color:#57606a;font-size:12px;line-height:18px;text-align:center">הודעה אוטומטית מ-' . $safeAppName . '</p>'
        . '</td></tr></table></body></html>';
}

function smtpReadResponse($socket): array {
    $lines = [];
    $code = null;

    while (!feof($socket)) {
        $line = fgets($socket, 515);
        if (false === $line) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3})([ -])/', $line, $matches)) {
            $code = (int)$matches[1];
            if (' ' === $matches[2]) {
                break;
            }
        }
    }

    return [$code, implode("\n", $lines)];
}

function smtpWriteCommand($socket, string $command): void {
    fwrite($socket, $command . "\r\n");
}

/**
 * Verify that the configured SMTP account can establish TLS and authenticate.
 * This deliberately stops before MAIL FROM, so a diagnostics scan never sends
 * an email or changes mailbox data.
 */
function smtpAuthenticateForDiagnostics(): array {
    if (!smtpConfigured()) {
        return ['status' => 'critical', 'stage' => 'configuration', 'smtp_code' => null, 'port' => defined('SMTP_PORT') ? (int)SMTP_PORT : 0, 'encryption' => defined('SMTP_ENCRYPTION') ? strtolower(trim((string)SMTP_ENCRYPTION)) : '', 'password_has_whitespace' => false];
    }

    $host = trim(SMTP_HOST);
    $port = (int)SMTP_PORT;
    $encryption = strtolower(trim(SMTP_ENCRYPTION));
    $useSsl = in_array($encryption, ['ssl', 'smtps'], true);
    $useStartTls = in_array($encryption, ['tls', 'starttls'], true);
    $passHasWhitespace = (bool)preg_match('/\s/', (string)SMTP_PASS);
    $base = [
        'port' => $port,
        'encryption' => $encryption,
        'password_has_whitespace' => $passHasWhitespace,
    ];
    if ('' === $host || $port < 1 || $port > 65535 || (!$useSsl && !$useStartTls)) {
        return $base + ['status' => 'critical', 'stage' => 'configuration', 'smtp_code' => null];
    }

    $remote = ($useSsl ? 'ssl://' : '') . $host . ':' . $port;
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'SNI_enabled' => true,
        'allow_self_signed' => false,
    ]]);
    $socket = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        error_log('SMTP diagnostics connection failed');
        return $base + ['status' => 'critical', 'stage' => 'connection', 'smtp_code' => null];
    }

    stream_set_timeout($socket, 12);
    $stage = 'greeting';
    try {
        [$code] = smtpReadResponse($socket);
        if (220 !== $code) return $base + ['status' => 'critical', 'stage' => $stage, 'smtp_code' => $code];

        $hostname = parse_url(appBaseUrl(), PHP_URL_HOST) ?: 'localhost';
        smtpWriteCommand($socket, 'EHLO ' . $hostname);
        [$code] = smtpReadResponse($socket);
        if (250 !== $code) return $base + ['status' => 'critical', 'stage' => 'ehlo', 'smtp_code' => $code];

        if ($useStartTls) {
            smtpWriteCommand($socket, 'STARTTLS');
            [$code] = smtpReadResponse($socket);
            if (220 !== $code || !stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return $base + ['status' => 'critical', 'stage' => 'tls', 'smtp_code' => $code];
            }
            smtpWriteCommand($socket, 'EHLO ' . $hostname);
            [$code] = smtpReadResponse($socket);
            if (250 !== $code) return $base + ['status' => 'critical', 'stage' => 'ehlo_after_tls', 'smtp_code' => $code];
        }

        smtpWriteCommand($socket, 'AUTH LOGIN');
        [$code] = smtpReadResponse($socket);
        if (334 === $code) {
            smtpWriteCommand($socket, base64_encode(SMTP_USER));
            [$code] = smtpReadResponse($socket);
            if (334 !== $code) return $base + ['status' => 'critical', 'stage' => 'username', 'smtp_code' => $code];
            smtpWriteCommand($socket, base64_encode(SMTP_PASS));
            [$code] = smtpReadResponse($socket);
            return $base + ['status' => 235 === $code ? 'pass' : 'critical', 'stage' => 235 === $code ? 'authenticated' : 'password', 'smtp_code' => $code];
        }
        smtpWriteCommand($socket, 'AUTH PLAIN ' . base64_encode("\0" . SMTP_USER . "\0" . SMTP_PASS));
        [$code] = smtpReadResponse($socket);
        return $base + ['status' => 235 === $code ? 'pass' : 'critical', 'stage' => 235 === $code ? 'authenticated' : 'password', 'smtp_code' => $code];
    } catch (Throwable $e) {
        error_log('SMTP diagnostics check failed');
        return $base + ['status' => 'critical', 'stage' => $stage, 'smtp_code' => null];
    } finally {
        @smtpWriteCommand($socket, 'QUIT');
        @fclose($socket);
    }
}

function logEmailFailure(string $reason): void {
    error_log($reason);
    if (function_exists('logSystemEvent')) {
        try {
            logSystemEvent(getDb(), 'email_error', $reason, '/api/email');
        } catch (Throwable $ignored) {
        }
    }
}

function smtpSendMessage(
    string $to,
    string $subject,
    string $textBody,
    string $htmlBody
): bool {
    if (!smtpConfigured()) {
        logEmailFailure('SMTP is not configured');
        return false;
    }

    $host = trim(SMTP_HOST);
    $port = (int)SMTP_PORT;
    $encryption = strtolower(trim(SMTP_ENCRYPTION));
    $useSsl = in_array($encryption, ['ssl', 'smtps'], true);
    $useStartTls = in_array($encryption, ['tls', 'starttls'], true);
    $remote = ($useSsl ? 'ssl://' : '') . $host . ':' . $port;

    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'SNI_enabled' => true,
        'allow_self_signed' => false,
    ]]);
    $socket = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) {
        logEmailFailure('SMTP connect failed (errno ' . (int)$errno . ')');
        return false;
    }

    stream_set_timeout($socket, 15);
    $fail = static function ($sock, string $stage, ?int $code = null): bool {
        logEmailFailure('SMTP failed at ' . $stage . (null !== $code ? ' (code ' . $code . ')' : ''));
        @smtpWriteCommand($sock, 'QUIT');
        @fclose($sock);
        return false;
    };

    [$code] = smtpReadResponse($socket);
    if (220 !== $code) {
        return $fail($socket, 'greeting', $code);
    }

    $hostname = parse_url(appBaseUrl(), PHP_URL_HOST) ?: (string)($_SERVER['SERVER_NAME'] ?? 'localhost');
    smtpWriteCommand($socket, 'EHLO ' . $hostname);
    [$code] = smtpReadResponse($socket);
    if (250 !== $code) {
        smtpWriteCommand($socket, 'HELO ' . $hostname);
        [$code] = smtpReadResponse($socket);
        if (250 !== $code) {
            return $fail($socket, 'ehlo_helo', $code);
        }
    }

    if ($useStartTls) {
        smtpWriteCommand($socket, 'STARTTLS');
        [$code] = smtpReadResponse($socket);
        if (220 !== $code) {
            return $fail($socket, 'starttls', $code);
        }

        if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            return $fail($socket, 'tls_handshake');
        }

        smtpWriteCommand($socket, 'EHLO ' . $hostname);
        [$code] = smtpReadResponse($socket);
        if (250 !== $code) {
            return $fail($socket, 'ehlo_after_tls', $code);
        }
    }

    smtpWriteCommand($socket, 'AUTH LOGIN');
    [$code] = smtpReadResponse($socket);
    if (334 === $code) {
        smtpWriteCommand($socket, base64_encode(SMTP_USER));
        [$code] = smtpReadResponse($socket);
        if (334 !== $code) {
            return $fail($socket, 'auth_login_user', $code);
        }

        smtpWriteCommand($socket, base64_encode(SMTP_PASS));
        [$code] = smtpReadResponse($socket);
        if (235 !== $code) {
            return $fail($socket, 'auth_login_pass', $code);
        }
    } else {
        smtpWriteCommand($socket, 'AUTH PLAIN ' . base64_encode("\0" . SMTP_USER . "\0" . SMTP_PASS));
        [$code] = smtpReadResponse($socket);
        if (235 !== $code) {
            return $fail($socket, 'auth_plain', $code);
        }
    }

    $from = mailFromAddress();
    smtpWriteCommand($socket, 'MAIL FROM:<' . $from . '>');
    [$code] = smtpReadResponse($socket);
    if (250 !== $code) {
        return $fail($socket, 'mail_from', $code);
    }

    smtpWriteCommand($socket, 'RCPT TO:<' . $to . '>');
    [$code] = smtpReadResponse($socket);
    if (250 !== $code && 251 !== $code) {
        return $fail($socket, 'rcpt_to', $code);
    }

    smtpWriteCommand($socket, 'DATA');
    [$code] = smtpReadResponse($socket);
    if (354 !== $code) {
        return $fail($socket, 'data', $code);
    }

    $boundary = 'b_' . bin2hex(random_bytes(12));
    $messageIdHost = parse_url(appBaseUrl(), PHP_URL_HOST) ?: 'localhost';
    $fromName = defined('SMTP_FROM_NAME') && '' !== trim((string)SMTP_FROM_NAME) ? trim((string)SMTP_FROM_NAME) : APP_NAME;
    $fromName = str_replace(["\r", "\n"], '', $fromName);
    $encodedFromName = preg_match('/[^\x20-\x7E]/', $fromName) ? encodeMailSubject($fromName) : $fromName;
    $normalizedText = preg_replace("/\r\n|\r|\n/", "\r\n", $textBody) ?? $textBody;
    $normalizedHtml = preg_replace("/\r\n|\r|\n/", "\r\n", $htmlBody) ?? $htmlBody;
    $encodedText = rtrim(chunk_split(base64_encode($normalizedText), 76, "\r\n"), "\r\n");
    $encodedHtml = rtrim(chunk_split(base64_encode($normalizedHtml), 76, "\r\n"), "\r\n");
    $message = implode("\r\n", [
        'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $messageIdHost . '>',
        'From: ' . $encodedFromName . ' <' . $from . '>',
        'To: <' . $to . '>',
        'Subject: ' . encodeMailSubject($subject),
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        '',
        '--' . $boundary,
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        $encodedText,
        '--' . $boundary,
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        '',
        $encodedHtml,
        '--' . $boundary . '--',
        '',
    ]);

    $lines = explode("\r\n", $message);
    foreach ($lines as $line) {
        if (isset($line[0]) && '.' === $line[0]) {
            $line = '.' . $line;
        }
        fwrite($socket, $line . "\r\n");
    }
    fwrite($socket, ".\r\n");

    [$code] = smtpReadResponse($socket);
    if (250 !== $code) {
        return $fail($socket, 'data_end', $code);
    }
    smtpWriteCommand($socket, 'QUIT');
    fclose($socket);

    return true;
}

function emailDomainCanReceiveMail(string $email): bool {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;

    $separator = strrpos($email, '@');
    $domain = false === $separator ? '' : strtolower(rtrim(substr($email, $separator + 1), '.'));
    if ('' === $domain || strlen($domain) > 253) return false;

    if (function_exists('idn_to_ascii')) {
        $asciiDomain = idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (false === $asciiDomain || '' === $asciiDomain) return false;
        $domain = strtolower($asciiDomain);
    }

    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain)) {
        return false;
    }

    if (!function_exists('getmxrr') || !function_exists('checkdnsrr')) {
        error_log('Email DNS validation is unavailable on this server; falling back to syntax validation');
        return true;
    }

    $mxHosts = [];
    if (@getmxrr($domain, $mxHosts)) {
        foreach ($mxHosts as $mxHost) {
            $mxHost = trim((string)$mxHost);
            if ('' !== $mxHost && '.' !== $mxHost) return true;
        }
        return false;
    }

    // RFC 5321 permits delivery to the domain's address record when no MX exists.
    return @checkdnsrr($domain, 'A') || @checkdnsrr($domain, 'AAAA');
}

function sendAppEmail(string $to, string $subject, string $textBody, string $htmlBody): bool {
    $to = trim($to);
    if (preg_match('/[\r\n]/', $to . $subject) || !emailDomainCanReceiveMail($to)) {
        logEmailFailure('Email recipient or domain validation failed');
        return false;
    }

    if (smtpConfigured()) {
        $sent = smtpSendMessage($to, $subject, $textBody, $htmlBody);
        recordEmailDelivery($to, $sent);
        return $sent;
    }

    logEmailFailure('SMTP is not configured');
    recordEmailDelivery($to, false);
    return false;
}

function sendNotificationEmail(string $to, string $recipientName, string $actorName, string $itemName, string $groupName): bool {
    $subject = 'עדכון בקבוצת הקניות';
    $text = trim(
      "שלום $recipientName,\n\n" .
      $actorName . ' לקח/ה את הפריט "' . $itemName . '" בקבוצה "' . $groupName . '".' . "\n" .
      "אפשר להיכנס לאתר ולראות את שאר העדכונים."
    );

    $html = '<div style="font-family:Arial,sans-serif;direction:rtl;text-align:right;line-height:1.6;color:#0f172a">'
      . '<p>שלום ' . htmlspecialchars($recipientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ',</p>'
      . '<p><strong>' . htmlspecialchars($actorName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong> לקח/ה את הפריט <strong>"' . htmlspecialchars($itemName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"</strong>
      בקבוצה <strong>"' . htmlspecialchars($groupName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"</strong>.</p>'
      . '<p>אפשר להיכנס לאתר ולראות את שאר העדכונים.</p>'
      . '</div>';


    return sendAppEmail($to, $subject, $text, $html);
}

function sendCommentNotificationEmail(string $to, string $recipientName, string $actorName, string $itemName, string $groupName, string $comment): bool {
    $subject = 'הערה חדשה על פריט בקבוצת הקניות';
    $text = trim(
      "שלום $recipientName,\n\n" .
      $actorName . ' הוסיף/ה הערה לפריט "' . $itemName . '" בקבוצה "' . $groupName . '":' . "\n\n" .
      $comment . "\n\n" .
      "אפשר להיכנס לאתר ולראות את שאר העדכונים."
    );

    $html = '<div style="font-family:Arial,sans-serif;direction:rtl;text-align:right;line-height:1.6;color:#0f172a">'
      . '<p>שלום ' . htmlspecialchars($recipientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ',</p>'
      . '<p><strong>' . htmlspecialchars($actorName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</strong> הוסיף/ה הערה לפריט <strong>"' . htmlspecialchars($itemName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"</strong>'
      . ' בקבוצה <strong>"' . htmlspecialchars($groupName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"</strong>:</p>'
      . '<blockquote style="margin:16px 0;padding:12px 16px;border-right:4px solid #cbd5e1;background:#f8fafc;white-space:pre-wrap">'
      . nl2br(htmlspecialchars($comment, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false)
      . '</blockquote>'
      . '<p>אפשר להיכנס לאתר ולראות את שאר העדכונים.</p>'
      . '</div>';

    return sendAppEmail($to, $subject, $text, $html);
}

function sendJoinRequestExpiredEmail(string $to, string $recipientName, string $groupName, string $language = 'he'): bool {
    $lang = strtolower(trim(explode('-', $language)[0] ?? 'he'));
    $name = trim($recipientName) !== '' ? trim($recipientName) : 'SharedCart';
    $group = trim($groupName);
    $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeGroup = htmlspecialchars($group, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    if ('he' === $lang) {
        $subject = 'פג תוקף בקשת ההצטרפות לקבוצה';
        $groupText = '' !== $group ? ' לקבוצה "' . $group . '"' : '';
        $groupHtml = '' !== $group ? ' לקבוצה <strong>"' . $safeGroup . '"</strong>' : '';
        $text = "שלום $name,\n\nבקשת ההצטרפות שלך{$groupText} פגה ונמחקה לאחר שבוע ללא אישור.\nכדי להצטרף, יש לבקש קישור הזמנה חדש ממנהל הקבוצה.";
        $html = '<div style="font-family:Arial,sans-serif;direction:rtl;text-align:right;line-height:1.6;color:#0f172a">'
            . '<p>שלום ' . $safeName . ',</p>'
            . '<p>בקשת ההצטרפות שלך' . $groupHtml . ' פגה ונמחקה לאחר שבוע ללא אישור.</p>'
            . '<p>כדי להצטרף, יש לבקש קישור הזמנה חדש ממנהל הקבוצה.</p>'
            . '</div>';
    } else {
        $subject = 'Your group join request has expired';
        $groupText = '' !== $group ? ' "' . $group . '"' : ' the group';
        $groupHtml = '' !== $group ? ' <strong>"' . $safeGroup . '"</strong>' : ' the group';
        $text = "Hello $name,\n\nYour request to join{$groupText} expired and was removed after 7 days without approval.\nPlease ask a group manager for a new invitation link to join.";
        $html = '<div style="font-family:Arial,sans-serif;direction:ltr;text-align:left;line-height:1.6;color:#0f172a">'
            . '<p>Hello ' . $safeName . ',</p>'
            . '<p>Your request to join' . $groupHtml . ' expired and was removed after 7 days without approval.</p>'
            . '<p>Please ask a group manager for a new invitation link to join.</p>'
            . '</div>';
    }

    return sendAppEmail($to, $subject, $text, $html);
}

function sendEmailNotificationsMigratedEmail(string $to, string $recipientName, array $groupNames = [], string $language = 'he'): bool {
    $lang = strtolower(trim(explode('-', $language)[0] ?? 'he'));
    $name = trim($recipientName) !== '' ? trim($recipientName) : 'SharedCart';
    $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $cleanGroups = array_values(array_filter(array_map(static fn($g): string => trim((string)$g), $groupNames)));

    if ('he' === $lang) {
        $subject = 'עדכון חשוב: התראות במייל הוחלפו בהתראות רגילות';
        $groupText = $cleanGroups ? "\nקבוצות מושפעות: " . implode(', ', $cleanGroups) . "\n" : '';
        $groupHtml = $cleanGroups
            ? '<p><strong>קבוצות מושפעות:</strong> ' . htmlspecialchars(implode(', ', $cleanGroups), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '';
        $text = "שלום $name,\n\n"
            . "רצינו לעדכן אותך שהתראות במייל בסל שיתופי הוחלפו בהתראות רגילות (באפליקציה ובדפדפן).\n"
            . "מעתה תקבל/י התראות רגילות במקום הודעות מייל כאשר משתתפים אחרים מסמנים פריטים כנלקחים."
            . $groupText
            . "\nאפשר לשנות את הגדרת ההתראות בכל עת תחת ניהול קבוצה.";
        $html = '<div style="font-family:Arial,sans-serif;direction:rtl;text-align:right;line-height:1.6;color:#0f172a">'
            . '<p>שלום ' . $safeName . ',</p>'
            . '<p>רצינו לעדכן אותך שהתראות במייל בסל שיתופי הוחלפו <strong>בהתראות רגילות</strong> (באפליקציה ובדפדפן).</p>'
            . '<p>מעתה תקבל/י התראות רגילות במקום הודעות מייל כאשר משתתפים אחרים מסמנים פריטים כנלקחים.</p>'
            . $groupHtml
            . '<p>אפשר לשנות את הגדרת ההתראות בכל עת תחת ניהול קבוצה.</p>'
            . '</div>';
    } else {
        $subject = 'Important update: Email notifications switched to regular notifications';
        $groupText = $cleanGroups ? "\nAffected groups: " . implode(', ', $cleanGroups) . "\n" : '';
        $groupHtml = $cleanGroups
            ? '<p><strong>Affected groups:</strong> ' . htmlspecialchars(implode(', ', $cleanGroups), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>'
            : '';
        $text = "Hello $name,\n\n"
            . "We wanted to let you know that email notifications in SharedCart have been changed to regular notifications (in-app and push notifications).\n"
            . "From now on, you will receive regular notifications instead of emails when another member marks an item as taken."
            . $groupText
            . "\nYou can change this setting at any time under Group Management.";
        $html = '<div style="font-family:Arial,sans-serif;direction:ltr;text-align:left;line-height:1.6;color:#0f172a">'
            . '<p>Hello ' . $safeName . ',</p>'
            . '<p>We wanted to let you know that email notifications in SharedCart have been changed to <strong>regular notifications</strong> (in-app and push notifications).</p>'
            . '<p>From now on, you will receive regular notifications instead of emails when another member marks an item as taken.</p>'
            . $groupHtml
            . '<p>You can change this setting at any time under Group Management.</p>'
            . '</div>';
    }

    return sendAppEmail($to, $subject, $text, $html);
}

function sendAccountDeletionCodeEmail(string $to, string $recipientName, string $code, string $language = 'he'): bool {
    $lang = strtolower(trim(explode('-', $language)[0] ?? 'he'));
    $name = trim($recipientName) !== '' ? trim($recipientName) : 'SharedCart';
    $safeName = htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    if ('he' === $lang) {
        $subject = 'קוד אימות למחיקת חשבון - סל שיתופי';
        $text = "שלום $name,\n\n"
            . "התקבלה בקשה למחיקת החשבון שלך בסל שיתופי.\n"
            . "קוד האימות החד-פעמי שלך הוא: $code\n"
            . "הקוד תקף ל-10 דקות.\n\n"
            . "אם לא ביקשת למחוק את החשבון, ניתן להתעלם מהודעה זו.";
        $html = '<div style="font-family:Arial,sans-serif;direction:rtl;text-align:right;line-height:1.6;color:#0f172a">'
            . '<p>שלום ' . $safeName . ',</p>'
            . '<p>התקבלה בקשה למחיקת החשבון שלך בסל שיתופי.</p>'
            . '<p style="font-size:24px;font-weight:bold;letter-spacing:4px;color:#1b4965;margin:16px 0">' . $safeCode . '</p>'
            . '<p>הקוד תקף ל-10 דקות. אם לא ביקשת למחוק את החשבון, ניתן להתעלם מהודעה זו.</p>'
            . '</div>';
    } else {
        $subject = 'Account deletion verification code - SharedCart';
        $text = "Hello $name,\n\n"
            . "We received a request to permanently delete your SharedCart account.\n"
            . "Your one-time verification code is: $code\n"
            . "This code is valid for 10 minutes.\n\n"
            . "If you did not request this, you can safely ignore this email.";
        $html = '<div style="font-family:Arial,sans-serif;direction:ltr;text-align:left;line-height:1.6;color:#0f172a">'
            . '<p>Hello ' . $safeName . ',</p>'
            . '<p>We received a request to permanently delete your SharedCart account.</p>'
            . '<p style="font-size:24px;font-weight:bold;letter-spacing:4px;color:#1b4965;margin:16px 0">' . $safeCode . '</p>'
            . '<p>This code is valid for 10 minutes. If you did not request this, you can safely ignore this email.</p>'
            . '</div>';
    }

    return sendAppEmail($to, $subject, $text, $html);
}
