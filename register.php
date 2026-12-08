<?php
/*
 * Customer registration page.
 *
 * Validates the form, makes sure the email is not already used,
 * then saves the new user and customer records in one database
 * transaction (both are saved, or neither is).
 */

require_once "includes/db.php";
require_once "includes/security.php";

$pageTitle = "Create account";
$pageScripts = ["js/auth.js"];

if (customer_id() !== null) {
    redirect("index.php");
}

$errors = [];
$old = ["first_name" => "", "last_name" => "", "email" => "", "phone" => "", "address" => ""];

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    foreach ($old as $field => $_) {
        $old[$field] = trim($_POST[$field] ?? "");
    }
    $old["email"] = strtolower($old["email"]);

    $password = $_POST["password"] ?? "";
    $confirm = $_POST["confirm_password"] ?? "";

    // Hidden "website" box: real people never fill it in, bots usually do.
    if (($_POST["website"] ?? "") !== "") {
        redirect("index.php");
    }

    // At most 5 sign-ups per hour from one address.
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE kind = 'register' AND ip = ? AND attempted_at > (NOW() - INTERVAL 1 HOUR)");
    $stmt->execute([client_ip()]);
    if ((int) $stmt->fetchColumn() >= 5) {
        $errors[] = "Too many sign-ups from this connection. Please try again later.";
    }

    // ----- Validation -----
    $namePattern = "/^[\p{L}][\p{L} '\-]{1,49}$/u";

    if (!preg_match($namePattern, $old["first_name"])) {
        $errors[] = "Please enter your first name (letters only, 2 to 50 characters).";
    }
    if (!preg_match($namePattern, $old["last_name"])) {
        $errors[] = "Please enter your last name (letters only, 2 to 50 characters).";
    }

    if ($old["email"] === "") {
        $errors[] = "Please enter your email address.";
    } elseif (strlen($old["email"]) > 150 || !filter_var($old["email"], FILTER_VALIDATE_EMAIL)
              || !preg_match("/@[^@]+\.[a-z]{2,}$/i", $old["email"])) {
        $errors[] = "Please enter a valid email address, like name@example.com.";
    }

    $phone = normalise_phone($old["phone"]);
    if ($old["phone"] === "") {
        $errors[] = "Please enter your phone number.";
    } elseif ($phone === null) {
        $errors[] = "That doesn't look like a South African phone number. Use a format like 072 123 4567 or +27 72 123 4567.";
    } else {
        $old["phone"] = $phone;
    }

    if ($password === "") {
        $errors[] = "Please choose a password.";
    } else {
        $problem = password_problem_text(password_problems($password, $old["email"], $old["first_name"], $old["last_name"]));
        if ($problem !== "") {
            $errors[] = $problem;
        }
    }

    if ($password !== $confirm) {
        $errors[] = "The two passwords do not match.";
    }

    if (mb_strlen($old["address"]) > 500) {
        $errors[] = "The address is too long.";
    }

    // ----- Email must be new -----
    if (!$errors) {
        $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
        $check->execute([$old["email"]]);

        if ($check->fetch()) {
            $errors[] = "An account with this email already exists. Try logging in, or use \"Forgot your password?\".";
        }
    }

    // ----- Save -----
    if (!$errors) {

        try {

            $pdo->beginTransaction();

            // email_verified_at stays empty until the customer opens the link we email them.
            $insertUser = $pdo->prepare(
                "INSERT INTO users (first_name, last_name, email, phone, password_hash, address, email_verified_at)
                 VALUES (?, ?, ?, ?, ?, ?, NULL)"
            );
            $insertUser->execute([
                $old["first_name"],
                $old["last_name"],
                $old["email"],
                $old["phone"],
                password_hash($password, PASSWORD_DEFAULT),
                $old["address"] ?: null,
            ]);

            $insertCustomer = $pdo->prepare("INSERT INTO customers (user_id) VALUES (?)");
            $insertCustomer->execute([$pdo->lastInsertId()]);

            $pdo->commit();

            $pdo->prepare("INSERT INTO login_attempts (kind, identifier, ip) VALUES ('register', ?, ?)")
                ->execute([$old["email"], client_ip()]);

            $newId = (int) $pdo->query("SELECT user_id FROM users WHERE email = " . $pdo->quote($old["email"]))->fetchColumn();
            $sent = send_email_verification($pdo, $newId);

            flash($sent ? "success" : "error", $sent
                ? "Account created! We emailed a confirmation link to " . $old["email"] . ". Open it to activate your account, then log in."
                : "Account created, but we could not send the confirmation email. Use \"Resend confirmation email\" below, or contact us.");
            redirect("verify-email.php?email=" . urlencode($old["email"]));

        } catch (PDOException $ex) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // Two people registering the same email at the same moment.
            if ($ex->getCode() === "23000") {
                $errors[] = "An account with this email already exists.";
            } else {
                error_log("Registration failed: " . $ex->getMessage());
                $errors[] = "Something went wrong while creating your account. Please try again.";
            }
        }
    }
}

include "includes/header.php";
?>

<main class="auth-page">

    <section class="auth-card">

        <h1 class="auth-title">Create account</h1>
        <p class="auth-subtitle">Create your account to order wigs, book appointments and track your orders.</p>

        <?php if ($errors): ?>
            <div class="form-alert form-alert-error" role="alert">
                <?php foreach ($errors as $err): ?>
                    <div><?= e($err) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="<?= e(url("register.php")) ?>" class="auth-form" novalidate>

            <?= csrf_field() ?>

            <!-- Honeypot for bots: hidden from real visitors -->
            <div style="position:absolute;left:-9999px" aria-hidden="true">
                <label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            </div>

            <div class="form-row">
                <div class="form-field">
                    <label for="first_name">First name *</label>
                    <input type="text" id="first_name" name="first_name" value="<?= e($old["first_name"]) ?>" autocomplete="given-name" required>
                </div>
                <div class="form-field">
                    <label for="last_name">Last name *</label>
                    <input type="text" id="last_name" name="last_name" value="<?= e($old["last_name"]) ?>" autocomplete="family-name" required>
                </div>
            </div>

            <div class="form-field">
                <label for="email">Email address *</label>
                <input type="email" id="email" name="email" value="<?= e($old["email"]) ?>" autocomplete="email" required>
            </div>

            <div class="form-field">
                <label for="phone">Phone number *</label>
                <input type="tel" id="phone" name="phone" value="<?= e($old["phone"]) ?>" autocomplete="tel" inputmode="tel" placeholder="072 123 4567" required>
                <small>South African number, e.g. 072 123 4567 or +27 72 123 4567.</small>
            </div>

            <div class="form-row">
                <div class="form-field">
                    <label for="password">Password *</label>
                    <input type="password" id="password" name="password" autocomplete="new-password" required>
                    <small>At least 8 characters with upper-case, lower-case and a number.</small>
                </div>
                <div class="form-field">
                    <label for="confirm_password">Confirm password *</label>
                    <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password" required>
                    <small id="match-hint" aria-live="polite"></small>
                </div>
            </div>

            <div class="form-field">
                <label for="address">Delivery address</label>
                <textarea id="address" name="address" rows="3" autocomplete="street-address"><?= e($old["address"]) ?></textarea>
            </div>

            <button type="submit" class="form-button">CREATE ACCOUNT</button>

        </form>

        <p class="auth-switch">
            Already have an account? <a href="<?= e(url("login.php")) ?>">Log in</a>
        </p>

    </section>

</main>

<?php include "includes/footer.php"; ?>
