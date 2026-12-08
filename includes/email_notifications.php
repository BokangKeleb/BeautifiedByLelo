<?php
/* Durable email jobs. Business records and these jobs share one transaction. */
require_once __DIR__ . '/mailer.php';

function notification_email_schema(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        throw new LogicException('Email schema changes must run outside a business transaction.');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS email_outbox (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        event_key varchar(191) NOT NULL,
        notification_id int DEFAULT NULL,
        recipient varchar(254) NOT NULL,
        subject text NOT NULL,
        body mediumtext NOT NULL,
        path text NOT NULL,
        message_id varchar(255) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'pending',
        attempts int unsigned NOT NULL DEFAULT 0,
        last_error text DEFAULT NULL,
        claimed_at datetime DEFAULT NULL,
        created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        accepted_at datetime DEFAULT NULL,
        completed_at datetime DEFAULT NULL,
        PRIMARY KEY (id),
        UNIQUE KEY email_event_key (event_key),
        KEY email_pending (status, id),
        KEY email_notification (notification_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
}

/* Configured origin only: a forged Host header cannot change an email link. */
function notification_email_url(string $relativePath): string
{
    $cfg = require __DIR__ . '/config.php';
    $site = rtrim(trim((string) ($cfg['payfast']['site_url'] ?? '')), '/');
    $parts = parse_url($site);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\s\x00-\x1F\x7F]/', $site)) {
        throw new RuntimeException('Configure payfast.site_url as the trusted website address for email links.');
    }
    if ($relativePath === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $relativePath)
        || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $relativePath)) {
        throw new InvalidArgumentException('Email notifications require a relative website path.');
    }
    $relative = parse_url($relativePath);
    if ($relative === false || isset($relative['host']) || isset($relative['scheme'])) {
        throw new InvalidArgumentException('The notification website path is invalid.');
    }
    $path = ltrim((string) ($relative['path'] ?? ''), '/');
    if (in_array('..', explode('/', rawurldecode($path)), true)) {
        throw new InvalidArgumentException('The notification website path cannot leave the website.');
    }
    $base = trim(defined('BASE_URL') ? rawurldecode((string) BASE_URL) : '', '/');
    $sitePath = trim(rawurldecode((string) ($parts['path'] ?? '')), '/');
    if ($base !== '' && $sitePath !== $base && !str_ends_with($sitePath, '/' . $base)) {
        $sitePath = trim($sitePath . '/' . $base, '/');
    }
    // Accept application paths created by url() without duplicating BASE_URL.
    $decodedPath = rawurldecode($path);
    if ($base !== '' && str_starts_with($decodedPath, $base . '/')) {
        $path = substr($decodedPath, strlen($base) + 1);
    }
    $encode = static fn(string $value): string => implode('/', array_map('rawurlencode', explode('/', rawurldecode($value))));
    $origin = strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    return $origin . ($sitePath !== '' ? '/' . $encode($sitePath) : '') . '/' . $encode($path)
        . (isset($relative['query']) ? '?' . $relative['query'] : '')
        . (isset($relative['fragment']) ? '#' . $relative['fragment'] : '');
}

function notification_email_queue(PDO $pdo, string $eventKey, string $recipient, string $subject, string $body, string $path, ?int $notificationId = null): int
{
    if ($eventKey === '' || strlen($eventKey) > 191) {
        throw new InvalidArgumentException('A unique email event key of at most 191 bytes is required.');
    }
    // Missing URL/provider settings must not discard the saved website message.
    try {
        $link = notification_email_url($path);
        if (!str_contains($body, $link)) {
            $body = rtrim($body) . "\n\nSign in to the BBL website to view this update:\n" . $link;
        }
    } catch (Throwable $e) {
        mail_log_error('Email queued with a link configuration problem: ' . $e->getMessage());
    }
    $body = automated_email_body($body);
    $cfg = require __DIR__ . '/config.php';
    $domain = substr(strrchr((string) ($cfg['mail_from'] ?? ''), '@') ?: '@bbl.local', 1);
    $domain = preg_replace('/[^a-z0-9.-]/i', '', $domain) ?: 'bbl.local';
    $messageId = '<bbl.' . hash('sha256', $eventKey) . '@' . $domain . '>';
    $stmt = $pdo->prepare('INSERT INTO email_outbox (event_key, notification_id, recipient, subject, body, path, message_id)
        VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)');
    $stmt->execute([$eventKey, $notificationId, trim($recipient), str_replace(["\r", "\n"], ' ', $subject), $body, $path, $messageId]);
    return (int) $pdo->lastInsertId();
}

