<?php

require_once "../includes/admin_auth.php";
require_once "../includes/reports.php";

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }
function r0($v) { return "R " . number_format((float) $v, 0, ".", ","); }

$preset = (string) ($_GET["range"] ?? "30d");
[$fromD, $toD, $preset, $rangeLabel] = report_range($preset, (string) ($_GET["from"] ?? ""), (string) ($_GET["to"] ?? ""));
$from = $fromD->format("Y-m-d");
$to = $toD->format("Y-m-d");

/* ---------- CSV downloads ---------- */
$export = $_GET["export"] ?? "";
if ($export === "orders" || $export === "products") {
    header("Content-Type: text/csv; charset=UTF-8");
    header("Content-Disposition: attachment; filename=\"bbl-" . $export . "-" . $from . "-to-" . $to . ".csv\"");
    $out = fopen("php://output", "w");
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads accents correctly

    if ($export === "orders") {
        fputcsv($out, ["Order", "Paid on", "Customer", "Email", "Delivery", "Courier service", "Address", "Delivery fee (R)", "Total (R)", "Order status"]);
        $q = $pdo->prepare(
            "SELECT o.order_id, p.payment_date, u.first_name, u.last_name, u.email, o.delivery_method, q.service_name, o.shipping_address, o.delivery_fee, o.total_amount, o.status
             FROM orders o JOIN payments p ON p.order_id = o.order_id JOIN users u ON u.user_id = o.user_id
             LEFT JOIN order_delivery_quotes q ON q.order_id = o.order_id
             WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
             ORDER BY p.payment_date"
        );
        $q->execute([$from, $to]);
        foreach ($q as $row) {
            fputcsv($out, array_map("csv_cell", [
                $row["order_id"], $row["payment_date"], $row["first_name"] . " " . $row["last_name"], $row["email"], $row["delivery_method"],
                $row["service_name"], $row["shipping_address"], $row["delivery_fee"], $row["total_amount"], $row["status"],
            ]));
        }
    } else {
        fputcsv($out, ["Wig", "Units sold", "Sales (R)"]);
        foreach (report_top_products($pdo, $from, $to, 1000) as $row) {
            fputcsv($out, array_map("csv_cell", [$row["name"], $row["units"], $row["revenue"]]));
        }
    }
    fclose($out);
    exit;
}

