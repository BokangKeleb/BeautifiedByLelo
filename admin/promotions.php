<?php

require_once "../includes/admin_auth.php";

/*
 * Promotions: create sales that apply to ALL wigs, one category, or
 * selected wigs. Customers see the sale price in the shop, the cart and
 * at checkout. If two promotions cover the same wig, the bigger saving wins.
 */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

$categories = $pdo->query("SELECT category_id, name FROM categories ORDER BY category_id")->fetchAll();
$products = $pdo->query("SELECT product_id, name, category_id, base_price FROM products WHERE is_active = 1 ORDER BY name")->fetchAll();
$validProducts = array_map("intval", array_column($products, "product_id"));
$validCats = array_map("intval", array_column($categories, "category_id"));

/* ======================================================================
   POST: save / pause-resume / delete
   ====================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";
    $id = (int) ($_POST["promotion_id"] ?? 0);

    if ($action === "toggle") {
        $pdo->prepare("UPDATE promotions SET status = IF(status = 'Active', 'Paused', 'Active') WHERE promotion_id = ?")->execute([$id]);
        flash("success", "Promotion updated.");
        redirect("admin/promotions.php");
    }

    if ($action === "delete") {
        $pdo->prepare("DELETE FROM promotion_products WHERE promotion_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM promotions WHERE promotion_id = ?")->execute([$id]);
        flash("success", "Promotion deleted.");
        redirect("admin/promotions.php");
    }

    if ($action === "save") {

        $name = trim($_POST["name"] ?? "");
        $desc = trim($_POST["description"] ?? "");
        $type = $_POST["discount_type"] ?? "";
        $value = $_POST["discount_value"] ?? "";
        $start = $_POST["start_date"] ?? "";
        $end = $_POST["end_date"] ?? "";
        $applies = $_POST["applies_to"] ?? "";
        $cat = (int) ($_POST["category_id"] ?? 0);
        $picked = array_values(array_intersect(array_map("intval", (array) ($_POST["product_ids"] ?? [])), $validProducts));
        $errors = [];

        $okDate = fn($d) => ($x = DateTime::createFromFormat("!Y-m-d", $d)) && $x->format("Y-m-d") === $d;

        if (mb_strlen($name) < 3 || mb_strlen($name) > 100) { $errors[] = "Give the promotion a name (3 to 100 characters)."; }
        if (mb_strlen($desc) > 300) { $errors[] = "The description can be at most 300 characters."; }
        if (!in_array($type, ["Percentage", "Fixed"], true)) { $errors[] = "Choose a discount type."; }
        if (!is_numeric($value) || $value <= 0) {
            $errors[] = "Enter a discount amount above zero.";
        } elseif ($type === "Percentage" && $value > 90) {
            $errors[] = "A percentage discount can be at most 90%.";
        } elseif ($type === "Fixed" && $value > 50000) {
            $errors[] = "That fixed discount is too large.";
        }
        if (!$okDate($start) || !$okDate($end)) {
            $errors[] = "Enter a valid start and end date.";
        } elseif ($end < $start) {
            $errors[] = "The end date can't be before the start date.";
        }
        if (!in_array($applies, ["All", "Category", "Selected"], true)) { $errors[] = "Choose what the promotion applies to."; }
        if ($applies === "Category" && !in_array($cat, $validCats, true)) { $errors[] = "Choose a category."; }
        if ($applies === "Selected" && !$picked) { $errors[] = "Tick at least one wig."; }

        if ($errors) {
            flash("error", implode(" ", $errors));
            $_SESSION["promo_form"] = $_POST;
            redirect("admin/promotions.php?" . ($id ? "edit=$id" : "new=1"));
        }

        $pdo->beginTransaction();

        if ($id) {
            $pdo->prepare("UPDATE promotions SET name=?, description=?, discount_type=?, discount_value=?, start_date=?, end_date=?, applies_to=?, category_id=? WHERE promotion_id=?")
                ->execute([$name, $desc ?: null, $type, $value, $start, $end, $applies, $applies === "Category" ? $cat : null, $id]);
            $pdo->prepare("DELETE FROM promotion_products WHERE promotion_id = ?")->execute([$id]);
        } else {
            $pdo->prepare("INSERT INTO promotions (name, description, discount_type, discount_value, start_date, end_date, status, applies_to, category_id) VALUES (?,?,?,?,?,?, 'Active', ?, ?)")
                ->execute([$name, $desc ?: null, $type, $value, $start, $end, $applies, $applies === "Category" ? $cat : null]);
            $id = (int) $pdo->lastInsertId();
        }

        if ($applies === "Selected") {
            $ins = $pdo->prepare("INSERT INTO promotion_products (promotion_id, product_id) VALUES (?, ?)");
            foreach ($picked as $pid) { $ins->execute([$id, $pid]); }
        }

        $pdo->commit();
        unset($_SESSION["promo_form"]);
        flash("success", "Promotion saved.");
        redirect("admin/promotions.php");
    }

    redirect("admin/promotions.php");
}

/* ======================================================================
   Data for the page
   ====================================================================== */
