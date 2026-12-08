<?php

require_once "../includes/admin_auth.php";
require_once "../includes/security.php";

/*
 * Customers: search, view, edit, disable/enable, send a password
 * reset link, and delete (only when the customer has no orders).
 * Admin accounts never appear here.
 */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

/* Load one customer (never an admin). */
function find_customer(PDO $pdo, int $id)
{
    $stmt = $pdo->prepare(
        "SELECT u.* FROM users u
         JOIN customers c ON c.user_id = u.user_id
         WHERE u.user_id = ? AND u.user_id NOT IN (SELECT user_id FROM admins)"
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/* ======================================================================
   POST actions
   ====================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $id = (int) ($_POST["user_id"] ?? 0);
    $action = $_POST["action"] ?? "";
    $customer = find_customer($pdo, $id);
    $back = "customers.php?view=" . $id;

    if (!$customer) {
        flash("error", "That customer was not found.");
        redirect("admin/customers.php");
    }

    if ($action === "save") {

        $first = trim($_POST["first_name"] ?? "");
        $last = trim($_POST["last_name"] ?? "");
        $email = strtolower(trim($_POST["email"] ?? ""));
        $phoneRaw = trim($_POST["phone"] ?? "");
        $address = trim($_POST["address"] ?? "");
        $phone = $phoneRaw === "" ? "" : normalise_phone($phoneRaw);
        $name = "/^[\p{L}][\p{L} '\-]{1,49}$/u";
        $problems = [];

        if (!preg_match($name, $first) || !preg_match($name, $last)) {
            $problems[] = "Names must be letters only, 2 to 50 characters.";
        }
        if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match("/@[^@]+\.[a-z]{2,}$/i", $email)) {
            $problems[] = "Please enter a valid email address.";
        }
        if ($phone === null) {
            $problems[] = "That is not a valid South African phone number.";
        }
        if (mb_strlen($address) > 500) {
            $problems[] = "The address is too long.";
        }

        if (!$problems) {
            $dup = $pdo->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ?");
            $dup->execute([$email, $id]);
            if ($dup->fetchColumn()) {
                $problems[] = "Another account already uses that email.";
            }
        }

        if ($problems) {
            flash("error", implode(" ", $problems));
        } else {
            $pdo->prepare("UPDATE users SET first_name = ?, last_name = ?, email = ?, phone = ?, address = ? WHERE user_id = ?")
                ->execute([$first, $last, $email, $phone ?: null, $address ?: null, $id]);
            flash("success", "Customer details saved.");
        }

        redirect("admin/" . $back);
    }

    if ($action === "toggle") {
        require_once "../includes/orders.php";
        $emailPageLink = static function (string $path, string $fallback): string {
            try {
                return notification_email_url($path);
            } catch (Throwable $ex) {
                mail_log_error('Account notification website link is unavailable: ' . $ex->getMessage());
                return $fallback . ' (' . url($path) . ').';
            }
        };
        $new = (int) $customer["is_active"] ? 0 : 1;

        if ($new === 0) {
            // Disabling: not while the customer has an order in progress, and a reason is required.
            order_expire_unpaid($pdo);
            $active = $pdo->prepare("SELECT order_id, status FROM orders WHERE user_id = ? AND status NOT IN ('Delivered', 'Collected', 'Cancelled') ORDER BY order_id");
            $active->execute([$id]);
            $activeOrders = $active->fetchAll();
            $reason = trim(preg_replace("/\s+/", " ", $_POST["reason"] ?? ""));

            if ($activeOrders) {
                $list = implode(", ", array_map(fn($o) => "#" . $o["order_id"] . " (" . $o["status"] . ")", $activeOrders));
                flash("error", "This account can't be disabled while it has an order in progress: $list. Finish or cancel the order first.");
            } elseif (mb_strlen($reason) < 5 || mb_strlen($reason) > 300) {
                flash("error", "Please give the reason for disabling this account (5 to 300 characters). The customer is told the reason.");
            } else {
                $pdo->prepare("UPDATE users SET is_active = 0, disabled_reason = ?, disabled_at = NOW() WHERE user_id = ?")->execute([$reason, $id]);
                $mailed = "";
                if (!empty($_POST["notify"])) {
                    $ok = send_mail($customer["email"], "Your Beautified by Lelo account has been disabled",
                        "Hi " . $customer["first_name"] . ",\n\nYour account has been disabled.\n\nReason: $reason\n\n"
                        . "If you think this is a mistake, please request a review using the website enquiry form. You do not need to log in to send an enquiry:\n"
                        . $emailPageLink('contact.php', 'Open Contact on the BBL website') . "\n\nBeautified by Lelo");
                    $mailed = $ok ? " The customer was emailed." : " The email could not be sent (check the email settings).";
                }
                flash("success", "Account disabled. The customer can no longer log in." . $mailed);
            }
        } else {
            $pdo->prepare("UPDATE users SET is_active = 1, disabled_reason = NULL, disabled_at = NULL WHERE user_id = ?")->execute([$id]);
            $mailed = "";
            if (!empty($_POST["notify"])) {
                $ok = send_mail($customer["email"], "Your Beautified by Lelo account is active again",
                    "Hi " . $customer["first_name"] . ",\n\nGood news: your account has been enabled again. Sign in on the website to view your orders and conversations:\n"
                    . $emailPageLink('login.php', 'Open Log in on the BBL website') . "\n\nBeautified by Lelo");
                $mailed = $ok ? " The customer was emailed." : " The email could not be sent (check the email settings).";
            }
            flash("success", "Account enabled." . $mailed);
        }
        redirect("admin/" . $back);
    }

    if ($action === "verify") {
        $pdo->prepare("UPDATE users SET email_verified_at = COALESCE(email_verified_at, NOW()) WHERE user_id = ?")->execute([$id]);
        flash("success", "Email marked as confirmed. The customer can log in.");
        redirect("admin/" . $back);
    }

    if ($action === "reset") {
        send_password_reset($pdo, $id);
        flash("success", "A password reset link was emailed to " . $customer["email"] . ".");
        redirect("admin/" . $back);
    }

    if ($action === "delete") {

        $orders = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE user_id = ?");
        $orders->execute([$id]);

        if ((int) $orders->fetchColumn() > 0) {
            flash("error", "This customer has orders, so the account can't be deleted. Disable it instead.");
            redirect("admin/" . $back);
        }
        if (strtolower(trim($_POST["confirm_email"] ?? "")) !== strtolower($customer["email"])) {
            flash("error", "To delete, type the customer's email address exactly.");
            redirect("admin/" . $back);
        }

        try {
            $pdo->prepare("DELETE FROM users WHERE user_id = ?")->execute([$id]);
            flash("success", "Customer deleted.");
            redirect("admin/customers.php");
        } catch (PDOException $ex) {
            error_log("Customer delete failed: " . $ex->getMessage());
            flash("error", "This customer is linked to other records, so it couldn't be deleted. Disable it instead.");
            redirect("admin/" . $back);
        }
    }

    redirect("admin/" . $back);
}

/* ======================================================================
   View one customer
   ====================================================================== */
$view = null;
if (isset($_GET["view"])) {
    $view = find_customer($pdo, (int) $_GET["view"]);
    if (!$view) {
        flash("error", "That customer was not found.");
        redirect("admin/customers.php");
    }

    $q = function (string $sql) use ($pdo, $view) {
        $s = $pdo->prepare($sql);
        $s->execute([$view["user_id"]]);
        return $s->fetchAll();
    };

    $orders = $q("SELECT o.order_id, o.order_date, o.status, o.total_amount, p.payment_status
                  FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id
                  WHERE o.user_id = ? ORDER BY o.order_id DESC");
    $appointments = $q("SELECT appointment_type, appointment_date, TIME_FORMAT(start_time, '%H:%i') AS t, status
                        FROM appointments WHERE user_id = ? ORDER BY appointment_date DESC");
    $requests = $q("SELECT request_id, preferred_hairstyle, quotation, status, request_date
                    FROM custom_wig_requests WHERE user_id = ? ORDER BY request_id DESC");
    $exchanges = $q("SELECT exchange_id, order_id, status, request_date FROM exchange_requests WHERE customer_user_id = ? ORDER BY exchange_id DESC");

    $spent = 0.0;
    foreach ($orders as $o) {
        if ($o["payment_status"] === "Paid" && $o["status"] !== "Cancelled") {
            $spent += (float) $o["total_amount"];
        }
    }
}

/* ======================================================================
   List with search, filter and paging
   ====================================================================== */
$search = trim($_GET["q"] ?? "");
$filter = $_GET["status"] ?? "";
$page = max(1, (int) ($_GET["page"] ?? 1));
$perPage = 15;

$where = ["u.user_id NOT IN (SELECT user_id FROM admins)"];
$params = [];

if ($search !== "") {
    $like = "%" . addcslashes($search, "%_\\") . "%";
    $where[] = "(CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)";
    array_push($params, $like, $like, $like);
}
if ($filter === "active") {
    $where[] = "u.is_active = 1";
} elseif ($filter === "disabled") {
    $where[] = "u.is_active = 0";
}

$whereSql = implode(" AND ", $where);

$total = $pdo->prepare("SELECT COUNT(*) FROM users u JOIN customers c ON c.user_id = u.user_id WHERE $whereSql");
$total->execute($params);
$total = (int) $total->fetchColumn();
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);

$list = $pdo->prepare(
    "SELECT u.user_id, u.first_name, u.last_name, u.email, u.phone, u.created_at, u.is_active,
            (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.user_id AND o.status <> 'Cancelled') AS orders,
            (SELECT COALESCE(SUM(o.total_amount), 0) FROM orders o JOIN payments p ON p.order_id = o.order_id
              WHERE o.user_id = u.user_id AND p.payment_status = 'Paid' AND o.status <> 'Cancelled') AS spent
     FROM users u JOIN customers c ON c.user_id = u.user_id
     WHERE $whereSql
     ORDER BY u.created_at DESC, u.user_id DESC
     LIMIT $perPage OFFSET " . (($page - 1) * $perPage)
);
$list->execute($params);
$customers = $list->fetchAll();

$stats = $pdo->query(
    "SELECT COUNT(*) AS total,
            SUM(u.created_at > (NOW() - INTERVAL 30 DAY)) AS recent,
            SUM(u.is_active = 0) AS disabled,
            SUM(EXISTS (SELECT 1 FROM orders o WHERE o.user_id = u.user_id AND o.status <> 'Cancelled')) AS buyers
     FROM users u JOIN customers c ON c.user_id = u.user_id
     WHERE u.user_id NOT IN (SELECT user_id FROM admins)"
)->fetch();

function page_url(int $n): string
{
    $query = $_GET;
    $query["page"] = $n;
    return "customers.php?" . http_build_query($query);
}

$messages = flash_take();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customers | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f7f7f7;
            color: #222;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 250px;
            height: 100vh;
            background: #111;
            color: white;
            padding-top: 25px;
        }

        .logo {
            font-size: 25px;
            font-weight: bold;
            padding: 0 25px 35px;
        }

        .sidebar a {
            display: block;
            padding: 18px 25px;
            color: white;
            text-decoration: none;
            font-size: 17px;
        }

        .sidebar a:hover {
            background: #2b2b2b;
        }

        .sidebar a.active {
            background: #2b2b2b;
        }

        /* MAIN */

        .main {
            margin-left: 250px;
            padding: 40px;
        }

        .page-header {
            margin-bottom: 30px;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 32px;
        }

        .page-header p {
            margin: 0;
            color: #666;
        }

        /* CARD */

        .card {
            background: white;
            border-radius: 18px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.06);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 25px;
        }

        /* TABLE */

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }

        th {
            background: #f2f2f2;
            text-align: left;
            padding: 16px;
            font-size: 15px;
        }

        td {
            padding: 16px;
            border-bottom: 1px solid #e5e5e5;
            vertical-align: middle;
        }

        tr:hover {
            background: #fafafa;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .confirmed {
            background: #d9f2df;
            color: #1f6b32;
        }

        .completed {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancelled {
            background: #f8d7da;
            color: #842029;
        }

        /* ACTIONS */

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        button {
            border: none;
            border-radius: 8px;
            padding: 9px 13px;
            cursor: pointer;
            font-size: 13px;
        }

        .confirm-btn {
            background: #111;
            color: white;
        }

        .complete-btn {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancel-btn {
            background: #f1f1f1;
            color: #842029;
        }

        button:hover {
            opacity: 0.85;
        }

        .notes {
            max-width: 250px;
            line-height: 1.5;
            color: #555;
        }

        .no-appointments {
            text-align: center;
            padding: 50px;
            color: #777;
        }

        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {
                width: 200px;
            }

            .main {
                margin-left: 200px;
                padding: 25px;
            }

        }

    
        /* ---- customers page ---- */
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat { background: #fff; border-radius: 14px; padding: 20px; box-shadow: 0 3px 15px rgba(0,0,0,0.06); }
        .stat strong { display: block; font-size: 28px; margin-bottom: 4px; }
        .stat span { color: #666; font-size: 14px; }
        .toolbar { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 20px; }
        .toolbar input, .toolbar select, .form-grid input, .form-grid textarea { padding: 11px 12px; border: 1px solid #ccc; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .toolbar input[type=search] { flex: 1; min-width: 220px; }
        .btn { display: inline-block; border: none; border-radius: 8px; padding: 10px 16px; cursor: pointer; font-size: 14px; text-decoration: none; }
        .btn-black { background: #111; color: #fff; }
        .btn-light { background: #f1f1f1; color: #222; }
        .btn-danger { background: #f8d7da; color: #842029; }
        .disabled-pill { background: #f8d7da; color: #842029; }
        .active-pill { background: #d9f2df; color: #1f6b32; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; }
        .alert-success { background: #d9f2df; color: #1f6b32; }
        .alert-error { background: #f8d7da; color: #842029; }
        .alert-info { background: #d9eaf7; color: #1d5276; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
        .form-grid label { display: block; font-size: 13px; font-weight: bold; margin-bottom: 6px; }
        .form-grid .full { grid-column: 1 / -1; }
        .form-grid input, .form-grid textarea { width: 100%; }
        .two-col { display: grid; grid-template-columns: 1.3fr 1fr; gap: 24px; align-items: start; margin-bottom: 24px; }
        .card + .card { margin-top: 24px; }
        .two-col .card + .card { margin-top: 24px; }
        .pager { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 20px; }
        .pager a, .pager span { padding: 8px 13px; border-radius: 8px; background: #f1f1f1; color: #222; text-decoration: none; font-size: 14px; }
        .pager .current { background: #111; color: #fff; }
        .small-table table { min-width: 600px; }
        .muted { color: #777; font-size: 13px; }
        a.plain { color: #111; }
        @media (max-width: 1100px) { .two-col { grid-template-columns: 1fr; } }
        @media (max-width: 700px) { .form-grid { grid-template-columns: 1fr; } }
</style>
</head>
<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">

    <div class="page-header">
        <h1><?= $view ? h($view["first_name"] . " " . $view["last_name"]) : "Customers" ?></h1>
        <p><?= $view ? '<a class="plain" href="customers.php">← All customers</a>' : "Search, view and manage your customers." ?></p>
    </div>

    <?php foreach ($messages as $m): ?>
        <div class="alert alert-<?= h($m["type"]) ?>" role="alert"><?= h($m["message"]) ?></div>
    <?php endforeach; ?>

<?php if ($view): ?>

    <div class="stats">
        <div class="stat"><strong><?= count($orders) ?></strong><span>Orders</span></div>
        <div class="stat"><strong>R <?= h(number_format($spent, 2)) ?></strong><span>Paid so far</span></div>
        <div class="stat"><strong><?= count($appointments) ?></strong><span>Appointments</span></div>
        <div class="stat"><strong><?= h(date("j M Y", strtotime($view["created_at"]))) ?></strong><span>Joined</span></div>
    </div>

    <div class="two-col">

        <div class="card">
            <h2>Details
                <span class="status <?= (int) $view["is_active"] ? "active-pill" : "disabled-pill" ?>" style="margin-left:8px">
                    <?= (int) $view["is_active"] ? "Active" : "Disabled" ?>
                </span>
            </h2>

            <form method="POST" action="customers.php" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="user_id" value="<?= (int) $view["user_id"] ?>">
                <input type="hidden" name="action" value="save">
                <div><label for="first_name">First name</label><input id="first_name" name="first_name" value="<?= h($view["first_name"]) ?>" required></div>
                <div><label for="last_name">Last name</label><input id="last_name" name="last_name" value="<?= h($view["last_name"]) ?>" required></div>
                <div><label for="email">Email</label><input id="email" type="email" name="email" value="<?= h($view["email"]) ?>" required></div>
                <div><label for="phone">Phone</label><input id="phone" name="phone" value="<?= h($view["phone"]) ?>"></div>
                <div class="full"><label for="address">Address</label><textarea id="address" name="address" rows="3"><?= h($view["address"]) ?></textarea></div>
                <div class="full"><button type="submit" class="btn btn-black">Save changes</button></div>
            </form>
        </div>

        <div class="card">
            <h2>Account actions</h2>

            <div class="actions" style="flex-direction:column;align-items:stretch">

                <form method="POST" action="customers.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user_id" value="<?= (int) $view["user_id"] ?>">
                    <input type="hidden" name="action" value="reset">
                    <button type="submit" class="btn btn-light" style="width:100%">Email a password reset link</button>
                </form>

                <form method="POST" action="customers.php"
                      onsubmit="return confirm('<?= (int) $view["is_active"] ? "Disable this account? The customer will be logged out and can no longer log in." : "Enable this account again?" ?>');">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user_id" value="<?= (int) $view["user_id"] ?>">
                    <input type="hidden" name="action" value="toggle">
                    <?php if ((int) $view["is_active"]): ?>
                        <label for="reason" style="font-weight:bold;font-size:13px">Reason (the customer is told this)</label>
                        <textarea id="reason" name="reason" rows="2" maxlength="300" required placeholder="e.g. Repeated chargebacks, or the customer asked us to close the account" style="width:100%;padding:10px;border:1px solid #ccc;border-radius:10px;margin:6px 0"></textarea>
                    <?php elseif (!empty($view["disabled_reason"])): ?>
                        <p class="muted">Disabled <?= h($view["disabled_at"]) ?>. Reason: <?= h($view["disabled_reason"]) ?></p>
                    <?php endif; ?>
                    <label style="display:flex;gap:8px;align-items:center;margin:6px 0 10px;font-size:14px"><input type="checkbox" name="notify" value="1" checked style="width:auto"> Email the customer about this</label>
                    <button type="submit" class="btn <?= (int) $view["is_active"] ? "btn-danger" : "btn-black" ?>" style="width:100%">
                        <?= (int) $view["is_active"] ? "Disable account" : "Enable account" ?>
                    </button>
                </form>

                <?php if (empty($view["email_verified_at"])): ?>
                    <p class="muted" style="margin:14px 0 6px">This customer has not confirmed their email address yet.</p>
                    <form method="POST" action="customers.php" onsubmit="return confirm('Mark this email as confirmed? Only do this if you know the address is theirs.');">
                        <?= csrf_field() ?>
                        <input type="hidden" name="user_id" value="<?= (int) $view["user_id"] ?>">
                        <input type="hidden" name="action" value="verify">
                        <button type="submit" class="btn btn-light" style="width:100%">Mark email as confirmed</button>
                    </form>
                <?php endif; ?>

            </div>

            <h2 style="margin-top:28px">Delete customer</h2>
            <?php if (count($orders) > 0): ?>
                <p class="muted">This customer has orders, so the account can't be deleted (that would erase your sales records). Disable it instead.</p>
            <?php else: ?>
                <p class="muted">Permanently deletes this customer and their cart, appointments and requests. Type their email to confirm.</p>
                <form method="POST" action="customers.php">
                    <?= csrf_field() ?>
                    <input type="hidden" name="user_id" value="<?= (int) $view["user_id"] ?>">
                    <input type="hidden" name="action" value="delete">
                    <div class="form-grid"><div class="full"><input name="confirm_email" placeholder="<?= h($view["email"]) ?>" autocomplete="off" required></div>
                    <div class="full"><button type="submit" class="btn btn-danger">Delete permanently</button></div></div>
                </form>
            <?php endif; ?>
        </div>

    </div>

    <div class="card small-table">
        <h2>Orders</h2>
        <div class="table-container">
        <?php if (!$orders): ?><p class="muted">No orders yet.</p><?php else: ?>
            <table>
                <thead><tr><th>Order</th><th>Date</th><th>Status</th><th>Payment</th><th>Total</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($orders as $o): ?>
                    <tr>
                        <td>#<?= (int) $o["order_id"] ?></td>
                        <td><?= h(date("j M Y", strtotime($o["order_date"]))) ?></td>
                        <td><?= h($o["status"]) ?></td>
                        <td><?= h($o["payment_status"] ?? "-") ?></td>
                        <td>R <?= h(number_format((float) $o["total_amount"], 2)) ?></td>
                        <td><a class="plain" href="orders.php?view=<?= (int) $o["order_id"] ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        </div>
    </div>

    <div class="card small-table">
        <h2>Appointments</h2>
        <div class="table-container">
        <?php if (!$appointments): ?><p class="muted">None.</p><?php else: ?>
            <table><thead><tr><th>Type</th><th>Date</th><th>Time</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($appointments as $a): ?>
                <tr><td><?= h($a["appointment_type"]) ?></td><td><?= h(date("D j M Y", strtotime($a["appointment_date"]))) ?></td><td><?= h($a["t"]) ?></td><td><?= h($a["status"]) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
        </div>
    </div>

    <div class="card small-table">
        <h2>Custom requests &amp; exchanges</h2>
        <div class="table-container">
        <?php if (!$requests && !$exchanges): ?><p class="muted">None.</p><?php else: ?>
            <table><thead><tr><th>Type</th><th>Reference</th><th>Date</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($requests as $r): ?>
                <tr><td>Custom request</td><td>#<?= (int) $r["request_id"] ?> <?= h($r["preferred_hairstyle"]) ?><?= $r["quotation"] !== null ? " (quote R " . h(number_format((float) $r["quotation"], 2)) . ")" : "" ?></td>
                    <td><?= h(date("j M Y", strtotime($r["request_date"]))) ?></td><td><?= h($r["status"]) ?></td></tr>
            <?php endforeach; ?>
            <?php foreach ($exchanges as $x): ?>
                <tr><td>Exchange</td><td>Order #<?= (int) $x["order_id"] ?></td><td><?= h(date("j M Y", strtotime($x["request_date"]))) ?></td><td><?= h($x["status"]) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        <?php endif; ?>
        </div>
    </div>

<?php else: ?>

    <div class="stats">
        <div class="stat"><strong><?= (int) $stats["total"] ?></strong><span>Customers</span></div>
        <div class="stat"><strong><?= (int) $stats["recent"] ?></strong><span>Joined in the last 30 days</span></div>
        <div class="stat"><strong><?= (int) $stats["buyers"] ?></strong><span>Have placed an order</span></div>
        <div class="stat"><strong><?= (int) $stats["disabled"] ?></strong><span>Disabled accounts</span></div>
    </div>

    <div class="card">

        <form method="GET" action="customers.php" class="toolbar">
            <input type="search" name="q" value="<?= h($search) ?>" placeholder="Search name, email or phone" aria-label="Search customers">
            <select name="status" aria-label="Filter by status">
                <option value="">All accounts</option>
                <option value="active" <?= $filter === "active" ? "selected" : "" ?>>Active</option>
                <option value="disabled" <?= $filter === "disabled" ? "selected" : "" ?>>Disabled</option>
            </select>
            <button type="submit" class="btn btn-black">Search</button>
            <?php if ($search !== "" || $filter !== ""): ?><a href="customers.php" class="btn btn-light">Clear</a><?php endif; ?>
        </form>

        <p class="muted"><?= $total ?> customer<?= $total === 1 ? "" : "s" ?> found</p>

        <div class="table-container">
        <?php if (!$customers): ?>
            <p class="no-appointments">No customers match.</p>
        <?php else: ?>
            <table>
                <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Joined</th><th>Orders</th><th>Paid</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($customers as $c): ?>
                    <tr>
                        <td><strong><?= h($c["first_name"] . " " . $c["last_name"]) ?></strong></td>
                        <td><?= h($c["email"]) ?></td>
                        <td><?= h($c["phone"] ?: "-") ?></td>
                        <td><?= h(date("j M Y", strtotime($c["created_at"]))) ?></td>
                        <td><?= (int) $c["orders"] ?></td>
                        <td>R <?= h(number_format((float) $c["spent"], 2)) ?></td>
                        <td><span class="status <?= (int) $c["is_active"] ? "active-pill" : "disabled-pill" ?>"><?= (int) $c["is_active"] ? "Active" : "Disabled" ?></span></td>
                        <td><a class="btn btn-light" href="customers.php?view=<?= (int) $c["user_id"] ?>">Manage</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        </div>

        <?php if ($pages > 1): ?>
            <div class="pager">
                <?php for ($n = 1; $n <= $pages; $n++): ?>
                    <?php if ($n === $page): ?><span class="current"><?= $n ?></span><?php else: ?><a href="<?= h(page_url($n)) ?>"><?= $n ?></a><?php endif; ?>
                <?php endfor; ?>
            </div>
        <?php endif; ?>

    </div>

<?php endif; ?>

</div>
</body>
</html>
