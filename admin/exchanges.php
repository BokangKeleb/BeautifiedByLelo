<?php

require_once "../includes/admin_auth.php";
require_once "../includes/images.php";
require_once "../includes/orders.php";

if (!isset($conn) || $conn->connect_error) {
    die("Database connection not found.");
}


/*
|--------------------------------------------------------------------------
| UPDATE EXCHANGE STATUS
|--------------------------------------------------------------------------
*/

require_once "../includes/email_notifications.php";

require_once "../includes/exchanges.php";

/* Every step of an exchange goes through exchange_admin_action() (includes/exchanges.php). */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["exchange_action"])) {   // CSRF is checked by admin_auth.php
    $exchange_id = (int) ($_POST["exchange_id"] ?? 0);
    try {
        flash("success", exchange_admin_action($pdo, $exchange_id, (string) $_POST["exchange_action"], $_POST, (int) admin_id()));
    } catch (DomainException $e) {
        flash("error", $e->getMessage());
    }
    $back = "exchanges.php" . (($_POST["filter"] ?? "") !== "" ? "?status=" . urlencode($_POST["filter"]) : "");
    header("Location: " . $back . "#exchange-" . $exchange_id);
    exit;
}
$exchangeFlashes = flash_take();


/*
|--------------------------------------------------------------------------
| GET EXCHANGE REQUESTS
|--------------------------------------------------------------------------
*/

$exchangeFilters = ['' => 'All requests', 'Pending' => 'To review', 'Approved' => 'Awaiting return', 'Received' => 'Received', 'Replacement Sent' => 'Replacement sent', 'Ready for Collection' => 'Ready to collect', 'Completed' => 'Completed', 'Rejected' => 'Declined'];
$exchangeFilter = (string) ($_GET['status'] ?? '');
if (!isset($exchangeFilters[$exchangeFilter])) { $exchangeFilter = ''; }
$exchangeWhere = $exchangeFilter === '' ? '' : "WHERE x.status = " . $pdo->quote($exchangeFilter);
// The replacement is always the exact item bought (same product, same variant/length).
$sql = "
    SELECT
        x.exchange_id,
        x.customer_user_id,
        x.order_id,
        x.order_item_id,
        x.replacement_variant_id,
        x.reason,
        x.condition_status,
        x.desired_exchange,
        x.image_1,
        x.image_2,
        x.status,
        x.request_date,
        x.decision_date,
        x.admin_message, x.rejection_reason, x.return_method, x.return_paid_by, x.return_fee,
        x.return_collection_date, x.return_waybill, x.received_at, x.replacement_method,
        x.replacement_waybill, x.replacement_sent_at, x.completed_at AS exchange_completed_at,
        o.completed_at,
        o.delivery_method, o.shipping_address,
        TRIM(CONCAT(COALESCE(cu.first_name, ''), ' ', COALESCE(cu.last_name, ''))) AS customer_name,
        COALESCE(inv.quantity, 0) AS replacement_stock,
        o.status AS order_status,
        bp.name AS bought_name, bv.length AS bought_length,
        rp.name AS replacement_name, rv.length AS replacement_length
    FROM exchange_requests x
    LEFT JOIN orders o ON o.order_id = x.order_id
    LEFT JOIN order_items oi ON oi.order_item_id = x.order_item_id
    LEFT JOIN product_variants bv ON bv.variant_id = oi.variant_id
    LEFT JOIN products bp ON bp.product_id = bv.product_id
    LEFT JOIN product_variants rv ON rv.variant_id = COALESCE(x.replacement_variant_id, oi.variant_id)
    LEFT JOIN products rp ON rp.product_id = rv.product_id
    LEFT JOIN users cu ON cu.user_id = x.customer_user_id
    LEFT JOIN inventory inv ON inv.variant_id = rv.variant_id
    $exchangeWhere
    ORDER BY x.request_date DESC
";

$result = $conn->query($sql);

if (!$result) {
    die("Could not load exchange requests: " . $conn->error);
}

?>

<!DOCTYPE html>

