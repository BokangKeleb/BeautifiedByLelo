<?php
/*
 * Email verification.
 *
 *   verify-email.php?token=...   the link in the email: confirms the address
 *   verify-email.php?email=...   explains what to do and lets the customer ask for a new link
 *
 * The "resend" box gives the SAME answer whether or not the email has an
 * account, so it cannot be used to find out who is registered.
 */

require_once "includes/db.php";
require_once "includes/security.php";
require_once "includes/payfast.php";   // payfast_site_url()

$pageTitle = "Confirm your email";

$state = "info";      // info | done | bad | resent
$error = "";
$email = strtolower(trim($_GET["email"] ?? $_POST["email"] ?? ""));

if (isset($_GET["token"])) {

    $token = (string) $_GET["token"];
    $row = false;

    if (preg_match("/^[a-f0-9]{64}$/", $token)) {
        $stmt = $pdo->prepare("SELECT id, user_id FROM email_verifications WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()");
        $stmt->execute([hash("sha256", $token)]);
        $row = $stmt->fetch();
    }

    if ($row) {
        $pdo->prepare("UPDATE users SET email_verified_at = NOW() WHERE user_id = ? AND email_verified_at IS NULL")->execute([$row["user_id"]]);
        $pdo->prepare("UPDATE email_verifications SET used_at = NOW() WHERE user_id = ?")->execute([$row["user_id"]]);
        $state = "done";
    } else {
        $state = "bad";
    }

} elseif ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif (throttle_wait($pdo, "verify", $email) > 0) {
        $error = "Too many requests. Please try again in a little while.";
    } else {
        $pdo->prepare("INSERT INTO login_attempts (kind, identifier, ip) VALUES ('verify', ?, ?)")->execute([$email, client_ip()]);

        $stmt = $pdo->prepare(
            "SELECT u.user_id FROM users u JOIN customers c ON c.user_id = u.user_id
             WHERE u.email = ? AND u.email_verified_at IS NULL AND u.is_active = 1"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            send_email_verification($pdo, (int) $user["user_id"]);
        }
        $state = "resent";
    }
}

include "includes/header.php";
?>

<main class="auth-page">
    <section class="auth-card">

        <?php if ($state === "done"): ?>

            <h1 class="auth-title">Email confirmed ✓</h1>
            <p class="auth-subtitle">Thank you! Your account is active. You can log in now.</p>
            <a href="<?= e(url("login.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">LOG IN</a>

        <?php elseif ($state === "bad"): ?>

            <h1 class="auth-title">Link not valid</h1>
            <p class="auth-subtitle">This confirmation link has expired or was already used. Enter your email below and we will send a new one.</p>

        <?php elseif ($state === "resent"): ?>

            <h1 class="auth-title">Check your inbox</h1>
            <p class="auth-subtitle">
                If that email has an account that still needs confirming, we've sent a new link.
                It works once and expires in 24 hours. Please also check your spam folder.
            </p>
            <a href="<?= e(url("login.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">BACK TO LOG IN</a>

        <?php else: ?>

            <h1 class="auth-title">Confirm your email</h1>
            <p class="auth-subtitle">
                <?= $email !== "" ? "We sent a confirmation link to <strong>" . e($email) . "</strong>. Open it to activate your account." : "Open the confirmation link we emailed you to activate your account." ?>
                Didn't get it? Check your spam folder, or ask for a new one below.
            </p>

        <?php endif; ?>

        <?php if ($state === "info" || $state === "bad"): ?>

            <?php if ($error !== ""): ?>
                <div class="form-alert form-alert-error" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="<?= e(url("verify-email.php")) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>
                <div class="form-field">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="email" required>
                </div>
                <button type="submit" class="form-button">RESEND CONFIRMATION EMAIL</button>
            </form>

            <p class="auth-switch"><a href="<?= e(url("login.php")) ?>">← Back to log in</a></p>

        <?php endif; ?>

    </section>
</main>

<?php include "includes/footer.php"; ?>
