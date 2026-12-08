<?php
/*
 * Numbers for the admin Dashboard and Reports pages.
 *
 * "Revenue" = payments marked Paid (PayFast or marked paid by hand) on orders that
 * are not cancelled, counted on the day the payment was made.
 * "Orders placed" = every order created in the period, whatever its status.
 */

const REPORT_PRESETS = [
    "today"      => "Today",
    "7d"         => "Last 7 days",
    "30d"        => "Last 30 days",
    "month"      => "This month",
    "lastmonth"  => "Last month",
    "year"       => "This year",
    "all"        => "All time",
];

/* Works out the first and last day (inclusive) for a preset or a custom range. */
function report_range(string $preset, string $from = "", string $to = ""): array
{
    $today = new DateTimeImmutable("today");

    if ($preset === "custom") {
        $f = DateTimeImmutable::createFromFormat("!Y-m-d", $from);
        $t = DateTimeImmutable::createFromFormat("!Y-m-d", $to);
        if ($f && $t && $f->format("Y-m-d") === $from && $t->format("Y-m-d") === $to && $f <= $t && $f >= new DateTimeImmutable("2000-01-01") && $t <= $today->modify("+1 day")) {
            return [$f, $t, "custom", $f->format("j M Y") . " to " . $t->format("j M Y")];
        }
        $preset = "30d";   // invalid dates: fall back
    }

    switch ($preset) {
        case "today":     return [$today, $today, "today", "Today"];
        case "7d":        return [$today->modify("-6 days"), $today, "7d", "Last 7 days"];
        case "month":     return [$today->modify("first day of this month"), $today, "month", "This month"];
        case "lastmonth": return [$today->modify("first day of last month"), $today->modify("last day of last month"), "lastmonth", "Last month"];
        case "year":      return [new DateTimeImmutable($today->format("Y") . "-01-01"), $today, "year", "This year"];
        case "all":       return [new DateTimeImmutable("2000-01-01"), $today, "all", "All time"];
        default:          return [$today->modify("-29 days"), $today, "30d", "Last 30 days"];
    }
}

function report_summary(PDO $pdo, string $from, string $to): array
{
    $s = $pdo->prepare(
        "SELECT COUNT(*) AS paid_orders, COALESCE(SUM(o.total_amount),0) AS revenue, COALESCE(SUM(o.delivery_fee),0) AS delivery_fees
         FROM payments p JOIN orders o ON o.order_id = p.order_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?"
    );
    $s->execute([$from, $to]);
    $r = $s->fetch();

    $placed = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(status IN ('Cancelled','Expired')),0) AS lost FROM orders WHERE DATE(order_date) BETWEEN ? AND ?");
    $placed->execute([$from, $to]);
    $p = $placed->fetch();

    $units = $pdo->prepare(
        "SELECT COALESCE(SUM(oi.quantity),0) FROM order_items oi
         JOIN orders o ON o.order_id = oi.order_id JOIN payments p ON p.order_id = o.order_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?"
    );
    $units->execute([$from, $to]);

    $new = $pdo->prepare("SELECT COUNT(*) FROM customers c JOIN users u ON u.user_id = c.user_id WHERE DATE(u.created_at) BETWEEN ? AND ?");
    $new->execute([$from, $to]);

    $paid = (int) $r["paid_orders"];
    return [
        "revenue"       => (float) $r["revenue"],
        "paid_orders"   => $paid,
        "avg_order"     => $paid > 0 ? (float) $r["revenue"] / $paid : 0.0,
        "delivery_fees" => (float) $r["delivery_fees"],
        "orders_placed" => (int) $p["n"],
        "lost_orders"   => (int) $p["lost"],
        "units"         => (int) $units->fetchColumn(),
        "new_customers" => (int) $new->fetchColumn(),
    ];
}

/* Revenue per day (or per month for ranges over 92 days). Returns [labels, values, unit]. */
function report_series(PDO $pdo, string $from, string $to): array
{
    $start = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);

    if ($from === "2000-01-01") {   // "all time": begin at the first payment
        $first = $pdo->query("SELECT MIN(DATE(payment_date)) FROM payments WHERE payment_status = 'Paid'")->fetchColumn();
        $start = $first ? new DateTimeImmutable($first) : $end->modify("-29 days");
    }

    $days = (int) $start->diff($end)->days + 1;
    $monthly = $days > 92;
    $fmt = $monthly ? "%Y-%m" : "%Y-%m-%d";

    $q = $pdo->prepare(
        "SELECT DATE_FORMAT(p.payment_date, '$fmt') AS k, SUM(o.total_amount) AS v
         FROM payments p JOIN orders o ON o.order_id = p.order_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY k"
    );
    $q->execute([$start->format("Y-m-d"), $end->format("Y-m-d")]);
    $have = $q->fetchAll(PDO::FETCH_KEY_PAIR);

    $labels = [];
    $values = [];
    if ($monthly) {
        $cur = $start->modify("first day of this month");
        while ($cur <= $end) {
            $k = $cur->format("Y-m");
            $labels[] = $cur->format("M Y");
            $values[] = (float) ($have[$k] ?? 0);
            $cur = $cur->modify("+1 month");
        }
    } else {
        for ($d = $start; $d <= $end; $d = $d->modify("+1 day")) {
            $k = $d->format("Y-m-d");
            $labels[] = $d->format("j M");
            $values[] = (float) ($have[$k] ?? 0);
        }
    }
    return [$labels, $values, $monthly ? "month" : "day"];
}

