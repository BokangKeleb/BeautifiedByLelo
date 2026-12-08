<?php
/* SMTP acceptance is distinct from delivery to a recipient's inbox. */

const AUTOMATED_EMAIL_DISCLAIMER = 'DO NOT REPLY: This email address is not monitored. Please sign in to the BBL website to view and reply to messages.';

function automated_email_body(string $body): string
{
    // Queueing and transport both call this; repeated processing stays identical.
    $body = trim(str_replace(AUTOMATED_EMAIL_DISCLAIMER, '', $body));
    return ($body !== '' ? $body . "\n\n" : '') . AUTOMATED_EMAIL_DISCLAIMER . "\n";
}

function mail_log_error(string $message): void
{
    // Logging must never turn a saved payment/message into a failed request.
    try {
        $dir = __DIR__ . '/../storage';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Email error log directory is unavailable.');
        }
        $line = '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["\r", "\n"], ' ', $message) . "\n";
        if (@file_put_contents($dir . '/mail-errors.log', $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Could not write the email error log.');
        }
    } catch (Throwable $ignored) {
        try {
            @error_log('Email logging unavailable: ' . str_replace(["\r", "\n"], ' ', $message));
        } catch (Throwable $ignoredFallback) {
            // The configured PHP error handler may also reject logging.
        }
    }
}

function smtp_read($fp): array
{
    $text = '';
    $replyCode = null;
    while (($line = @fgets($fp, 8192)) !== false) {
        $text .= $line;
        // A partial line or an unfinished multiline response is not acceptance.
        if (strlen($text) > 65536 || !str_ends_with($line, "\r\n")
            || !preg_match('/^([2-5][0-9]{2})(?:([ -])[^\r\n]*)?\r\n$/D', $line, $match)) {
            return [0, trim($text)];
        }
        $code = (int) $match[1];
        if ($replyCode !== null && $code !== $replyCode) {
            return [0, trim($text)];
        }
        $replyCode = $code;
        if (($match[2] ?? ' ') === ' ') {
            return [$code, trim($text)];
        }
    }
    return [0, trim($text)];
}

function smtp_write($fp, string $data): void
{
    $offset = 0;
    while ($offset < strlen($data)) {
        $written = @fwrite($fp, substr($data, $offset));
        if ($written === false || $written === 0) {
            throw new RuntimeException('The SMTP connection closed while writing.');
        }
        $offset += $written;
        if (stream_get_meta_data($fp)['timed_out'] ?? false) {
            throw new RuntimeException('The SMTP connection timed out while writing.');
        }
    }
}

function smtp_cmd($fp, string $command, array $okCodes): array
{
    smtp_write($fp, $command . "\r\n");
    [$code, $text] = smtp_read($fp);
    if (!in_array($code, $okCodes, true)) {
        // A server may echo an AUTH value; never include its response in logs.
        $step = preg_match('/^(EHLO|STARTTLS|MAIL FROM|RCPT TO|DATA)/i', $command, $m) ? strtoupper($m[1]) : 'authentication';
        throw new RuntimeException('SMTP rejected the ' . $step . ' step (response ' . $code . ').');
    }
    return [$code, $text];
}

/* Boolean compatibility for old callers; $outcome records the transport state. */
function smtp_send(array $smtp, string $fromEmail, string $fromName, string $to, string $subject, string $body, ?string $replyTo, ?string $messageId = null, ?array &$outcome = null): bool
{
    $outcome = ['status' => 'failed', 'error' => null];
    $host = trim((string) ($smtp['host'] ?? ''));
    $port = (int) ($smtp['port'] ?? 465);
    $secure = strtolower((string) ($smtp['secure'] ?? 'ssl'));
    $user = (string) ($smtp['user'] ?? '');
    $pass = (string) ($smtp['pass'] ?? '');
    $fp = null;
    $dataStarted = false;
    $explicitRejection = false;

    try {
        if ($host === '' || preg_match('/[\r\n\/]/', $host)) {
            throw new RuntimeException('Set a valid smtp.host in includes/config.local.php.');
        }
        if ($port < 1 || $port > 65535 || !in_array($secure, ['', 'ssl', 'tls'], true)) {
            throw new RuntimeException('Set a valid smtp.port and smtp.secure (ssl, tls, or empty).');
        }
        if (($user !== '' && $pass === '') || ($user === '' && $pass !== '')) {
            throw new RuntimeException('Both smtp.user and smtp.pass are required for SMTP authentication.');
        }
        if (!filter_var($fromEmail, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid sender and recipient email address are required.');
        }
        if (!function_exists('stream_socket_client')) {
            throw new RuntimeException('SMTP sockets are disabled in this PHP runtime.');
        }
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => ($smtp['verify_cert'] ?? true) !== false,
            'verify_peer_name' => ($smtp['verify_cert'] ?? true) !== false,
        ]]);
        $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $fp = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            throw new RuntimeException('Could not connect to the configured SMTP server (' . $errno . ').');
        }
        stream_set_timeout($fp, 12);
        [$code] = smtp_read($fp);
        if ($code !== 220) {
            throw new RuntimeException('The SMTP server did not provide a valid greeting.');
        }
        $helo = preg_replace('/[^a-z0-9.-]/i', '', $_SERVER['SERVER_NAME'] ?? 'localhost') ?: 'localhost';
        smtp_cmd($fp, 'EHLO ' . $helo, [250]);
        if ($secure === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Could not establish SMTP TLS encryption.');
            }
            smtp_cmd($fp, 'EHLO ' . $helo, [250]);
        }
        if ($user !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', [334]);
            smtp_cmd($fp, base64_encode($user), [334]);
            smtp_cmd($fp, base64_encode($pass), [235]);
        }
        smtp_cmd($fp, 'MAIL FROM:<' . $fromEmail . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);

        $domain = substr(strrchr($fromEmail, '@') ?: '@localhost', 1);
        $messageId = $messageId ?: '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        if (!preg_match('/^<[a-z0-9._+-]+@[a-z0-9.-]+>$/i', $messageId)) {
            throw new RuntimeException('The email Message-ID is invalid.');
        }
        $fromName = str_replace(["\r", "\n"], ' ', $fromName);
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $headers = [
            'Date: ' . date('r'),
            'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $fromEmail . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: ' . $messageId,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }
        $wire = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode(automated_email_body($body)), 76, "\r\n") . "\r\n.\r\n";
        $dataStarted = true;
        smtp_write($fp, $wire);
        [$code] = smtp_read($fp);
        if ($code !== 250) {
            $explicitRejection = $code >= 400 && $code <= 599;
            throw new RuntimeException($explicitRejection
                ? 'The SMTP server rejected the email after DATA (response ' . $code . ').'
                : 'The SMTP acceptance response was lost after DATA; delivery is uncertain.');
        }
        $outcome = ['status' => 'accepted', 'error' => null];
        // Once DATA was accepted, a failure while disconnecting cannot undo it.
        try { @fwrite($fp, "QUIT\r\n"); } catch (Throwable $ignored) {}
        try { @fclose($fp); } catch (Throwable $ignored) {}
        return true;
    } catch (Throwable $ex) {
        if (is_resource($fp)) {
            try { @fclose($fp); } catch (Throwable $ignored) {}
        }
        $outcome = ['status' => ($dataStarted && !$explicitRejection) ? 'uncertain' : 'failed', 'error' => $ex->getMessage()];
        mail_log_error('SMTP ' . $outcome['status'] . ': ' . $ex->getMessage());
        return false;
    }
}
