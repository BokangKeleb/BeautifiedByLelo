<?php
/* Logs the admin out (customer login, if any, is left alone). */
require_once __DIR__ . "/../includes/helpers.php";

unset($_SESSION["admin_id"], $_SESSION["admin_name"]);
session_regenerate_id(true);

redirect("admin/login.php");
