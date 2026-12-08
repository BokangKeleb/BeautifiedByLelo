<?php
/*
 * Database connections.
 *
 * Two connections are created from the same settings:
 *   $pdo  - used by the customer pages (PDO)
 *   $conn - used by the admin pages (MySQLi)
 *
 * Every page loads this one file. Settings are read from the safe defaults
 * in includes/config.php and private overrides in config.local.php.
 */

require_once __DIR__ . "/helpers.php";

$config = require __DIR__ . "/config.php";

try {

    $pdo = new PDO(
        "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
        $config["db_user"],
        $config["db_pass"]
    );

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

    mysqli_report(MYSQLI_REPORT_OFF);

    $conn = new mysqli(
        $config["db_host"],
        $config["db_user"],
        $config["db_pass"],
        $config["db_name"]
    );

    if ($conn->connect_error) {
        throw new Exception($conn->connect_error);
    }

    $conn->set_charset("utf8mb4");

    // Add any tables/columns that newer versions of the site need.
    require_once __DIR__ . "/schema.php";
    ensure_schema($pdo);
    require_once __DIR__ . '/messages.php';
    // General enquiries close after inactivity; history and business records remain intact.
    if (!defined('BBL_CONVERSATION_NO_AUTO_EXPIRE') || !BBL_CONVERSATION_NO_AUTO_EXPIRE) {
        message_lifecycle_expire_due($pdo);
    }

    // Pending/approved appointments expire at midnight (SA time) after their date.
    require_once __DIR__ . '/appointments.php';
    appointment_expire_past($pdo);

    // Email transport runs after committed website actions, never inside them.
    require_once __DIR__ . '/email_notifications.php';
    if (!defined('BBL_EMAIL_NO_AUTO_DISPATCH') || !BBL_EMAIL_NO_AUTO_DISPATCH) {
        notification_email_register_dispatch($pdo);
    }

    // A customer disabled by the admin is logged out on their next click.
    if (isset($_SESSION["user_id"])) {
        $active = $pdo->prepare("SELECT is_active, disabled_reason FROM users WHERE user_id = ?");
        $active->execute([$_SESSION["user_id"]]);
        $row = $active->fetch();

        if (!$row || !(int) $row["is_active"]) {
            unset($_SESSION["user_id"], $_SESSION["first_name"], $_SESSION["last_name"], $_SESSION["email"]);
            flash("error", "Your account has been disabled." . (!empty($row["disabled_reason"]) ? " Reason: " . $row["disabled_reason"] . "." : "") . " Please use the website Contact page to request a review. You can send an enquiry without logging in.");
        }
    }

} catch (Throwable $e) {

    // Never show database details to visitors.
    error_log("DB connection failed: " . $e->getMessage());
    http_response_code(500);

    die($config["debug"]
        ? "Database connection failed: " . e($e->getMessage())
        : "Sorry, the website is temporarily unavailable. Please try again soon.");
}