function report_orders_by_status(PDO $pdo, string $from, string $to): array
{
    $q = $pdo->prepare("SELECT status, COUNT(*) AS n, COALESCE(SUM(total_amount),0) AS total FROM orders WHERE DATE(order_date) BETWEEN ? AND ? GROUP BY status ORDER BY n DESC");
    $q->execute([$from, $to]);
    return $q->fetchAll();
}

function report_top_products(PDO $pdo, string $from, string $to, int $limit = 10): array
{
    $q = $pdo->prepare(
        "SELECT pr.name, SUM(oi.quantity) AS units, SUM(oi.subtotal) AS revenue
         FROM order_items oi
         JOIN orders o ON o.order_id = oi.order_id
         JOIN payments p ON p.order_id = o.order_id
         JOIN product_variants v ON v.variant_id = oi.variant_id
         JOIN products pr ON pr.product_id = v.product_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY pr.product_id, pr.name ORDER BY units DESC, revenue DESC LIMIT " . (int) $limit
    );
    $q->execute([$from, $to]);
    return $q->fetchAll();
}

function report_by_category(PDO $pdo, string $from, string $to): array
{
    $q = $pdo->prepare(
        "SELECT c.name, SUM(oi.quantity) AS units, SUM(oi.subtotal) AS revenue
         FROM order_items oi
         JOIN orders o ON o.order_id = oi.order_id
         JOIN payments p ON p.order_id = o.order_id
         JOIN product_variants v ON v.variant_id = oi.variant_id
         JOIN products pr ON pr.product_id = v.product_id
         JOIN categories c ON c.category_id = pr.category_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY c.category_id, c.name ORDER BY revenue DESC"
    );
    $q->execute([$from, $to]);
    return $q->fetchAll();
}

/* Delivery vs collection, and which courier service customers chose. */
function report_delivery(PDO $pdo, string $from, string $to): array
{
    $m = $pdo->prepare(
        "SELECT o.delivery_method AS method, COUNT(*) AS n
         FROM orders o JOIN payments p ON p.order_id = o.order_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY o.delivery_method"
    );
    $m->execute([$from, $to]);

    $c = $pdo->prepare(
        "SELECT q.service_name AS service, COUNT(*) AS n, COALESCE(SUM(o.delivery_fee),0) AS fees
         FROM order_delivery_quotes q JOIN orders o ON o.order_id = q.order_id JOIN payments p ON p.order_id = o.order_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY q.service_name ORDER BY n DESC"
    );
    $c->execute([$from, $to]);

    return ["methods" => $m->fetchAll(PDO::FETCH_KEY_PAIR), "couriers" => $c->fetchAll()];
}

function report_top_customers(PDO $pdo, string $from, string $to, int $limit = 5): array
{
    $q = $pdo->prepare(
        "SELECT u.first_name, u.last_name, u.email, COUNT(*) AS orders, SUM(o.total_amount) AS spent
         FROM orders o JOIN payments p ON p.order_id = o.order_id JOIN users u ON u.user_id = o.user_id
         WHERE p.payment_status = 'Paid' AND o.status <> 'Cancelled' AND DATE(p.payment_date) BETWEEN ? AND ?
         GROUP BY u.user_id ORDER BY spent DESC LIMIT " . (int) $limit
    );
    $q->execute([$from, $to]);
    return $q->fetchAll();
}

