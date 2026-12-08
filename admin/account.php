<?php

require_once "../includes/admin_auth.php";
require_once "../includes/security.php";

/* The admin changes their own login email and password here. */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

$me = $pdo->prepare("SELECT user_id, first_name, last_name, email, password_hash FROM users WHERE user_id = ?");
$me->execute([admin_id()]);
$user = $me->fetch();

$errors = [];

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $current = (string) ($_POST["current_password"] ?? "");
    $new     = (string) ($_POST["new_password"] ?? "");
    $confirm = (string) ($_POST["confirm_password"] ?? "");
    $email   = strtolower(trim($_POST["email"] ?? ""));

    $wait = throttle_wait($pdo, "admin_pw", (string) $user["user_id"]);

    if ($wait > 0) {
        $errors[] = wait_text($wait);
    } elseif (!password_verify($current, $user["password_hash"])) {
        throttle_fail($pdo, "admin_pw", (string) $user["user_id"]);
        $errors[] = "Your current password is not correct.";
    } else {
        throttle_clear($pdo, "admin_pw", (string) $user["user_id"]);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            $errors[] = "Enter a valid email address.";
        } else {
            $dup = $pdo->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ?");
            $dup->execute([$email, $user["user_id"]]);
            if ($dup->fetchColumn()) {
                $errors[] = "Another account already uses that email.";
            }
        }

        if ($new !== "" || $confirm !== "") {
            if ($new !== $confirm) {
                $errors[] = "The new passwords do not match.";
            } else {
                foreach (password_problems($new, $email, $user["first_name"], $user["last_name"]) as $p) {
                    $errors[] = $p;
                }
            }
        }

        if (!$errors) {
            if ($new !== "") {
                $pdo->prepare("UPDATE users SET email = ?, password_hash = ? WHERE user_id = ?")
                    ->execute([$email, password_hash($new, PASSWORD_DEFAULT), $user["user_id"]]);
                session_regenerate_id(true);
            } else {
                $pdo->prepare("UPDATE users SET email = ? WHERE user_id = ?")->execute([$email, $user["user_id"]]);
            }
            flash("success", "Your login details were saved.");
            redirect("admin/account.php");
        }
    }
}

$flash = flash_take();
$emailValue = $_SERVER["REQUEST_METHOD"] === "POST" ? ($_POST["email"] ?? "") : $user["email"];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My login | Beautified By Lelo</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f7f7f7; color: #222; }
        .sidebar { position: fixed; left: 0; top: 0; width: 250px; height: 100vh; background: #111; color: white; padding-top: 25px; overflow-y: auto; }
        .logo { font-size: 25px; font-weight: bold; padding: 0 25px 35px; }
        .sidebar a { display: block; padding: 18px 25px; color: white; text-decoration: none; font-size: 17px; }
        .sidebar a:hover, .sidebar a.active { background: #2b2b2b; }
        .main { margin-left: 250px; padding: 40px; max-width: 760px; }
        h1 { margin: 0 0 8px; } .sub { color: #666; margin: 0 0 28px; }
        .card { background: white; border-radius: 18px; padding: 30px; box-shadow: 0 3px 15px rgba(0,0,0,.06); }
        label { display: block; font-size: 13px; font-weight: bold; margin: 18px 0 6px; }
        input { width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 10px; font-size: 15px; }
        small { color: #777; display: block; margin-top: 5px; }
        button { margin-top: 24px; padding: 13px 26px; background: #111; color: #fff; border: 0; border-radius: 10px; font-size: 15px; cursor: pointer; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; background: #d9f2df; color: #1f6b32; }
        .alert.error { background: #f8d7da; color: #8a1f26; }
        hr { border: 0; border-top: 1px solid #eee; margin: 26px 0 4px; }
        @media (max-width: 800px) { .sidebar { position: static; width: 100%; height: auto; } .main { margin-left: 0; padding: 20px; } }
    </style>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">
    <h1>My login</h1>
    <p class="sub">Change the email and password you use to sign in to this admin area.</p>

    <?php foreach ($flash as $m): ?><div class="alert"><?= h($m["message"]) ?></div><?php endforeach; ?>
    <?php foreach ($errors as $er): ?><div class="alert error"><?= h($er) ?></div><?php endforeach; ?>

    <div class="card">
        <form method="POST" action="account.php" autocomplete="off">
            <?= csrf_field() ?>
            <label for="email">Login email</label>
            <input type="email" id="email" name="email" value="<?= h($emailValue) ?>" required maxlength="150">

            <hr>
            <label for="new_password">New password <small style="display:inline">(leave blank to keep the current one)</small></label>
            <input type="password" id="new_password" name="new_password" autocomplete="new-password">
            <small>At least 8 characters with an upper-case letter, a lower-case letter and a number.</small>

            <label for="confirm_password">Confirm new password</label>
            <input type="password" id="confirm_password" name="confirm_password" autocomplete="new-password">

            <hr>
            <label for="current_password">Current password (needed to save any change)</label>
            <input type="password" id="current_password" name="current_password" required autocomplete="current-password">

            <button type="submit">Save changes</button>
        </form>
    </div>
</div>
</body>
</html>