<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Exchanges | Beautified By Lelo</title>
    <?php include __DIR__ . '/../includes/favicon.php'; ?>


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

            width: 240px;

            height: 100vh;

            background: #111;

            color: white;

            padding-top: 25px;
        }


        .logo {

            font-size: 20px;

            font-weight: bold;

            text-align: center; padding: 0 25px 35px;
        }


        .sidebar a {

            display: block;

            padding: 15px 25px;

            color: white;

            text-decoration: none;

            
        }


        .sidebar a:hover {

            background: #2b2b2b;
        }


        .sidebar a.active {

            background: #2b2b2b;
        }


        /* MAIN CONTENT */

        .main {

            margin-left: 240px;

            padding: 35px;
        }


        .page-header {

            margin-bottom: 30px;
        }


        .page-header h1 {

            margin: 0 0 8px;

            font-size: 28px;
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

            min-width: 1300px;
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

            vertical-align: top;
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


        .approved {

            background: #d9f2df;

            color: #1f6b32;
        }


        .rejected {

            background: #f8d7da;

            color: #842029;
        }


        body.bbl-admin .main .status.xs-pending { background: #fff3cd; color: #856404; }
        body.bbl-admin .main .status.xs-approved { background: #e7f0ff; color: #1d4f91; }
        body.bbl-admin .main .status.xs-received { background: #efe7ff; color: #5b3a99; }
        body.bbl-admin .main .status.xs-replacement-sent, body.bbl-admin .main .status.xs-ready-for-collection { background: #e3f4f4; color: #116466; }
        body.bbl-admin .main .status.xs-completed { background: #d9f2df; color: #1f6b32; }
        body.bbl-admin .main .status.xs-rejected { background: #f8d7da; color: #842029; }
        .exchange-flash { padding: 12px 16px; border-radius: 10px; margin: 0 0 16px; background: #e8f5ec; color: #1f6b32; }
        .exchange-flash-error { background: #fdecee; color: #842029; }
        .exchange-actions-cell { min-width: 260px; }
        .xa { display: grid; gap: 8px; }
        .xa details { border: 1px solid #e6e6e6; border-radius: 10px; background: #fff; }
        .xa summary { cursor: pointer; padding: 9px 12px; font-weight: 600; font-size: 13px; list-style: none; }
        .xa summary::-webkit-details-marker { display: none; }
        .xa summary::after { content: "▾"; float: right; color: #888; }
        .xa details[open] summary { border-bottom: 1px solid #eee; }
        .xa form { display: grid; gap: 8px; padding: 12px; }
        .xa fieldset { border: 0; padding: 0; margin: 0; display: grid; gap: 4px; }
        .xa legend, .xa .xa-label { font-size: 12px; font-weight: 600; color: #555; margin-bottom: 2px; padding: 0; }
        .xa label { font-size: 13px; display: flex; gap: 6px; align-items: center; }
        .xa input[type=text], .xa input[type=date], .xa input[type=number], .xa textarea {
            width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #ddd; border-radius: 7px; font: inherit; font-size: 13px;
        }
        .xa input[name$=waybill] { font-family: ui-monospace, Menlo, Consolas, monospace; text-transform: uppercase; }
        .xa [hidden] { display: none !important; }
        .xa-info { font-size: 12.5px; line-height: 1.5; color: #555; background: #f7f7f7; border-radius: 8px; padding: 8px 10px; }
        .xa-info strong { color: #111; }
        .xa-warn { font-size: 12.5px; color: #8a4b00; background: #fff4e5; border-radius: 8px; padding: 8px 10px; }
        .xa-done { font-size: 13px; color: #555; }
        .xa .approve-btn, .xa .reject-btn { width: 100%; }
        .xa .reject-btn { background: #fdecee; }

        .waybill-dialog { border: 0; border-radius: 16px; padding: 0; width: min(460px, calc(100vw - 32px)); box-shadow: 0 24px 60px rgba(0,0,0,.25); }
        .waybill-dialog::backdrop { background: rgba(17,17,17,.45); }
        .waybill-dialog form { padding: 24px; }
        .waybill-dialog h2 { margin: 0 0 6px; font-size: 20px; }
        .waybill-dialog-lead { margin: 0 0 16px; color: #666; font-size: 14px; }
        .waybill-dialog-number { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 26px; letter-spacing: .06em; font-weight: 700; padding: 14px; text-align: center; background: #f7f3ee; border-radius: 10px; margin-bottom: 16px; }
        .waybill-dialog-details { display: grid; grid-template-columns: 110px 1fr; gap: 8px 12px; margin: 0 0 16px; font-size: 14px; }
        .waybill-dialog-details dt { color: #777; }
        .waybill-dialog-details dd { margin: 0; white-space: pre-line; font-weight: 600; }
        .waybill-dialog-warning { background: #fff4e5; border: 1px solid #f0c27a; color: #6b4300; border-radius: 10px; padding: 12px 14px; font-size: 14px; margin-bottom: 16px; }
        .waybill-dialog-warning strong { display: block; margin-bottom: 4px; }
        .waybill-dialog-warning label { display: flex; gap: 8px; align-items: center; margin-top: 10px; font-weight: 600; cursor: pointer; }
        .waybill-dialog-actions { display: flex; gap: 10px; justify-content: flex-end; flex-wrap: wrap; }
        .waybill-dialog-actions button[disabled], .xa button[disabled] { opacity: .45; cursor: not-allowed; }

        /* REASON */

        .reason {

            max-width: 240px;

            line-height: 1.5;

            color: #555;
        }


        /* CONDITION */

        .condition {

            max-width: 180px;

            line-height: 1.4;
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


        .approve-btn {

            background: #111;

            color: white;
        }


        .reject-btn {

            background: #f1f1f1;

            color: #842029;
        }


        button:hover {

            opacity: 0.85;
        }


        /* EMPTY */

        .no-exchanges {

            text-align: center;

            padding: 50px;

            color: #777;
        }


        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {

                width: 240px;
            }


            .main {

                margin-left: 240px;

                padding: 25px;
            }

        }

    </style>

</head>


<body class="bbl-admin">


<!-- SIDEBAR -->

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>



<!-- MAIN -->

<div class="main">


    <div class="page-header">

        <h1>
            Exchange Requests
        </h1>


        <p>
            Review and manage customer product exchange requests.
        </p>

    </div>



    <div class="card">

        <nav class="filters" aria-label="Exchange request filters">
            <?php foreach ($exchangeFilters as $filterValue => $filterLabel): ?>
                <a href="exchanges.php<?= $filterValue !== '' ? '?status=' . urlencode($filterValue) : '' ?>" class="<?= $exchangeFilter === $filterValue ? 'on' : '' ?>" <?= $exchangeFilter === $filterValue ? 'aria-current="page"' : '' ?>><?= e($filterLabel) ?></a>
            <?php endforeach; ?>
        </nav>
            <?php foreach ($exchangeFlashes as $f): ?>
                <p class="exchange-flash exchange-flash-<?= htmlspecialchars($f["type"]) ?>"><?= htmlspecialchars($f["message"]) ?></p>
            <?php endforeach; ?>

        <h2>
            <?= $exchangeFilter !== '' ? e($exchangeFilter) . ' exchange requests' : 'All exchange requests' ?>
        </h2>


        <div class="table-container">


            <?php if ($result->num_rows > 0): ?>


                <table>

                    <thead>

                        <tr>

                            <th>
                                Exchange ID
                            </th>


                            <th>
                                Customer
                            </th>


                            <th>
                                Order
                            </th>


                            <th>
                                Product Item
                            </th>


                            <th>
                                Replacement
                            </th>


                            <th>
                                Reason
                            </th>


                            <th>
                                Condition
                            </th>


                            <th>
                                Photos
                            </th>

                            <th>
                                Request Date
                            </th>


                            <th>
                                Status
                            </th>


                            <th>
                                Decision Date
                            </th>


                            <th>
                                Actions
                            </th>

                        </tr>

                    </thead>


                    <tbody>


                    <?php while ($exchange = $result->fetch_assoc()): ?>


                        <?php

                        $status = $exchange["status"] ?? "Pending";

                        $status_class = exchange_status_class($status);

                        ?>


                        <tr id="exchange-<?= (int) $exchange["exchange_id"] ?>">


                            <!-- EXCHANGE ID -->

                            <td>

                                #<?php

                                echo htmlspecialchars(
                                    $exchange["exchange_id"]
                                );

                                ?>

                            </td>



                            <!-- CUSTOMER -->

                            <td>

                                User #

                                <?php

                                echo htmlspecialchars(
                                    $exchange["customer_user_id"]
                                );

                                ?>

                            </td>



                            <!-- ORDER -->

                            <td>

                                #<?php

                                echo htmlspecialchars(
                                    $exchange["order_id"]
                                );

                                ?>

                            </td>



                            <!-- ORDER ITEM -->

                            <td>
                                <?php if (!empty($exchange["bought_name"])): ?>
                                    <?= htmlspecialchars($exchange["bought_name"] . " – " . $exchange["bought_length"]) ?><br>
                                <?php endif; ?>
                                <small>Item #<?= (int) $exchange["order_item_id"] ?></small>
                            </td>



                            <!-- REPLACEMENT VARIANT -->

                            <td>
                                <?php if (!empty($exchange["replacement_name"])): ?>
                                    <strong>Same item</strong><br>
                                    <?= htmlspecialchars($exchange["replacement_name"] . " – " . $exchange["replacement_length"]) ?>
                                <?php else: ?>
                                    Same item as bought
                                <?php endif; ?>
                            </td>



                            <!-- REASON -->

                            <td class="reason">

                                <?php

                                if (!empty($exchange["reason"])) {

                                    echo nl2br(
                                        htmlspecialchars(
                                            $exchange["reason"]
                                        )
                                    );

                                } else {

                                    echo "No reason provided";

                                }

                                ?>

                            </td>



                            <!-- CONDITION -->

                            <td class="condition">

                                <?php

                                if (
                                    !empty(
                                        $exchange["condition_status"]
                                    )
                                ) {

                                    echo htmlspecialchars(
                                        $exchange[
                                            "condition_status"
                                        ]
                                    );

                                } else {

                                    echo "Not provided";

                                }

                                ?>

                            </td>



                            <!-- CUSTOMER DETAILS AND PHOTOS -->
                            <td>
                                <?php foreach (["image_1", "image_2"] as $photo): $photoUrl = local_image_url($exchange[$photo] ?? null); if ($photoUrl): ?>
                                    <a href="<?= htmlspecialchars($photoUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                                        <img src="<?= htmlspecialchars($photoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="Customer exchange photo" <?= image_size_attributes($exchange[$photo]) ?> loading="lazy" style="width:72px;height:72px;object-fit:cover;margin:4px;border-radius:4px">
                                    </a>
                                <?php endif; endforeach; ?>
                            </td>

                            <!-- REQUEST DATE -->

                            <td>
                                <?php if (!empty($exchange["request_date"])): ?>
                                    <?= htmlspecialchars(sa_format($exchange["request_date"], "d M Y H:i")) ?>
                                    <?php $deadline = exchange_deadline($exchange["completed_at"] ?? null); if ($deadline): ?>
                                        <br><small><?= sa_from_db($exchange["request_date"]) <= $deadline ? "Sent in time (deadline " . htmlspecialchars($deadline->format("d M Y")) . ")" : "Sent after the " . EXCHANGE_REQUEST_DAYS . "-day deadline" ?></small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    —
                                <?php endif; ?>
                            </td>



                            <!-- STATUS -->

                            <td>

                                <span
                                    class="status
                                    <?php echo htmlspecialchars(
                                        $status_class
                                    ); ?>"
                                >

                                    <?= htmlspecialchars($exchangeFilters[$status] ?? $status) ?>

                                </span>

                            </td>



                            <!-- DECISION DATE -->

                            <td>

                                <?php

                                if (
                                    !empty(
                                        $exchange["decision_date"]
                                    )
                                ) {

                                    echo htmlspecialchars(sa_format($exchange["decision_date"], "d M Y H:i"));

                                } else {

                                    echo "—";

                                }

                                ?>

                            </td>



                            <!-- ACTIONS -->

                            <td class="exchange-actions-cell">
                                <?php include __DIR__ . "/../includes/exchange_admin_actions.php"; ?>
                            </td>


                        </tr>


                    <?php endwhile; ?>


                    </tbody>

                </table>


            <?php else: ?>


                <div class="no-exchanges">

                    <h3>
                        No exchange requests yet
                    </h3>

                    <p>
                        Customer exchange requests will appear here.
                    </p>

                </div>


            <?php endif; ?>


        </div>

    </div>

</div>


<?php
// Waybills already in use, for the warning in the confirm box (orders and other exchanges).
$usedWaybills = [];
foreach ($pdo->query("SELECT CONCAT('order #', order_id) AS ref, tracking_number AS w FROM orders WHERE tracking_number IS NOT NULL AND tracking_number <> ''
    UNION ALL SELECT CONCAT('exchange #', exchange_id), replacement_waybill FROM exchange_requests WHERE replacement_waybill IS NOT NULL AND replacement_waybill <> ''
    UNION ALL SELECT CONCAT('exchange #', exchange_id), return_waybill FROM exchange_requests WHERE return_waybill IS NOT NULL AND return_waybill <> ''") as $w) {
    $usedWaybills[$w["w"]][] = $w["ref"];
}
?>
<dialog class="waybill-dialog" id="waybill-dialog" aria-labelledby="waybill-dialog-title">
    <form method="dialog">
        <h2 id="waybill-dialog-title">Check the waybill before sending</h2>
        <p class="waybill-dialog-lead">The customer will be emailed this number. Compare it with your booking on <?= htmlspecialchars(order_courier_name()) ?>.</p>
        <div class="waybill-dialog-number" data-wd="waybill"></div>
        <dl class="waybill-dialog-details">
            <dt>Exchange</dt><dd data-wd="ref"></dd>
            <dt>Replacement</dt><dd data-wd="item"></dd>
            <dt>Customer</dt><dd data-wd="customer"></dd>
            <dt>Deliver to</dt><dd data-wd="address"></dd>
        </dl>
        <div class="waybill-dialog-warning" data-wd="warning" hidden>
            <strong>This waybill is already on <span data-wd="others"></span>.</strong>
            You may have pasted another parcel's number.
            <label><input type="checkbox" data-wd="shared"> They were sent together in the same parcel</label>
        </div>
        <div class="waybill-dialog-actions">
            <button type="submit" value="cancel" class="reject-btn">Go back and fix</button>
            <button type="submit" value="confirm" class="approve-btn" data-wd="confirm">Confirm and notify customer</button>
        </div>
    </form>
</dialog>
<script id="used-waybills" type="application/json"><?= json_encode($usedWaybills, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(function () {
    // Approve form: courier-only fields, and the cost only when the customer pays.
    document.querySelectorAll("form[data-exchange-approve]").forEach(function (form) {
        function sync() {
            var courier = form.querySelector("input[name=return_method]:checked");
            courier = courier && courier.value === "courier";
            form.querySelector("[data-courier-only]").hidden = !courier;
            form.querySelectorAll("input[name=return_paid_by]").forEach(function (r) { r.required = courier; });
            var payer = form.querySelector("input[name=return_paid_by]:checked");
            var customerPays = courier && payer && payer.value === "customer";
            form.querySelectorAll("[data-fee-only]").forEach(function (el) { el.hidden = !customerPays; });
        }
        form.addEventListener("change", sync);
        sync();
    });

    // Replacement form: waybill only for courier; confirm box before sending.
    var dialog = document.getElementById("waybill-dialog");
    var used = JSON.parse(document.getElementById("used-waybills").textContent || "{}");
    var part = function (k) { return dialog.querySelector('[data-wd="' + k + '"]'); };
    var pending = null;
    document.querySelectorAll("form[data-exchange-replacement]").forEach(function (form) {
        var box = form.querySelector("[data-replacement-courier]");
        var input = form.querySelector("input[name=replacement_waybill]");
        function sync() {
            var m = form.querySelector("input[name=replacement_method]:checked");
            var courier = m && m.value === "courier";
            box.hidden = !courier;
            input.required = courier;
            input.disabled = !courier;
        }
        form.addEventListener("change", sync);
        sync();
        form.addEventListener("submit", function (ev) {
            if (form.dataset.confirmed === "1" || input.disabled || !dialog.showModal) { return; }
            var waybill = input.value.replace(/\s+/g, "").toUpperCase();
            if (!/^[A-Z0-9][A-Z0-9-]{3,39}$/.test(waybill)) { return; }
            ev.preventDefault();
            var others = used[waybill] || [];
            part("waybill").textContent = waybill;
            part("ref").textContent = "#" + form.dataset.exchange;
            part("item").textContent = form.dataset.item || "—";
            part("customer").textContent = form.dataset.customer || "—";
            part("address").textContent = form.dataset.address || "—";
            part("warning").hidden = others.length === 0;
            part("others").textContent = others.join(", ");
            part("shared").checked = false;
            part("confirm").disabled = others.length > 0;
            pending = { form: form, submitter: ev.submitter, duplicate: others.length > 0 };
            dialog.returnValue = "";
            dialog.showModal();
        });
    });
    if (!dialog) { return; }
    part("shared").addEventListener("change", function () { part("confirm").disabled = !this.checked; });
    dialog.addEventListener("close", function () {
        if (!pending || dialog.returnValue !== "confirm") { pending = null; return; }
        if (pending.duplicate) {
            var flag = document.createElement("input");
            flag.type = "hidden"; flag.name = "allow_shared_waybill"; flag.value = "1";
            pending.form.appendChild(flag);
        }
        pending.form.dataset.confirmed = "1";
        pending.form.requestSubmit(pending.submitter || undefined);
        pending = null;
    });
})();
</script>
</body>

</html>