$sum = report_summary($pdo, $from, $to);
[$rangeLabels, $values, $unit] = report_series($pdo, $from, $to);
$byStatus = report_orders_by_status($pdo, $from, $to);
$top = report_top_products($pdo, $from, $to, 10);
$cats = report_by_category($pdo, $from, $to);
$delivery = report_delivery($pdo, $from, $to);
$customers = report_top_customers($pdo, $from, $to, 5);
$appts = report_status_counts($pdo, "appointments", "status", "appointment_date", $from, $to);
$apptTypes = report_appointment_types($pdo, $from, $to);
$exch = report_status_counts($pdo, "exchange_requests", "status", "request_date", $from, $to);
$custom = report_status_counts($pdo, "custom_wig_requests", "status", "request_date", $from, $to);
$low = report_low_stock($pdo, 10);
$lostPct = $sum["orders_placed"] > 0 ? round(100 * $sum["lost_orders"] / $sum["orders_placed"]) : 0;
$qs = fn(string $extra) => "reports.php?" . http_build_query(["range" => $preset, "from" => $from, "to" => $to]) . $extra;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, sans-serif; background: #f7f7f7; color: #222; }
        .main { padding: 40px; }
        h1 { margin: 0 0 6px; font-size: 32px; }
        .sub { color: #666; margin: 0 0 22px; }
        .filters { background: #fff; border-radius: 14px; padding: 16px 18px; box-shadow: 0 3px 15px rgba(0,0,0,.06); margin-bottom: 22px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
        .filters a { padding: 8px 13px; border-radius: 99px; background: #f1f1f1; color: #222; text-decoration: none; font-size: 13px; }
        .filters a.on { background: #111; color: #fff; }
        .filters form { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; margin-left: auto; font-size: 13px; }
        .filters input[type=date] { padding: 7px; border: 1px solid #ccc; border-radius: 8px; }
        .btn { border: none; border-radius: 8px; padding: 9px 14px; cursor: pointer; font-size: 13px; background: #111; color: #fff; text-decoration: none; display: inline-block; }
        .btn.light { background: #f1f1f1; color: #222; }
        .cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 16px; margin-bottom: 22px; }
        .card, .panel { background: #fff; border-radius: 14px; padding: 20px; box-shadow: 0 3px 15px rgba(0,0,0,.06); }
        .card h3 { margin: 0 0 10px; font-size: 13px; color: #777; font-weight: normal; }
        .card .n { font-size: 28px; font-weight: bold; }
        .card small { color: #888; display: block; margin-top: 6px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 16px; margin-bottom: 16px; }
        .panel h2 { margin: 0 0 14px; font-size: 17px; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; color: #777; font-weight: normal; padding: 6px 4px; border-bottom: 1px solid #eee; }
        td { padding: 8px 4px; border-bottom: 1px solid #f0f0f0; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        .empty { color: #999; font-size: 14px; margin: 0; }
        .low { color: #b3261e; font-weight: bold; }
        .tools { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 22px; }
        @media (max-width: 700px) { .main { padding: 20px; } .filters form { margin-left: 0; } }
    </style>
</head>
<body class="bbl-admin">
<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>
<div class="main">
    <h1>Reports</h1>
    <p class="sub"><?= h($rangeLabel) ?> (<?= h($fromD->format("j M Y")) ?> to <?= h($toD->format("j M Y")) ?>). Revenue counts paid orders that were not cancelled.</p>

    <div class="filters">
        <?php foreach (REPORT_PRESETS as $key => $name): ?>
            <a href="reports.php?range=<?= h($key) ?>" class="<?= $preset === $key ? "on" : "" ?>"><?= h($name) ?></a>
        <?php endforeach; ?>
        <form method="GET" action="reports.php">
            <input type="hidden" name="range" value="custom">
            <label>From <input type="date" name="from" value="<?= h($from) ?>" max="<?= h(date("Y-m-d")) ?>" required></label>
            <label>To <input type="date" name="to" value="<?= h($to) ?>" max="<?= h(date("Y-m-d")) ?>" required></label>
            <button class="btn">Apply</button>
        </form>
    </div>

    <div class="tools">
        <a class="btn light" href="<?= h($qs("&export=orders")) ?>">Download paid orders (CSV)</a>
        <a class="btn light" href="<?= h($qs("&export=products")) ?>">Download wig sales (CSV)</a>
        <a class="btn light" href="#" onclick="window.print(); return false;">Print</a>
    </div>

    <div class="cards">
        <div class="card"><h3>Revenue</h3><div class="n"><?= r0($sum["revenue"]) ?></div><small><?= (int) $sum["paid_orders"] ?> paid order<?= $sum["paid_orders"] === 1 ? "" : "s" ?></small></div>
        <div class="card"><h3>Average order</h3><div class="n"><?= r0($sum["avg_order"]) ?></div><small>per paid order</small></div>
        <div class="card"><h3>Wigs sold</h3><div class="n"><?= (int) $sum["units"] ?></div><small>units</small></div>
        <div class="card"><h3>Orders placed</h3><div class="n"><?= (int) $sum["orders_placed"] ?></div><small><?= (int) $sum["lost_orders"] ?> cancelled or expired (<?= $lostPct ?>%)</small></div>
        <div class="card"><h3>Delivery fees</h3><div class="n"><?= r0($sum["delivery_fees"]) ?></div><small>included in revenue</small></div>
        <div class="card"><h3>New customers</h3><div class="n"><?= (int) $sum["new_customers"] ?></div><small>registered in this period</small></div>
    </div>

    <div class="panel" style="margin-bottom:16px">
        <h2>Revenue per <?= $unit === "month" ? "month" : "day" ?></h2>
        <?php if (array_sum($values) > 0): ?>
            <?= report_bar_svg($rangeLabels, $values, "Revenue per " . $unit) ?>
        <?php else: ?><p class="empty">No paid orders in this period.</p><?php endif; ?>
    </div>

    <div class="grid">
        <div class="panel">
            <h2>Top wigs</h2>
            <?php if (!$top): ?><p class="empty">No sales in this period.</p><?php else: ?>
            <table><tr><th>Wig</th><th class="num">Units</th><th class="num">Sales</th></tr>
                <?php foreach ($top as $t): ?><tr><td><?= h($t["name"]) ?></td><td class="num"><?= (int) $t["units"] ?></td><td class="num"><?= r0($t["revenue"]) ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
        <div class="panel">
            <h2>Sales by category</h2>
            <?php if (!$cats): ?><p class="empty">No sales in this period.</p><?php else: ?>
            <table><tr><th>Category</th><th class="num">Units</th><th class="num">Sales</th></tr>
                <?php foreach ($cats as $c): ?><tr><td><?= h($c["name"]) ?></td><td class="num"><?= (int) $c["units"] ?></td><td class="num"><?= r0($c["revenue"]) ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
        <div class="panel">
            <h2>Orders by status</h2>
            <?php if (!$byStatus): ?><p class="empty">No orders in this period.</p><?php else: ?>
            <table><tr><th>Status</th><th class="num">Orders</th><th class="num">Value</th></tr>
                <?php foreach ($byStatus as $s): ?><tr><td><?= h($s["status"]) ?></td><td class="num"><?= (int) $s["n"] ?></td><td class="num"><?= r0($s["total"]) ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
        <div class="panel">
            <h2>Delivery</h2>
            <?php if (!$delivery["methods"]): ?><p class="empty">No paid orders in this period.</p><?php else: ?>
            <table><tr><th>Method</th><th class="num">Paid orders</th></tr>
                <?php foreach ($delivery["methods"] as $m => $n): ?><tr><td><?= h($m) ?></td><td class="num"><?= (int) $n ?></td></tr><?php endforeach; ?>
            </table>
            <?php if ($delivery["couriers"]): ?>
                <h2 style="margin-top:18px">Courier Guy services chosen</h2>
                <table><tr><th>Service</th><th class="num">Orders</th><th class="num">Fees</th></tr>
                    <?php foreach ($delivery["couriers"] as $c): ?><tr><td><?= h($c["service"]) ?></td><td class="num"><?= (int) $c["n"] ?></td><td class="num"><?= r0($c["fees"]) ?></td></tr><?php endforeach; ?>
                </table>
            <?php endif; endif; ?>
        </div>
        <div class="panel">
            <h2>Best customers</h2>
            <?php if (!$customers): ?><p class="empty">No paid orders in this period.</p><?php else: ?>
            <table><tr><th>Customer</th><th class="num">Orders</th><th class="num">Spent</th></tr>
                <?php foreach ($customers as $c): ?><tr><td><?= h($c["first_name"] . " " . $c["last_name"]) ?><br><small style="color:#888"><?= h($c["email"]) ?></small></td><td class="num"><?= (int) $c["orders"] ?></td><td class="num"><?= r0($c["spent"]) ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
        <div class="panel">
            <h2>Appointments</h2>
            <?php if (!$appts): ?><p class="empty">No appointments in this period.</p><?php else: ?>
            <table><tr><th>Status</th><th class="num">Count</th></tr>
                <?php foreach ($appts as $st => $n): ?><tr><td><?= h($st) ?></td><td class="num"><?= (int) $n ?></td></tr><?php endforeach; ?>
            </table>
            <?php if ($apptTypes): ?><p class="empty" style="margin-top:12px">Booked: <?= h(implode(", ", array_map(fn($k, $v) => "$k ($v)", array_keys($apptTypes), $apptTypes))) ?></p><?php endif; endif; ?>
        </div>
        <div class="panel">
            <h2>Exchanges and custom wigs</h2>
            <?php if (!$exch && !$custom): ?><p class="empty">No requests in this period.</p><?php else: ?>
            <table><tr><th>Request</th><th>Status</th><th class="num">Count</th></tr>
                <?php foreach ($exch as $st => $n): ?><tr><td>Exchange</td><td><?= h($st) ?></td><td class="num"><?= (int) $n ?></td></tr><?php endforeach; ?>
                <?php foreach ($custom as $st => $n): ?><tr><td>Custom wig</td><td><?= h($st) ?></td><td class="num"><?= (int) $n ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
        <div class="panel">
            <h2>Low stock right now</h2>
            <?php if (!$low): ?><p class="empty">Everything is well stocked.</p><?php else: ?>
            <table><tr><th>Wig</th><th>Length</th><th class="num">In stock</th></tr>
                <?php foreach ($low as $l): ?><tr><td><?= h($l["name"]) ?></td><td><?= h($l["length"]) ?></td><td class="num <?= (int) $l["quantity"] === 0 ? "low" : "" ?>"><?= (int) $l["quantity"] ?></td></tr><?php endforeach; ?>
            </table><?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
