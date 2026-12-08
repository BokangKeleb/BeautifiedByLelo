<?php
/*
 * Customer-only pages (cart, checkout, orders, account...).
 *
 * Include this at the top of a page. A visitor who is not
 * logged in is sent to the login page and brought back here
 * after logging in.
 */

require_once __DIR__ . "/helpers.php";

if (customer_id() === null) {

    $here = ltrim(str_replace(BASE_URL, "", $_SERVER["REQUEST_URI"] ?? ""), "/");

    flash("info", "Please log in to continue.");
    redirect("login.php?next=" . urlencode($here));
}
