<?php
/*
 * Login / registration security helpers.
 *
 *   normalise_phone()   checks a South African phone number
 *   password_problems() checks a new password against our rules
 *   throttle_*()        locks logins after repeated failures (stored in the
 *                       database, so clearing cookies does not reset it)
 *   send_mail()         sends (or logs) an email
 */

require_once __DIR__ . "/db.php";

/*
 * Accepts 0721234567, 072 123 4567, +27 72 123 4567 or 27721234567 and returns
 * the 10-digit form (0721234567), or null when it is not a valid SA number.
 */
function normalise_phone(string $phone): ?string
{
    $digits = preg_replace("/[\s\-().]/", "", $phone);

    if (preg_match("/^(?:\+27|0027|27)([1-8][0-9]{8})$/", $digits, $m)) {
        return "0" . $m[1];
    }

    if (preg_match("/^0([1-8][0-9]{8})$/", $digits, $m)) {
        return "0" . $m[1];
    }

    return null;
}

/* Rules for a new password. Returns a list of problems (empty = fine). */
function password_problems(string $password, string $email = "", string $first = "", string $last = ""): array
{
    $problems = [];

    if (strlen($password) < 8) {
        $problems[] = "at least 8 characters";
    }
    if (strlen($password) > 72) {
        $problems[] = "no more than 72 characters";
    }
    if (!preg_match("/[a-z]/", $password) || !preg_match("/[A-Z]/", $password)) {
        $problems[] = "both upper-case and lower-case letters";
    }
    if (!preg_match("/[0-9]/", $password)) {
        $problems[] = "a number";
    }

    $lower = strtolower($password);
    $common = ["password", "password1", "password123", "12345678", "123456789", "qwerty123", "iloveyou", "welcome1", "admin123", "letmein1"];
    if (in_array($lower, $common, true)) {
        $problems[] = "a less common password";
    }

    foreach ([$email ? strstr($email, "@", true) : "", $first, $last] as $part) {
        if (strlen((string) $part) >= 4 && strpos($lower, strtolower($part)) !== false) {
            $problems[] = "no part of your name or email";
            break;
        }
    }

    return $problems;
}

function password_problem_text(array $problems): string
{
    return $problems ? "Your password needs " . implode(", ", $problems) . "." : "";
}

/* ---------- Failed-attempt throttling ---------- */
const THROTTLE_MAX = 5;
const THROTTLE_MINUTES = 15;

function client_ip(): string
{
    return substr($_SERVER["REMOTE_ADDR"] ?? "0.0.0.0", 0, 45);
}

/* Seconds the visitor must still wait, or 0 if they may try. */
function throttle_wait(PDO $pdo, string $kind, string $identifier): int
{
    $identifier = strtolower(substr($identifier, 0, 150));

    // Too many failures for this email, or too many from this address overall.
    $stmt = $pdo->prepare(
        "SELECT
            (SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND identifier = ? AND attempted_at > (NOW() - INTERVAL " . THROTTLE_MINUTES . " MINUTE)) AS by_id,
            (SELECT COUNT(*) FROM login_attempts WHERE kind = ? AND ip = ? AND attempted_at > (NOW() - INTERVAL " . THROTTLE_MINUTES . " MINUTE)) AS by_ip,
            (SELECT MIN(attempted_at) FROM login_attempts WHERE kind = ? AND (identifier = ? OR ip = ?) AND attempted_at > (NOW() - INTERVAL " . THROTTLE_MINUTES . " MINUTE)) AS first_at"
    );
    $stmt->execute([$kind, $identifier, $kind, client_ip(), $kind, $identifier, client_ip()]);
    $row = $stmt->fetch();

    if ((int) $row["by_id"] >= THROTTLE_MAX || (int) $row["by_ip"] >= THROTTLE_MAX * 4) {
        $wait = THROTTLE_MINUTES * 60 - (time() - strtotime((string) $row["first_at"]));
        return max(60, $wait);
    }

    return 0;
}

function throttle_fail(PDO $pdo, string $kind, string $identifier): void
{
    $pdo->prepare("INSERT INTO login_attempts (kind, identifier, ip) VALUES (?, ?, ?)")
        ->execute([$kind, strtolower(substr($identifier, 0, 150)), client_ip()]);

    // Keep the table small.
    $pdo->exec("DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)");
}

function throttle_clear(PDO $pdo, string $kind, string $identifier): void
{
    $pdo->prepare("DELETE FROM login_attempts WHERE kind = ? AND identifier = ?")
        ->execute([$kind, strtolower(substr($identifier, 0, 150))]);
}

function wait_text(int $seconds): string
{
    $mins = (int) ceil($seconds / 60);
    return "Too many attempts. Please try again in about $mins minute" . ($mins === 1 ? "" : "s") . ".";
}

/* ---------- Email ---------- */
function send_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $result = send_mail_result($to, $subject, $body, $replyTo);
    // Existing account flows may use a successful preview in local log mode.
    return in_array($result['status'], ['accepted', 'logged'], true);
}

