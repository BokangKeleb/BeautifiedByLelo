<?php

/*
 * Book an appointment (consultation, fitting or wig installation)
 *
 * Step 1: pick a date  -> the page shows times available to request.
 * Step 2: pick a slot  -> the appointment is saved as "Pending" and the
 *                         admin confirms it from the admin area.
 * Customers can also see and cancel their own appointments here.
 */

require_once "includes/shop.php";
require_once "includes/auth.php";
require_once "includes/orders.php";
require_once "includes/appointments.php";

$userId = customer_id();
$cfg = require __DIR__ . "/includes/config.php";
$days = $cfg["appointment_days"];
$slots = $cfg["appointment_slots"];
$minutes = (int) $cfg["appointment_minutes"];
$types = ["Consultation", "Fitting", "Wig Installation"];

$tomorrow = new DateTimeImmutable("tomorrow");
$latest = $tomorrow->modify("+90 days");

/* Is this a date we can book (valid, between tomorrow and 90 days, on an open day)? */
function bookable_date(string $date, DateTimeImmutable $from, DateTimeImmutable $to, array $days): bool
{
    $d = DateTimeImmutable::createFromFormat("!Y-m-d", $date);

    return $d && $d->format("Y-m-d") === $date && $d >= $from->setTime(0, 0) && $d <= $to
        && in_array((int) $d->format("N"), $days, true);
}

/* Pending requests do not reserve time. Only approved appointments block it. */
function taken_slots(PDO $pdo, string $date): array
{
    global $slots, $minutes;
    return appointment_reserved_slots($pdo, $date, $slots, $minutes);
}

$errors = [];

/* ======================================================================
   POST: book or cancel
   ====================================================================== */
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();

    if (($_POST["action"] ?? "") === "cancel") {

        $cancelId = (int) ($_POST["appointment_id"] ?? 0);
        $cancelled = appointment_customer_cancel($pdo, $cancelId, $userId);
        flash($cancelled ? "success" : "error", $cancelled ? "Your appointment was cancelled." : "This appointment cannot be cancelled. Please check its current status.");
        redirect("appointments.php");
    }

    $type = is_string($_POST["appointment_type"] ?? null) ? $_POST["appointment_type"] : "";
    $date = is_string($_POST["date"] ?? null) ? $_POST["date"] : "";
    $slot = is_string($_POST["slot"] ?? null) ? $_POST["slot"] : "";
    $notes = is_string($_POST["notes"] ?? null) ? trim($_POST["notes"]) : "";

    if (!in_array($type, $types, true)) {
        $errors[] = "Please choose what the appointment is for.";
    }
    if (!bookable_date($date, $tomorrow, $latest, $days)) {
        $errors[] = "Please pick a date we are open (from tomorrow, up to 90 days ahead).";
    }
    if (!in_array($slot, $slots, true)) {
        $errors[] = "Please pick a time.";
    }
    if (mb_strlen($notes) > 500) {
        $errors[] = "Notes can be at most 500 characters.";
    }
    if (preg_match("/[\x00-\x08\x0B\x0C\x0E-\x1F]/", $notes)) {
        $errors[] = "The notes contain characters we can't accept.";
    }

    if (!$errors) {

        try {
            appointment_request($pdo, $userId, $type, $date, $slot, $minutes, $notes);
            flash("success", "Appointment requested for " . date("l j F", strtotime($date)) . " at $slot. It is pending and is only confirmed when Lelo approves it.");
            redirect("appointments.php");
        } catch (DomainException $error) {
            $errors[] = $error->getMessage();
        }
    }
}

/* ---------- Page data ---------- */
$chosenInput = $_GET["date"] ?? ($_POST["date"] ?? "");
$chosen = is_string($chosenInput) ? $chosenInput : "";
$dateOk = $chosen !== "" && bookable_date($chosen, $tomorrow, $latest, $days);
$taken = $dateOk ? taken_slots($pdo, $chosen) : [];
$limits = appointment_customer_limits($pdo, $userId, $dateOk ? $chosen : "0000-00-00");
$atMax = $limits["upcoming"] >= APPOINTMENT_MAX_UPCOMING;

if ($chosen !== "" && !$dateOk && $_SERVER["REQUEST_METHOD"] === "GET") {
    $errors[] = "We're not open on that date. Please choose another.";
}

$stmt = $pdo->prepare(
    "SELECT appointment_id, appointment_type, appointment_date, TIME_FORMAT(start_time, '%H:%i') AS start_time, status, expired_from, notes, admin_note
     FROM appointments WHERE user_id = ? ORDER BY appointment_date DESC, start_time DESC"
);
$stmt->execute([$userId]);
$mine = $stmt->fetchAll();