$editing = null;
$form = null;

if (isset($_GET["edit"]) || isset($_GET["new"])) {

    if (isset($_GET["edit"])) {
        $stmt = $pdo->prepare("SELECT * FROM promotions WHERE promotion_id = ?");
        $stmt->execute([(int) $_GET["edit"]]);
        $editing = $stmt->fetch();
        if (!$editing) { redirect("admin/promotions.php"); }
        $sel = $pdo->prepare("SELECT product_id FROM promotion_products WHERE promotion_id = ?");
        $sel->execute([$editing["promotion_id"]]);
        $editing["product_ids"] = array_map("intval", $sel->fetchAll(PDO::FETCH_COLUMN));
    }

    $old = $_SESSION["promo_form"] ?? null;
    unset($_SESSION["promo_form"]);

    $form = $old ? [
        "name" => $old["name"] ?? "", "description" => $old["description"] ?? "", "discount_type" => $old["discount_type"] ?? "Percentage",
        "discount_value" => $old["discount_value"] ?? "", "start_date" => $old["start_date"] ?? "", "end_date" => $old["end_date"] ?? "",
        "applies_to" => $old["applies_to"] ?? "Selected", "category_id" => (int) ($old["category_id"] ?? 0),
        "product_ids" => array_map("intval", (array) ($old["product_ids"] ?? [])),
    ] : ($editing ?: [
        "name" => "", "description" => "", "discount_type" => "Percentage", "discount_value" => "", "start_date" => date("Y-m-d"),
        "end_date" => date("Y-m-d", strtotime("+14 days")), "applies_to" => "All", "category_id" => 0, "product_ids" => [],
    ]);
}

$promos = $pdo->query("SELECT * FROM promotions ORDER BY start_date DESC, promotion_id DESC")->fetchAll();
$today = date("Y-m-d");
$catNames = array_column($categories, "name", "category_id");
$prodNames = array_column($products, "name", "product_id");

foreach ($promos as &$p) {
    $p["ids"] = [];
    if ($p["applies_to"] === "Selected") {
        $s = $pdo->prepare("SELECT product_id FROM promotion_products WHERE promotion_id = ?");
        $s->execute([$p["promotion_id"]]);
        $p["ids"] = array_map("intval", $s->fetchAll(PDO::FETCH_COLUMN));
    }
    $p["state"] = $p["status"] !== "Active" ? "paused" : ($today < $p["start_date"] ? "scheduled" : ($today > $p["end_date"] ? "ended" : "live"));
}
unset($p);

function badge_text(array $p): string
{
    return $p["discount_type"] === "Percentage"
        ? rtrim(rtrim(number_format((float) $p["discount_value"], 2), "0"), ".") . "% OFF"
        : "R " . number_format((float) $p["discount_value"], 0) . " OFF";
}

