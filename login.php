<?php
/*
 * Customer login page.
 *
 * Checks the email and password, makes sure the account belongs
 * to a customer, then starts the customer session. After logging
 * in the customer is sent back to the page they came from.
 */

require_once "includes/db.php";
require_once "includes/security.php";

$pageTitle = "Log in";
$pageScripts = ["js/auth.js"];
$next = safe_next($_GET["next"] ?? $_POST["next"] ?? "", "index.php");

if (customer_id() !== null) {
    redirect($next);
}

// Someone is signed in to the admin portal on this browser: log out there first.
$adminBlock = admin_id() !== null;

$error = $adminBlock ? "An admin is already signed in on this browser. Please log out of the admin portal first, then log in here." : "";
$disabledAccount = false;

if (isset($_GET["registered"])) {
    flash("success", "Account created! Please log in.");
    redirect("login.php" . ($next !== "index.php" ? "?next=" . urlencode($next) : ""));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";

    if ($adminBlock) {

        $error = "An admin is already signed in on this browser. Please log out of the admin portal first, then log in here.";

    } elseif ($email === "" || $password === "") {

        $error = "Please enter your email and password.";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $error = "Please enter a valid email address.";

    } elseif (($wait = throttle_wait($pdo, "customer", $email)) > 0) {

        $error = wait_text($wait);

    } else {

        // Find the user, and make sure they are a customer.
        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.first_name, u.last_name, u.email, u.password_hash, u.is_active, u.email_verified_at, u.disabled_reason
             FROM users u
             JOIN customers c ON c.user_id = u.user_id
             WHERE u.email = ?"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Always run one password check, so a wrong email takes as long as a wrong password.
        $hash = $user["password_hash"] ?? '$2y$10$usesomesillystringforsaltuoYQ4tPfSz4oGJQ4gtB2yAO7bcQ0eK';
        $ok = password_verify($password, $hash) && $user;

        if ($ok && !(int) $user["is_active"]) {
            $disabledAccount = true;
            $error = "This account has been disabled."
                   . (!empty($user["disabled_reason"]) ? " Reason: " . $user["disabled_reason"] . "." : "")
                   . " Please use the website enquiry form if you would like this reviewed. You do not need to log in to send an enquiry.";
        } elseif ($ok && empty($user["email_verified_at"])) {
            $needsVerify = $user["email"];
            $error = "Please confirm your email address first. We sent a link to " . $user["email"] . ".";
        } elseif ($ok) {

            // Login successful: new session ID prevents session fixation.
            session_regenerate_id(true);

            $_SESSION["user_id"] = (int) $user["user_id"];
            $_SESSION["first_name"] = $user["first_name"];
            $_SESSION["last_name"] = $user["last_name"];
            $_SESSION["email"] = $user["email"];

            throttle_clear($pdo, "customer", $email);

            // Upgrade old hashes automatically when PHP's default gets stronger.
            if (password_needs_rehash($user["password_hash"], PASSWORD_DEFAULT)) {
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?")
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $user["user_id"]]);
            }

            redirect($next);
        }

        if (!$ok) {
            throttle_fail($pdo, "customer", $email);

            // Same message for a wrong email or a wrong password.
            $error = "Incorrect email or password.";
        }
    }
}

include "includes/header.php";
?>

<main class="auth-page">

    <section class="auth-card">

        <h1 class="auth-title">Log in</h1>
        <p class="auth-subtitle">Welcome back. Log in to check out, track orders and book appointments.</p>

        <?php if ($error !== ""): ?>
            <div class="form-alert form-alert-error" role="alert"><?= e($error) ?>
                <?php if ($disabledAccount): ?><br><a href="<?= e(url('contact.php')) ?>" style="text-decoration:underline">Send a website enquiry</a><?php endif; ?>
                <?php if (!empty($needsVerify)): ?><br><a href="<?= e(url("verify-email.php?email=" . urlencode($needsVerify))) ?>" style="text-decoration:underline">Resend the confirmation email</a><?php endif; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= e(url("login.php")) ?>" class="auth-form" novalidate>

            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">

            <div class="form-field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" value="<?= e($_POST["email"] ?? "") ?>" autocomplete="email" required>
            </div>

            <div class="form-field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" autocomplete="current-password" required>
            </div>

            <p class="forgot-link"><a href="<?= e(url("forgot-password.php")) ?>">Forgot your password?</a></p>

            <button type="submit" class="form-button">LOG IN</button>

        </form>

        <p class="auth-switch">
            New here? <a href="<?= e(url("register.php")) ?>">Create an account</a>
        </p>

    </section>

</main>

<?php include "includes/footer.php"; ?>
