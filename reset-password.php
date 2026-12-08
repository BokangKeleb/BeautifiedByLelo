<?php
/*
 * Choose a new password using the link from the reset email.
 * The link works once, expires after 1 hour, and is checked against
 * the hash stored in the database.
 */

require_once "includes/db.php";
require_once "includes/security.php";

$pageTitle = "Reset password";
$pageScripts = ["js/auth.js"];

$token = (string) ($_GET["token"] ?? $_POST["token"] ?? "");
$valid = false;
$reset = null;

if (preg_match("/^[a-f0-9]{64}$/", $token)) {
    $stmt = $pdo->prepare(
        "SELECT r.id, r.user_id, u.email, u.first_name, u.last_name
         FROM password_resets r JOIN users u ON u.user_id = r.user_id
         WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW()"
    );
    $stmt->execute([hash("sha256", $token)]);
    $reset = $stmt->fetch() ?: null;
    $valid = $reset !== null;
}

$errors = [];

if ($valid && $_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $password = $_POST["password"] ?? "";
    $confirm = $_POST["confirm_password"] ?? "";

    $problem = password_problem_text(password_problems($password, $reset["email"], $reset["first_name"], $reset["last_name"]));
    if ($problem !== "") {
        $errors[] = $problem;
    }
    if ($password !== $confirm) {
        $errors[] = "The two passwords do not match.";
    }

    if (!$errors) {

        $pdo->beginTransaction();
        $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $reset["user_id"]]);
        // They proved they own this inbox, so the address counts as confirmed.
        $pdo->prepare("UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE user_id = ?")->execute([$reset["user_id"]]);
        // This link and any older ones can't be used again.
        $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
            ->execute([$reset["user_id"]]);
        $pdo->commit();

        throttle_clear($pdo, "customer", $reset["email"]);

        try {
            $supportLink = notification_email_url('contact.php');
        } catch (Throwable $ex) {
            mail_log_error('Password-change notification website link is unavailable: ' . $ex->getMessage());
            $supportLink = 'Open Contact on the BBL website (' . url('contact.php') . ').';
        }
        send_mail($reset["email"], "Your Beautified by Lelo password was changed",
            "Hi " . $reset["first_name"] . ",\n\nYour password was just changed. If this wasn't you, please report it straight away using the website enquiry form:\n"
            . $supportLink . "\n\nBeautified by Lelo");

        flash("success", "Your password was changed. Please log in with your new password.");
        redirect("login.php");
    }
}

include "includes/header.php";
?>

<main class="auth-page">
    <section class="auth-card">

        <?php if (!$valid): ?>

            <h1 class="auth-title">This link has expired</h1>
            <p class="auth-subtitle">Reset links work once and last for 1 hour. Please ask for a new one.</p>
            <a href="<?= e(url("forgot-password.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">GET A NEW LINK</a>

        <?php else: ?>

            <h1 class="auth-title">Choose a new password</h1>
            <p class="auth-subtitle">For <?= e($reset["email"]) ?></p>

            <?php if ($errors): ?>
                <div class="form-alert form-alert-error" role="alert">
                    <?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="<?= e(url("reset-password.php")) ?>" class="auth-form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">

                <div class="form-field">
                    <label for="password">New password</label>
                    <input type="password" id="password" name="password" autocomplete="new-password" required>
                    <small>At least 8 characters with upper-case, lower-case and a number.</small>
                </div>
                <div class="form-field">
                    <label for="confirm_password">Confirm new password</label>
                    <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>
                    <small id="match-hint" aria-live="polite"></small>
                </div>

                <button type="submit" class="form-button">CHANGE PASSWORD</button>
            </form>

        <?php endif; ?>

    </section>
</main>

<?php include "includes/footer.php"; ?>