$groups = ["live" => "Live now", "scheduled" => "Scheduled", "paused" => "Paused", "ended" => "Ended"];
$messages = flash_take();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Promotions | Beautified By Lelo</title>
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

    
        .btn { display: inline-block; border: none; border-radius: 8px; padding: 10px 16px; cursor: pointer; font-size: 14px; text-decoration: none; }
        .btn-black { background: #111; color: #fff; }
        .btn-light { background: #f1f1f1; color: #222; }
        .btn-danger { background: #f8d7da; color: #842029; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; }
        .alert-success { background: #d9f2df; color: #1f6b32; }
        .alert-error { background: #f8d7da; color: #842029; }
        .head-row { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; margin-bottom: 30px; }
        .head-row .page-header { margin: 0; }
        .section-title { font-size: 18px; margin: 34px 0 14px; }
        .promo-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; }
        .promo { background: #fff; border-radius: 18px; box-shadow: 0 3px 15px rgba(0,0,0,0.06); overflow: hidden; display: flex; flex-direction: column; }
        .promo-top { display: flex; align-items: center; gap: 16px; padding: 22px; background: linear-gradient(135deg, #1b1b1b, #3a2e1d); color: #fff; }
        .promo.is-off .promo-top { background: linear-gradient(135deg, #8a8a8a, #b5b5b5); }
        .promo-badge { min-width: 86px; min-height: 64px; border-radius: 99px; padding: 6px 16px; background: #c9a24d; color: #111; display: grid; place-items: center; font-size: 22px; font-weight: bold; text-align: center; line-height: 1.1; white-space: nowrap; }
        .promo-top h3 { margin: 0 0 6px; font-size: 19px; }
        .promo-top p { margin: 0; opacity: .85; font-size: 13px; }
        .promo-body { padding: 18px 22px; flex: 1; }
        .chips { display: flex; gap: 6px; flex-wrap: wrap; margin: 10px 0; }
        .chip { background: #f2efe8; border-radius: 99px; padding: 4px 11px; font-size: 12px; }
        .promo-foot { padding: 14px 22px 20px; display: flex; gap: 8px; flex-wrap: wrap; }
        .state { display: inline-block; padding: 4px 11px; border-radius: 99px; font-size: 12px; font-weight: bold; }
        .state-live { background: #d9f2df; color: #1f6b32; }
        .state-scheduled { background: #d9eaf7; color: #1d5276; }
        .state-ended { background: #eee; color: #666; }
        .state-paused { background: #fff3cd; color: #856404; }
        .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
        .form-grid label.l { display: block; font-size: 13px; font-weight: bold; margin-bottom: 6px; }
        .form-grid input[type=text], .form-grid input[type=number], .form-grid input[type=date], .form-grid select, .form-grid textarea { width: 100%; padding: 11px 12px; border: 1px solid #ccc; border-radius: 8px; font: inherit; font-size: 14px; background: #fff; }
        .form-grid .full { grid-column: 1 / -1; }
        .product-pick { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 8px; max-height: 260px; overflow: auto; padding: 4px; }
        .product-pick label { display: flex; gap: 8px; align-items: center; padding: 9px 11px; border: 1px solid #e3e3e3; border-radius: 8px; font-size: 14px; cursor: pointer; }
        .preview { background: #faf7ef; border: 1px dashed #c9a24d; border-radius: 12px; padding: 16px 18px; }
        .preview ul { margin: 8px 0 0; padding-left: 18px; line-height: 1.8; }
        .preview s { color: #888; }
        .muted { color: #777; font-size: 13px; }
        @media (max-width: 800px) { .form-grid { grid-template-columns: 1fr; } }
</style>
</head>
<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">

    <div class="head-row">
        <div class="page-header">
            <h1>Promotions</h1>
            <p>Run a sale on all wigs, a category, or hand-picked wigs.</p>
        </div>
        <?php if (!$form): ?><a href="promotions.php?new=1" class="btn btn-black">+ New promotion</a><?php endif; ?>
    </div>

    <?php foreach ($messages as $m): ?>
        <div class="alert alert-<?= h($m["type"]) ?>" role="alert"><?= h($m["message"]) ?></div>
    <?php endforeach; ?>

<?php if ($form): ?>

    <div class="card">
        <h2><?= $editing ? "Edit promotion" : "New promotion" ?></h2>

        <form method="POST" action="promotions.php" class="form-grid" id="promo-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="promotion_id" value="<?= (int) ($editing["promotion_id"] ?? 0) ?>">

            <div class="full"><label class="l" for="name">Promotion name</label>
                <input type="text" id="name" name="name" value="<?= h($form["name"]) ?>" maxlength="100" placeholder="e.g. Summer Sale" required></div>

            <div class="full"><label class="l" for="description">Short description (shown to customers)</label>
                <input type="text" id="description" name="description" value="<?= h($form["description"]) ?>" maxlength="300" placeholder="e.g. Save on every lace front wig this month"></div>

            <div><label class="l" for="discount_type">Discount type</label>
                <select id="discount_type" name="discount_type">
                    <option value="Percentage" <?= $form["discount_type"] === "Percentage" ? "selected" : "" ?>>Percentage off (%)</option>
                    <option value="Fixed" <?= $form["discount_type"] === "Fixed" ? "selected" : "" ?>>Fixed amount off (R)</option>
                </select></div>

            <div><label class="l" for="discount_value">Amount</label>
                <input type="number" id="discount_value" name="discount_value" value="<?= h($form["discount_value"]) ?>" min="1" max="50000" step="0.01" required>
                <span class="muted" id="value-hint">Percentage, e.g. 15 for 15% off.</span></div>

            <div><label class="l" for="start_date">Starts</label>
                <input type="date" id="start_date" name="start_date" value="<?= h($form["start_date"]) ?>" required></div>

            <div><label class="l" for="end_date">Ends (last day)</label>
                <input type="date" id="end_date" name="end_date" value="<?= h($form["end_date"]) ?>" required></div>

            <div class="full"><label class="l" for="applies_to">Applies to</label>
                <select id="applies_to" name="applies_to">
                    <option value="All" <?= $form["applies_to"] === "All" ? "selected" : "" ?>>Every wig in the shop</option>
                    <option value="Category" <?= $form["applies_to"] === "Category" ? "selected" : "" ?>>One category</option>
                    <option value="Selected" <?= $form["applies_to"] === "Selected" ? "selected" : "" ?>>Selected wigs</option>
                </select></div>

            <div class="full" id="cat-box"><label class="l" for="category_id">Category</label>
                <select id="category_id" name="category_id">
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int) $c["category_id"] ?>" <?= (int) $form["category_id"] === (int) $c["category_id"] ? "selected" : "" ?>><?= h($c["name"]) ?></option>
                    <?php endforeach; ?>
                </select></div>

            <div class="full" id="prod-box"><label class="l">Choose the wigs</label>
                <div class="product-pick">
                    <?php foreach ($products as $pr): ?>
                        <label><input type="checkbox" name="product_ids[]" value="<?= (int) $pr["product_id"] ?>" <?= in_array((int) $pr["product_id"], $form["product_ids"], true) ? "checked" : "" ?>>
                            <?= h($pr["name"]) ?> <span class="muted">R <?= h(number_format((float) $pr["base_price"], 0)) ?></span></label>
                    <?php endforeach; ?>
                </div></div>

            <div class="full preview" id="preview" aria-live="polite">
                <strong>Preview</strong>
                <ul id="preview-list"></ul>
            </div>

            <div class="full"><button type="submit" class="btn btn-black">Save promotion</button>
                <a href="promotions.php" class="btn btn-light">Cancel</a></div>
        </form>

        <p class="muted" style="margin-top:18px">If two promotions cover the same wig, the customer gets the bigger saving (promotions don't add together). Sale prices are rounded to whole rand.</p>
    </div>

    <script>
    (function () {
        var products = <?= json_encode(array_map(fn($p) => ["id" => (int) $p["product_id"], "name" => $p["name"], "cat" => (int) $p["category_id"], "price" => (float) $p["base_price"]], $products)) ?>;
        var f = document.getElementById("promo-form");
        var list = document.getElementById("preview-list");

        function rand(n) { return "R " + Math.round(n).toLocaleString("en-ZA").replace(/\s/g, ","); }

        function update() {
            var applies = f.applies_to.value;
            document.getElementById("cat-box").style.display = applies === "Category" ? "" : "none";
            document.getElementById("prod-box").style.display = applies === "Selected" ? "" : "none";
            document.getElementById("value-hint").textContent = f.discount_type.value === "Percentage" ? "Percentage, e.g. 15 for 15% off." : "Rand amount taken off each wig, e.g. 200.";

            var v = parseFloat(f.discount_value.value);
            var picked = Array.prototype.map.call(f.querySelectorAll("input[name='product_ids[]']:checked"), function (c) { return parseInt(c.value, 10); });
            var cat = parseInt(f.category_id.value, 10);

            var covered = products.filter(function (p) {
                return applies === "All" || (applies === "Category" && p.cat === cat) || (applies === "Selected" && picked.indexOf(p.id) !== -1);
            });

            list.innerHTML = "";
            if (isNaN(v) || v <= 0) { list.innerHTML = "<li>Enter an amount to see the new prices.</li>"; return; }
            if (!covered.length) { list.innerHTML = "<li>No wigs selected yet.</li>"; return; }

            covered.slice(0, 5).forEach(function (p) {
                var sale = f.discount_type.value === "Percentage" ? p.price * (1 - v / 100) : p.price - v;
                sale = Math.max(1, Math.round(sale));
                var li = document.createElement("li");
                li.innerHTML = "";
                var name = document.createTextNode(p.name + ": ");
                var old = document.createElement("s"); old.textContent = rand(p.price);
                li.appendChild(name); li.appendChild(old); li.appendChild(document.createTextNode(" → " + rand(sale)));
                list.appendChild(li);
            });
            if (covered.length > 5) { var more = document.createElement("li"); more.textContent = "…and " + (covered.length - 5) + " more"; list.appendChild(more); }
        }

        f.addEventListener("input", update);
        f.addEventListener("change", update);
        update();
    })();
    </script>

<?php else: ?>

    <?php if (!$promos): ?>
        <div class="card"><p>No promotions yet. Click <strong>+ New promotion</strong> to create your first sale.</p></div>
    <?php endif; ?>

    <?php foreach ($groups as $state => $label):
        $rows = array_filter($promos, fn($p) => $p["state"] === $state);
        if (!$rows) { continue; } ?>

        <h2 class="section-title"><?= h($label) ?> (<?= count($rows) ?>)</h2>
        <div class="promo-grid">
        <?php foreach ($rows as $p): ?>
            <article class="promo <?= in_array($state, ["ended", "paused"], true) ? "is-off" : "" ?>">
                <div class="promo-top">
                    <div class="promo-badge"><?= h(badge_text($p)) ?></div>
                    <div><h3><?= h($p["name"]) ?></h3><p><?= h($p["description"] ?: "No description") ?></p></div>
                </div>
                <div class="promo-body">
                    <span class="state state-<?= h($state) ?>"><?= h(ucfirst($state)) ?></span>
                    <p class="muted" style="margin:10px 0 0"><?= h(date("j M Y", strtotime($p["start_date"]))) ?> – <?= h(date("j M Y", strtotime($p["end_date"]))) ?></p>
                    <div class="chips">
                        <?php if ($p["applies_to"] === "All"): ?><span class="chip">Every wig</span>
                        <?php elseif ($p["applies_to"] === "Category"): ?><span class="chip">Category: <?= h($catNames[$p["category_id"]] ?? "(removed)") ?></span>
                        <?php else: foreach ($p["ids"] as $pid): ?><span class="chip"><?= h($prodNames[$pid] ?? "Wig #$pid") ?></span><?php endforeach; endif; ?>
                    </div>
                </div>
                <div class="promo-foot">
                    <a class="btn btn-light" href="promotions.php?edit=<?= (int) $p["promotion_id"] ?>">Edit</a>
                    <form method="POST" action="promotions.php">
                        <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="promotion_id" value="<?= (int) $p["promotion_id"] ?>">
                        <button class="btn btn-light"><?= $p["status"] === "Active" ? "Pause" : "Resume" ?></button>
                    </form>
                    <form method="POST" action="promotions.php" onsubmit="return confirm('Delete this promotion? Prices go back to normal.');">
                        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="promotion_id" value="<?= (int) $p["promotion_id"] ?>">
                        <button class="btn btn-danger">Delete</button>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
        </div>

    <?php endforeach; ?>

<?php endif; ?>

</div>
</body>
</html>
