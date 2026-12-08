<?php

session_start();

// Remove all session information
$_SESSION = [];

// Destroy the session
session_destroy();

// Send the customer back to the homepage
header("Location: index.php");
exit;

?>