/* Adds the website notification and its email, once per explicit event key. */
function notification_customer_message(PDO $pdo, int $userId, string $type, string $message, ?string $eventKey = null, ?string $path = null): int
{
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $stmt = $pdo->prepare('SELECT first_name, email FROM users WHERE user_id = ?');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new InvalidArgumentException('The notification recipient does not exist.');
        }
        $path = $path ?? 'account.php#notifications';
        $subject = $type . ' update - Beautified by Lelo';
        $body = 'Hi ' . $user['first_name'] . ",\n\n" . $message;
        $outboxId = null;
        if ($eventKey !== null) {
            // The unique job row serializes two requests for the same event.
            $outboxId = notification_email_queue($pdo, $eventKey, (string) $user['email'], $subject, $body, $path);
            $lock = $pdo->prepare('SELECT notification_id FROM email_outbox WHERE id = ? FOR UPDATE');
            $lock->execute([$outboxId]);
            $existingId = $lock->fetchColumn();
            if ($existingId) {
                if ($ownTransaction) {
                    $pdo->commit();
                }
                return (int) $existingId;
            }
        }
        $pdo->prepare('INSERT INTO notifications (user_id, type, message) VALUES (?, ?, ?)')->execute([$userId, $type, $message]);
        $notificationId = (int) $pdo->lastInsertId();
        if ($outboxId !== null) {
            $pdo->prepare('UPDATE email_outbox SET notification_id = ? WHERE id = ?')->execute([$notificationId, $outboxId]);
        } else {
            notification_email_queue($pdo, 'notification:' . $notificationId, (string) $user['email'], $subject, $body, $path, $notificationId);
        }
        if ($ownTransaction) {
            $pdo->commit();
        }
        return $notificationId;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/* Custom transports receive a job row and return status plus optional error. */
function notification_email_dispatch(PDO $pdo, int $limit = 10, ?callable $transport = null): array
{
    $counts = ['processed' => 0, 'logged' => 0, 'accepted' => 0, 'failed' => 0, 'uncertain' => 0, 'skipped' => false];
    if ($pdo->inTransaction()) {
        $counts['skipped'] = true;
        return $counts;
    }
    try {
        $limit = max(1, min(100, $limit));
        $ids = $pdo->query("SELECT id FROM email_outbox WHERE status = 'pending' ORDER BY id LIMIT " . $limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $claim = $pdo->prepare("UPDATE email_outbox SET status = 'processing', claimed_at = NOW(), attempts = attempts + 1, last_error = NULL WHERE id = ? AND status = 'pending'");
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                continue;
            }
            $stmt = $pdo->prepare('SELECT * FROM email_outbox WHERE id = ?');
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            try {
                if ($transport !== null) {
                    $result = $transport($row);
                } else {
                    require_once __DIR__ . '/security.php';
                    // Validate the trusted address again if configuration was repaired.
                    $link = notification_email_url($row['path']);
                    $body = $row['body'];
                    if (!str_contains($body, $link)) {
                        $body .= "\n\nSign in to view this update:\n" . $link . "\n";
                    }
                    $result = send_mail_result($row['recipient'], $row['subject'], $body, null, $row['message_id']);
                }
                if (!is_array($result) || !in_array($result['status'] ?? '', ['logged', 'accepted', 'failed', 'uncertain'], true)) {
                    $result = ['status' => 'uncertain', 'error' => 'The transport returned an invalid result; review before retrying.'];
                }
            } catch (Throwable $e) {
                // A user-supplied transport may have accepted before throwing.
                $result = ['status' => $transport === null ? 'failed' : 'uncertain', 'error' => $e->getMessage()];
            }
            $status = $result['status'];
            $error = isset($result['error']) ? (string) $result['error'] : null;
            if (in_array($status, ['failed', 'uncertain'], true)) {
                $error = $error ?: 'The email transport did not confirm acceptance.';
                mail_log_error('Outbox #' . $id . ' ' . $status . ': ' . $error);
            }
            // If this write fails, processing is retained, avoiding another send.
            $done = $pdo->prepare("UPDATE email_outbox SET status = ?, last_error = ?, completed_at = NOW(), accepted_at = CASE WHEN ? = 'accepted' THEN NOW() ELSE NULL END WHERE id = ? AND status = 'processing'");
            $done->execute([$status, $error, $status, $id]);
            ++$counts['processed'];
            ++$counts[$status];
        }
    } catch (Throwable $e) {
        mail_log_error('Email dispatcher stopped: ' . $e->getMessage());
    }
    return $counts;
}

/* Only an explicitly rejected/unsent job can be retried automatically safely. */
function notification_email_retry(PDO $pdo, int $id): bool
{
    $stmt = $pdo->prepare("UPDATE email_outbox SET status = 'pending', claimed_at = NULL, completed_at = NULL WHERE id = ? AND status = 'failed'");
    $stmt->execute([$id]);
    return $stmt->rowCount() === 1;
}

function notification_email_register_dispatch(PDO $pdo): void
{
    static $registered = [];
    $key = spl_object_id($pdo);
    if (isset($registered[$key])) {
        return;
    }
    $registered[$key] = true;
    register_shutdown_function(static function () use ($pdo): void {
        // Never commit or roll back a business action on its behalf.
        if (!$pdo->inTransaction()) {
            notification_email_dispatch($pdo);
        }
    });
}