/* ---------- Calendar (our own month grid; phones' date pickers closed as soon as they opened) ---------- */
$firstMonth = $tomorrow->modify("first day of this month")->setTime(0, 0);
$lastMonth = $latest->modify("first day of this month")->setTime(0, 0);
$monthInput = is_string($_GET["month"] ?? null) ? $_GET["month"] : ($dateOk ? substr($chosen, 0, 7) : "");
$month = DateTimeImmutable::createFromFormat("!Y-m", $monthInput) ?: $firstMonth;
if ($month < $firstMonth) { $month = $firstMonth; }
if ($month > $lastMonth) { $month = $lastMonth; }
$monthStart = $month->format("Y-m-01");
$monthEnd = $month->modify("last day of this month")->format("Y-m-d");

// Days that are fully booked (every slot reserved by an approved appointment).
$fullDays = [];
$confirmedDays = $pdo->prepare("SELECT DISTINCT appointment_date FROM appointments WHERE status = 'Confirmed' AND appointment_date BETWEEN ? AND ?");
$confirmedDays->execute([$monthStart, $monthEnd]);
foreach ($confirmedDays->fetchAll(PDO::FETCH_COLUMN) as $d) {
    if (count(taken_slots($pdo, $d)) >= count($slots)) { $fullDays[$d] = true; }
}
// The customer's own upcoming appointments (shown with a dot).
$myDays = [];
foreach ($mine as $a) {
    if (in_array($a["status"], ["Pending", "Confirmed"], true)) { $myDays[$a["appointment_date"]] = true; }
}
$calendarUrl = fn(array $q) => url("appointments.php?" . http_build_query($q));

$dayNames = [1 => "Mon", 2 => "Tue", 3 => "Wed", 4 => "Thu", 5 => "Fri", 6 => "Sat", 7 => "Sun"];
$openDays = implode(", ", array_map(fn($d) => $dayNames[$d], $days));

$pageTitle = "Book an appointment";

include "includes/header.php";
?>

