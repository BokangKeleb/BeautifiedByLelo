<?php
/*
 * Customer / owner emails about appointments (and a notification record
 * for each one). The text lives here so it is easy to change.
 */

require_once __DIR__ . "/email_notifications.php";

function appointment_row(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        "SELECT a.*, TIME_FORMAT(a.start_time, '%H:%i') AS start_hm, u.first_name, u.email
         FROM appointments a JOIN users u ON u.user_id = a.user_id WHERE a.appointment_id = ?"
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function email_footer(): string
{
    try {
        $conversationLink = notification_email_url('account.php?tab=messages');
    } catch (Throwable $ex) {
        mail_log_error('Notification website link is unavailable: ' . $ex->getMessage());
        $conversationLink = 'Open My account > Messages on the BBL website (' . url('account.php?tab=messages') . ').';
    }
    return "\n--\nBeautified by Lelo\nContinue your conversations on the website:\n"
        . $conversationLink . "\n";
}

function appointment_when(array $a): string
{
    return date("l j F Y", strtotime($a["appointment_date"])) . " at " . $a["start_hm"];
}

/* The customer asked for an appointment: confirm we got it, and alert the owner. */
function notify_appointment_requested(PDO $pdo, int $id): void
{
    $a = appointment_row($pdo, $id);
    if (!$a) { return; }
    $cfg = require __DIR__ . "/config.php";
    notification_customer_message($pdo, (int) $a["user_id"], "Appointment",
        "Appointment requested: {$a['appointment_type']} on " . appointment_when($a) . ". Your request is pending and the time is not reserved until Lelo approves it.",
        "appointment-requested:$id", "appointments.php#appointment-$id");

    notification_email_queue($pdo, "appointment-requested-owner:$id", $cfg["contact_email"], "New appointment request: {$a['appointment_type']} on " . date("j M", strtotime($a["appointment_date"])),
        "{$a['first_name']} ({$a['email']}) requested a {$a['appointment_type']} on " . appointment_when($a) . ".\n"
        . ($a["notes"] ? "Notes: {$a['notes']}\n" : "")
        . "\nSign in to review this appointment request.", "admin/appointments.php#appointment-$id");
}

/* Admin changed the status: tell the customer, with the admin's message/reason. */
function notify_appointment_status(PDO $pdo, int $id, string $status, string $message): void
{
    $a = appointment_row($pdo, $id);
    if (!$a) { return; }

    $when = appointment_when($a);
    switch ($status) {
        case "Confirmed":
            $inApp = "Your {$a['appointment_type']} on $when is confirmed.";
            break;
        case "Rejected":
            $inApp = "Your appointment request for $when has been declined.";
            break;
        case "Cancelled":
            $inApp = "Your appointment on $when was cancelled.";
            break;
        case "Completed":
            $inApp = "Thank you for your {$a['appointment_type']} on $when.";
            break;
        default:
            return;
    }

    notification_customer_message($pdo, (int) $a["user_id"], "Appointment",
        $inApp . (trim($message) !== "" ? " Note: " . trim($message) : ""),
        "appointment-status:$id:$status", "appointments.php#appointment-$id");
}

/* The customer cancelled their own appointment. */
function notify_appointment_customer_cancelled(PDO $pdo, int $id): void
{
    $a = appointment_row($pdo, $id);
    if (!$a) { return; }
    $cfg = require __DIR__ . "/config.php";

    notification_customer_message($pdo, (int) $a["user_id"], "Appointment",
        "Your {$a['appointment_type']} on " . appointment_when($a) . " has been cancelled as you asked.",
        "appointment-customer-cancelled:$id", "appointments.php#appointment-$id");

    notification_email_queue($pdo, "appointment-customer-cancelled-owner:$id", $cfg["contact_email"], "Appointment cancelled by customer",
        "{$a['first_name']} ({$a['email']}) cancelled their {$a['appointment_type']} on " . appointment_when($a) . ". Sign in to review the updated schedule.\n",
        "admin/appointments.php#appointment-$id");
}
