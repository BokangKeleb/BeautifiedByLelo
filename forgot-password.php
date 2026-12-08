<?php
/*
 * Forgot password: the customer enters their email and we send a
 * reset link that works once and expires after one hour.
 *
 * The page gives the SAME answer whether or not the email has an
 * account, so nobody can use it to find out who is registered.
 */

require_once "includes/db.php";
require_once "includes/security.php";
require_once "includes/payfast.php";   // for payfast_site_url(): the configured public address of the site

$pageTitle = "Forgot password";

if (customer_id() !== null) {
    redirect("account.php");
}

$error = "";
$sent = false;

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $email = strtolower(trim($_POST["email"] ?? ""));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = "Please enter a valid email address.";

    } elseif (throttle_wait($pdo, "reset", $email) > 0) {

        $error = "Too many reset requests. Please try again in a little while.";

    } else {

        // Count every request (3 per email per 15 minutes).
        $pdo->prepare("INSERT INTO login_attempts (kind, identifier, ip) VALUES ('reset', ?, ?)")
            ->execute([$email, client_ip()]);

        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.first_name FROM users u JOIN customers c ON c.user_id = u.user_id WHERE u.email = ?"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            send_password_reset($pdo, (int) $user["user_id"]);
        }

        $sent = true;
    }
}

include "includes/header.php";
?>

<main class="auth-page">
    <section class="auth-card">

        <h1 class="auth-title">Forgot your password?</h1>

        <?php if ($sent): ?>

            <p class="auth-subtitle">
                If there is an account for that email, we've sent a link to reset your password.
                It works once and expires in 1 hour. Please also check your spam folder.
            </p>
            <a href="<?= e(url("login.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">BACK TO LOG IN</a>

        <?php else: ?>

            <p class="auth-subtitle">Enter your email and we'll send you a link to choose a new password.</p>

            <?php if ($error !== ""): ?>
                <div class="form-alert form-alert-error" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="<?= e(url("forgot-password.php")) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>
                <div class="form-field">
                    <label for="email">Email address</label>
                    <input type="email" id="email" name="email" value="<?= e($_POST["email"] ?? "") ?>" autocomplete="email" required>
                </div>
                <button type="submit" class="form-button">SEND RESET LINK</button>
            </form>

            <p class="auth-switch"><a href="<?= e(url("login.php")) ?>">← Back to log in</a></p>

        <?php endif; ?>

    </section>
</main>

<?php include "includes/footer.php"; ?>