<main class="cart-page">

    <h1 class="shop-title cart-title">Book an appointment</h1>
    <p class="muted">You can book one appointment per day and have up to <?= APPOINTMENT_MAX_UPCOMING ?> upcoming appointments at a time. Each request stays pending until Lelo approves it. A pending request does not reserve the time. If another appointment is approved for that time, we will decline your request and notify you.</p>

    <?php if ($atMax): ?>
        <p class="form-alert form-alert-error">You already have <?= APPOINTMENT_MAX_UPCOMING ?> upcoming appointments. Please cancel one below, or wait until one has taken place, before booking another.</p>
    <?php endif; ?>

    <?php foreach (array_unique($errors) as $err): ?>
        <p class="form-alert form-alert-error"><?= e($err) ?></p>
    <?php endforeach; ?>

    <div class="cart-layout">

        <section class="checkout-form">

            <h2>1. Choose a date</h2>

            <div class="booking-calendar" aria-label="Choose a date">
                <div class="cal-head">
                    <?php $prev = $month->modify("-1 month"); $next = $month->modify("+1 month"); ?>
                    <?php if ($prev >= $firstMonth): ?>
                        <a class="cal-nav" href="<?= e($calendarUrl(["month" => $prev->format("Y-m")] + ($dateOk ? ["date" => $chosen] : []))) ?>" aria-label="Previous month">‹</a>
                    <?php else: ?><span class="cal-nav is-off" aria-hidden="true">‹</span><?php endif; ?>
                    <strong><?= e($month->format("F Y")) ?></strong>
                    <?php if ($next <= $lastMonth): ?>
                        <a class="cal-nav" href="<?= e($calendarUrl(["month" => $next->format("Y-m")] + ($dateOk ? ["date" => $chosen] : []))) ?>" aria-label="Next month">›</a>
                    <?php else: ?><span class="cal-nav is-off" aria-hidden="true">›</span><?php endif; ?>
                </div>
                <div class="cal-grid" role="grid">
                    <?php foreach ($dayNames as $dn): ?><span class="cal-dow" role="columnheader"><?= e(substr($dn, 0, 2)) ?></span><?php endforeach; ?>
                    <?php for ($i = 1; $i < (int) $month->format("N"); $i++): ?><span class="cal-pad"></span><?php endfor; ?>
                    <?php for ($d = $month; $d->format("Y-m") === $month->format("Y-m"); $d = $d->modify("+1 day")):
                        $ymd = $d->format("Y-m-d");
                        $open = bookable_date($ymd, $tomorrow, $latest, $days);
                        $full = isset($fullDays[$ymd]);
                        $classes = trim(($ymd === $chosen && $dateOk ? "is-chosen " : "") . (isset($myDays[$ymd]) ? "is-mine " : "") . ($full ? "is-full" : ""));
                        $label = $d->format("l j F") . ($full ? ", fully booked" : "") . (isset($myDays[$ymd]) ? ", you have an appointment" : "");
                    ?>
                        <?php if ($open && !$full): ?>
                            <a class="cal-day <?= e($classes) ?>" href="<?= e($calendarUrl(["date" => $ymd, "month" => $month->format("Y-m")])) ?>#times" aria-label="<?= e($label) ?>"<?= $ymd === $chosen ? ' aria-current="date"' : "" ?>><?= (int) $d->format("j") ?></a>
                        <?php else: ?>
                            <span class="cal-day is-closed <?= e($classes) ?>" aria-label="<?= e($label . ($full ? "" : ", not available")) ?>"><?= (int) $d->format("j") ?></span>
                        <?php endif; ?>
                    <?php endfor; ?>
                </div>
                <p class="cal-legend"><span><i class="cal-key cal-key-open"></i>Available</span><span><i class="cal-key cal-key-mine"></i>Your appointment</span><span><i class="cal-key cal-key-off"></i>Closed or full</span></p>
                <small class="muted">Open <?= e($openDays) ?>, <?= e($slots[0]) ?>–<?= e(date("H:i", strtotime(end($slots) . " +$minutes minutes"))) ?>. Bookable from tomorrow, up to 90 days ahead.</small>
            </div>

            <?php if ($dateOk && $limits["same_day"]): $sd = $limits["same_day"]; ?>

                <h2 style="margin-top:24px" id="times">2. Choose a time on <?= e(date("l j F", strtotime($chosen))) ?></h2>
                <p class="form-alert form-alert-error">You already have an appointment on this day (<?= e($sd["appointment_type"]) ?> at <?= e($sd["start_time"]) ?>, <?= e(strtolower($sd["status"])) ?>). You can book one appointment per day. Please choose another date, or cancel that appointment first.</p>

            <?php elseif ($dateOk && $atMax): ?>

                <p class="muted" style="margin-top:24px">Booking is paused until you have fewer than <?= APPOINTMENT_MAX_UPCOMING ?> upcoming appointments.</p>

            <?php elseif ($dateOk): ?>

                <h2 style="margin-top:24px" id="times">2. Choose a time on <?= e(date("l j F", strtotime($chosen))) ?></h2>

                <form method="POST" action="<?= e(url("appointments.php")) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="date" value="<?= e($chosen) ?>">

                    <div class="slot-grid">
                        <?php foreach ($slots as $i => $slot): $isTaken = in_array($slot, $taken, true); ?>
                            <label class="slot <?= $isTaken ? "is-taken" : "" ?>">
                                <input type="radio" name="slot" value="<?= e($slot) ?>" <?= $isTaken ? "disabled" : "" ?> required>
                                <span><?= e($slot) ?><?= $isTaken ? " – taken" : "" ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="form-field">
                        <label for="appointment_type">What is it for?</label>
                        <select id="appointment_type" name="appointment_type" required>
                            <?php foreach ($types as $t): ?>
                                <option><?= e($t) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-field">
                        <label for="notes">Notes (optional)</label>
                        <textarea id="notes" name="notes" rows="3" maxlength="500"></textarea>
                    </div>

                    <button type="submit" class="form-button">REQUEST APPOINTMENT</button>
                </form>

            <?php endif; ?>

        </section>

        <aside class="cart-summary">

            <h2>My appointments</h2>

            <?php if (!$mine): ?>
                <p class="muted">You have no appointments yet.</p>
            <?php endif; ?>

            <?php foreach ($mine as $a):
                $upcoming = $a["appointment_date"] >= sa_today() && in_array($a["status"], ["Pending", "Confirmed"], true); ?>
                <div class="appt" id="appointment-<?= (int) $a["appointment_id"] ?>">
                    <p class="summary-row"><strong><?= e($a["appointment_type"]) ?></strong><span class="pill pill-<?= e(strtolower($a["status"])) ?>"><?= e(appointment_status_label($a["status"])) ?></span></p>
                    <p class="muted"><?= e(date("D j M Y", strtotime($a["appointment_date"]))) ?> at <?= e($a["start_time"]) ?></p>
                    <?php if ($a["status"] === "Pending"): ?><p class="muted">Awaiting Lelo's approval. This time is not reserved yet.</p><?php endif; ?>
                    <?php if ($a["status"] === "Expired"): ?><p class="muted">This date has passed, so the <?= ($a["expired_from"] ?? "") === "Confirmed" ? "appointment" : "request" ?> expired. You're welcome to book a new time.</p><?php endif; ?>
                    <?php if ($a["admin_note"]): ?><p class="quote-box">Message from Lelo: <?= e($a["admin_note"]) ?></p><?php endif; ?>
                    <p><a class="acc-link" href="<?= e(url('contact.php?context=appointment&id=' . (int) $a['appointment_id'])) ?>">Message Lelo about this appointment</a></p>
                    <?php if ($upcoming): ?>
                        <form method="POST" action="<?= e(url("appointments.php")) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="cancel">
                            <input type="hidden" name="appointment_id" value="<?= (int) $a["appointment_id"] ?>">
                            <button type="submit" class="link-button">Cancel</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

        </aside>

    </div>

</main>

<?php include "includes/footer.php"; ?>
