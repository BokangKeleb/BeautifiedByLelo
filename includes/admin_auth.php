<?php
/*
 * Admin-only pages.
 *
 * A visitor must have logged in through admin/login.php, and
 * their user ID must exist in the `admins` table. A normal
 * customer account cannot open the admin area.
 *
 * Every admin form also has its CSRF token checked here.
 */

require_once __DIR__ . "/db.php";

$adminCheck = null;

if (admin_id() !== null) {

    $stmt = $conn->prepare(
        "SELECT a.user_id, u.first_name
         FROM admins a
         JOIN users u ON u.user_id = a.user_id
         WHERE a.user_id = ?"
    );
    $uid = admin_id();
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $adminCheck = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$adminCheck) {
    unset($_SESSION["admin_id"], $_SESSION["admin_name"]);
    redirect("admin/login.php");
}

csrf_require();