/* Counts by status for a table with a date column, within the range. */
function report_status_counts(PDO $pdo, string $table, string $statusCol, string $dateCol, string $from, string $to): array
{
    $allowed = ["appointments" => ["status", "appointment_date"], "exchange_requests" => ["status", "request_date"], "custom_wig_requests" => ["status", "request_date"]];
    if (!isset($allowed[$table]) || $allowed[$table] !== [$statusCol, $dateCol]) {
        return [];
    }
    $q = $pdo->prepare("SELECT $statusCol AS status, COUNT(*) AS n FROM $table WHERE DATE($dateCol) BETWEEN ? AND ? GROUP BY $statusCol ORDER BY n DESC");
    $q->execute([$from, $to]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

function report_appointment_types(PDO $pdo, string $from, string $to): array
{
    $q = $pdo->prepare("SELECT appointment_type, COUNT(*) FROM appointments WHERE appointment_date BETWEEN ? AND ? AND status NOT IN ('Cancelled','Rejected') GROUP BY appointment_type ORDER BY 2 DESC");
    $q->execute([$from, $to]);
    return $q->fetchAll(PDO::FETCH_KEY_PAIR);
}

/* Stock that needs attention (at or below its reorder level, or at most 3 when no level is set). */
function report_low_stock(PDO $pdo, int $limit = 8): array
{
    return $pdo->query(
        "SELECT pr.name, v.length, i.quantity, i.reorder_level
         FROM inventory i JOIN product_variants v ON v.variant_id = i.variant_id JOIN products pr ON pr.product_id = v.product_id
         WHERE pr.is_active = 1 AND i.quantity <= GREATEST(COALESCE(i.reorder_level, 0), 3)
         ORDER BY i.quantity ASC, pr.name LIMIT " . (int) $limit
    )->fetchAll();
}

/* A small things-to-do list for the dashboard. */
function report_attention(PDO $pdo): array
{
    require_once __DIR__ . '/messages.php';
    $messageUnread = message_unread_state($pdo, 'admin', (int) admin_id());
    $n = fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
    return [
        ["Orders to process",       $n("SELECT COUNT(*) FROM orders WHERE status IN ('Confirmed','Processing')"), "orders.php"],
        ["Appointments to confirm", $n("SELECT COUNT(*) FROM appointments WHERE status = 'Pending' AND appointment_date >= '" . sa_today() . "'"), "appointments.php"],
        ["Exchange requests",       $n("SELECT COUNT(*) FROM exchange_requests WHERE status = 'Pending'"), "exchanges.php?status=Pending"],
        ["Exchange replacements to send", $n("SELECT COUNT(*) FROM exchange_requests WHERE status = 'Received'"), "exchanges.php?status=Received"],
        ["Custom wig requests",     $n("SELECT COUNT(*) FROM custom_wig_requests WHERE status IN ('Pending','Reviewing')"), "custom-requests.php"],
        ["Unread messages",         (int) $messageUnread['unread'], "messages.php"],
    ];
}

function report_recent_orders(PDO $pdo, int $limit = 8): array
{
    return $pdo->query(
        "SELECT o.order_id, o.order_date, o.status, o.total_amount, o.delivery_method, u.first_name, u.last_name, p.payment_status
         FROM orders o JOIN users u ON u.user_id = o.user_id LEFT JOIN payments p ON p.order_id = o.order_id
         ORDER BY o.order_id DESC LIMIT " . (int) $limit
    )->fetchAll();
}

/* A responsive SVG bar chart (no outside libraries). Values are in rand. */
function report_bar_svg(array $labels, array $values, string $title, string $prefix = "R "): string
{
    $n = count($values);
    if ($n === 0) {
        return "";
    }
    $w = 760; $h = 240; $padL = 56; $padB = 34; $padT = 14; $padR = 10;
    $max = max($values);
    $top = $max > 0 ? $max : 1;
    // Round the top of the scale to a tidy number.
    $mag = 10 ** floor(log10($top));
    $top = ceil($top / $mag * 2) / 2 * $mag;
    $plotW = $w - $padL - $padR; $plotH = $h - $padT - $padB;
    $barW = $plotW / $n;
    $every = max(1, (int) ceil($n / 10));
    $f = fn($v) => $prefix . number_format($v, 0, ".", ",");

    $svg = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . htmlspecialchars($title, ENT_QUOTES) . '" style="width:100%;height:auto;display:block">';
    for ($g = 0; $g <= 4; $g++) {
        $y = $padT + $plotH - ($plotH * $g / 4);
        $svg .= '<line x1="' . $padL . '" x2="' . ($w - $padR) . '" y1="' . $y . '" y2="' . $y . '" stroke="#e5e5e5"/>';
        $svg .= '<text x="' . ($padL - 6) . '" y="' . ($y + 4) . '" text-anchor="end" font-size="11" fill="#777">' . htmlspecialchars($f($top * $g / 4)) . '</text>';
    }
    foreach ($values as $i => $v) {
        $bh = $top > 0 ? $plotH * $v / $top : 0;
        $x = $padL + $i * $barW;
        $y = $padT + $plotH - $bh;
        $svg .= '<rect x="' . round($x + $barW * 0.12, 2) . '" y="' . round($y, 2) . '" width="' . round($barW * 0.76, 2) . '" height="' . round(max($bh, 0), 2) . '" fill="#111" rx="2"><title>'
              . htmlspecialchars($labels[$i] . ": " . $f($v)) . '</title></rect>';
        if ($i % $every === 0) {
            $svg .= '<text x="' . round($x + $barW / 2, 2) . '" y="' . ($h - 12) . '" text-anchor="middle" font-size="11" fill="#777">' . htmlspecialchars($labels[$i]) . '</text>';
        }
    }
    return $svg . '</svg>';
}

/* Makes a cell safe to open in Excel (stops text that starts with = + - @ from running as a formula). */
function csv_cell($value): string
{
    $v = (string) $value;
    if ($v !== "" && strpos("=+-@\t\r", $v[0]) !== false && !is_numeric($v)) {
        $v = "'" . $v;
    }
    return $v;
}