/* Structured result for the durable notification outbox. Never means delivered. */
function send_mail_result(string $to, string $subject, string $body, ?string $replyTo = null, ?string $messageId = null): array
{
    require_once __DIR__ . '/mailer.php';
    $submissionInProgress = false;
    try {
        $cfg = require __DIR__ . '/config.php';
        $to = trim($to);
        $subject = str_replace(["\r", "\n"], ' ', $subject);
        $body = automated_email_body($body);
        $from = trim((string) ($cfg['mail_from'] ?? ''));
        $name = str_replace(["\r", "\n"], ' ', (string) ($cfg['site_name'] ?? 'Beautified by Lelo'));
        $mode = strtolower(trim((string) ($cfg['mail_mode'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('The recipient email address is missing or invalid.');
        }
        if (!in_array($mode, ['log', 'smtp', 'mail'], true)) {
            throw new RuntimeException('Invalid mail_mode. Configure log, smtp, or mail in includes/config.local.php.');
        }
        if ($mode === 'log') {
            $dir = __DIR__ . '/../storage';
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('The local email preview directory could not be created.');
            }
            $entry = '=== ' . date('Y-m-d H:i:s') . " (LOG ONLY - NOT DELIVERED) ===\nTo: $to\n"
                . ($messageId ? "Message-ID: $messageId\n" : '')
                . "Subject: $subject\n\n$body\n\n";
            if (@file_put_contents($dir . '/mail.log', $entry, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('The local email preview could not be written.');
            }
            return ['status' => 'logged', 'error' => null];
        }
        if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Set a valid mail_from sender address in includes/config.local.php.');
        }
        if ($mode === 'smtp') {
            $result = null;
            smtp_send($cfg['smtp'] ?? [], $from, $name, $to, $subject, $body, $replyTo, $messageId, $result);
            return $result;
        }
        if (!function_exists('mail')) {
            throw new RuntimeException('PHP mail() is disabled. Configure an SMTP provider or use local log mode.');
        }
        $headers = 'From: =?UTF-8?B?' . base64_encode($name) . '?= <' . $from . ">\r\n"
            . ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL) ? 'Reply-To: <' . $replyTo . ">\r\n" : '')
            . ($messageId && preg_match('/^<[a-z0-9._+-]+@[a-z0-9.-]+>$/i', $messageId) ? 'Message-ID: ' . $messageId . "\r\n" : '')
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nAuto-Submitted: auto-generated\r\n";
        $submissionInProgress = true;
        $accepted = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . escapeshellarg($from));
        $submissionInProgress = false;
        if (!$accepted) {
            throw new RuntimeException('PHP mail() refused the email. Check the mail provider configuration.');
        }
        return ['status' => 'accepted', 'error' => null];
    } catch (Throwable $e) {
        mail_log_error($e->getMessage());
        return ['status' => $submissionInProgress ? 'uncertain' : 'failed', 'error' => $e->getMessage()];
    }
}


/*
 * Creates a one-hour, single-use reset link for a customer and emails it.
 * Used by "Forgot password" and by the admin's "Send reset link" button.
 */
function send_password_reset(PDO $pdo, int $userId): bool
{
    require_once __DIR__ . "/payfast.php";   // payfast_site_url()

    $stmt = $pdo->prepare("SELECT first_name, email FROM users WHERE user_id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        return false;
    }

    // Only the newest link works.
    $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")->execute([$userId]);

    $token = bin2hex(random_bytes(32));

    // Only a hash is stored, so a leaked database cannot be used to reset passwords.
    $pdo->prepare("INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL 1 HOUR)")
        ->execute([$userId, hash("sha256", $token)]);

    // Built from the configured site address so a forged Host header can't redirect the link.
    $link = payfast_site_url() . "/reset-password.php?token=" . $token;

    return send_mail(
        $user["email"],
        "Reset your Beautified by Lelo password",
        "Hi " . $user["first_name"] . ",\n\n"
        . "Open this link within 1 hour to choose a new password:\n\n$link\n\n"
        . "If you didn't ask for this, you can ignore this email; your password stays the same.\n\n"
        . "Beautified by Lelo"
    );
}


/*
 * Emails a one-day, single-use link that confirms the customer owns this address.
 * Only a hash of the token is stored. Returns true when the mail server accepted it.
 */
function send_email_verification(PDO $pdo, int $userId): bool
{
    require_once __DIR__ . "/payfast.php";   // payfast_site_url()

    $stmt = $pdo->prepare("SELECT first_name, email FROM users WHERE user_id = ?");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();

    if (!$user) {
        return false;
    }

    // Only the newest link works.
    $pdo->prepare("UPDATE email_verifications SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")->execute([$userId]);

    $token = bin2hex(random_bytes(32));
    $pdo->prepare("INSERT INTO email_verifications (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL 1 DAY)")
        ->execute([$userId, hash("sha256", $token)]);

    $link = payfast_site_url() . "/verify-email.php?token=" . $token;

    return send_mail(
        $user["email"],
        "Confirm your email address - Beautified by Lelo",
        "Hi " . $user["first_name"] . ",\n\n"
        . "Welcome to Beautified by Lelo! Please confirm your email address by opening this link within 24 hours:\n\n$link\n\n"
        . "Once it is confirmed you can log in.\n"
        . "If you did not create an account, you can ignore this email.\n\n"
        . "Beautified by Lelo"
    );
}
