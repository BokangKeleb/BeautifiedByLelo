<?php
/*
 * Admin login.
 *
 * Only users that exist in the `admins` table can sign in here.
 * A normal customer account is refused.
 */

require_once __DIR__ . "/../includes/db.php";
require_once __DIR__ . "/../includes/security.php";

if (admin_id() !== null) {
    redirect("admin/dashboard.php");
}

// A customer is signed in on this browser: they must log out before using the admin portal.
$customerBlock = customer_id() !== null;

$error = $customerBlock ? "A customer account is signed in on this browser. Please log out of it first (use the website's Log out link), then sign in here." : "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    $email = strtolower(trim($_POST["email"] ?? ""));
    $password = $_POST["password"] ?? "";

    if ($customerBlock) {

        $error = "A customer account is signed in on this browser. Please log out of it first (use the website's Log out link), then sign in here.";

    } elseif ($email === "" || $password === "") {

        $error = "Please enter your email and password.";

    } elseif (($wait = throttle_wait($pdo, "admin", $email)) > 0) {

        $error = wait_text($wait);

    } else {

        $stmt = $pdo->prepare(
            "SELECT u.user_id, u.first_name, u.password_hash
             FROM users u
             JOIN admins a ON a.user_id = u.user_id
             WHERE u.email = ?"
        );
        $stmt->execute([$email]);
        $admin = $stmt->fetch();

        $hash = $admin["password_hash"] ?? '$2y$10$usesomesillystringforsaltuoYQ4tPfSz4oGJQ4gtB2yAO7bcQ0eK';

        if (password_verify($password, $hash) && $admin) {

            session_regenerate_id(true);

            $_SESSION["admin_id"] = (int) $admin["user_id"];
            $_SESSION["admin_name"] = $admin["first_name"];
            throttle_clear($pdo, "admin", $email);

            redirect("admin/dashboard.php");
        }

        throttle_fail($pdo, "admin", $email);
        $error = "Incorrect email or password.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: #141414; font-family: "DM Sans", sans-serif; color: #0f0f0f; padding: 16px; }
        .card { width: 100%; max-width: 380px; background: #fcfcfb; border-radius: 4px; padding: 36px 32px; border-top: 3px solid #b08a4a; }
        h1 { font-family: "Space Grotesk", sans-serif; font-size: 24px; margin: 0 0 4px; }
        p.sub { margin: 0 0 24px; color: #6b6154; font-size: 14px; }
        label { display: block; font-size: 12px; letter-spacing: .06em; font-weight: 500; margin: 14px 0 6px; text-transform: uppercase; }
        input { width: 100%; height: 44px; padding: 0 12px; border: 1px solid #cfc7b8; background: #fff; font: inherit; border-radius: 2px; }
        input:focus { outline: 2px solid #b08a4a; outline-offset: 1px; }
        button { width: 100%; height: 46px; margin-top: 22px; border: 0; background: #0f0f0f; color: #fff; font: 500 13px "DM Sans", sans-serif; letter-spacing: .08em; cursor: pointer; border-radius: 2px; }
        button:hover { background: #2a2a2a; }
        .error { background: #fdecea; color: #8a1f17; border: 1px solid #f5c2bd; padding: 10px 12px; font-size: 14px; border-radius: 2px; margin-bottom: 8px; }
        a.back { display: block; text-align: center; margin-top: 18px; font-size: 13px; color: #6b6154; }
    </style>
</head>
<body>
    <main class="card">
        <h1>Admin Login</h1>
        <p class="sub">Beautified by Lelo management area</p>

        <?php if ($error !== ""): ?>
            <div class="error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST" action="login.php">
            <?= csrf_field() ?>
            <label for="email">Email address</label>
            <input type="email" id="email" name="email" value="<?= e($_POST["email"] ?? "") ?>" required autofocus>
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
            <button type="submit">LOG IN</button>
        </form>

        <a class="back" href="../index.php">← Back to the website</a>
    </main>
</body>
</html>
