<?php
/*
 * The exchange policy, in ONE place. It is shown on the About page (as designed cards)
 * and on the exchange request form (as a short list), so the wording is changed here only.
 * (Default wording: confirm it with Lelo.)
 *
 *   "rules"  – the plain list used on the exchange form
 *   "cards"  – the three groups shown on the About page
 *   "steps"  – the "how it works" timeline
 *
 * The 7-day limit is enforced in exchange.php (EXCHANGE_REQUEST_DAYS in includes/orders.php).
 */
require_once __DIR__ . "/orders.php";

$days = EXCHANGE_REQUEST_DAYS;

return [
    "rules" => [
        "Exchanges are only for wigs that arrived damaged or faulty, or that are not what you ordered.",
        "You must send your exchange request within $days calendar days of your order being marked Delivered or Collected. After that, new requests can't be accepted.",
        "A request sent within the $days days stays valid, even if Lelo reviews it, or the exchange happens, after the $days days.",
        "An exchange replaces your wig with the exact item you bought: the same wig in the same length. It is not a swap for a different wig and not a refund.",
        "Wigs that have been worn, washed, cut, coloured, styled or altered, and custom-made wigs, cannot be exchanged.",
        "Your photos must clearly show the item and the problem. Requests without honest, clear photos may be declined.",
        "Every request is reviewed by Lelo and approval is not automatic. We will contact you about the outcome.",
        "If the exchange is approved, you return the wig in one of two ways: drop it off at our studio in Midrand (by appointment, free), or we arrange for a courier to collect it from you.",
        "If the wig arrived damaged or the mistake is ours, we pay for the return courier. For other reasons, the return courier may be at your cost. Lelo confirms this when she reviews your request.",
        "We check the returned wig first. If it has been worn, washed, cut, coloured or altered, the exchange can still be declined.",
        "If the same wig is out of stock, Lelo will contact you about the options.",
    ],
    "cards" => [
        [
            "type" => "yes",
            "title" => "We can exchange",
            "items" => [
                "Wigs that arrived damaged or faulty",
                "Wigs that are not what you ordered",
                "Requests sent within $days days of delivery or collection",
            ],
        ],
        [
            "type" => "no",
            "title" => "We cannot exchange",
            "items" => [
                "Wigs that were worn, washed, cut, coloured, styled or altered",
                "Custom-made wigs (made to order)",
                "Requests sent more than $days days after delivery or collection",
            ],
        ],
        [
            "type" => "note",
            "title" => "Good to know",
            "items" => [
                "You get the same wig in the same length you bought",
                "A request sent in time stays valid after the $days days",
                "Approval is not automatic. Lelo reviews every request",
                "Return it at our studio (free) or by courier collection",
                "Damaged or our mistake? We pay the return courier",
            ],
        ],
    ],
    "steps" => [
        ["Request within $days days", "Log in, open Exchanges and choose the wig from your delivered or collected order."],
        ["Send clear photos", "Show the item and the problem, and accept the conditions."],
        ["Lelo reviews it", "You will be messaged here and by email with the outcome."],
        ["Return the wig", "Drop it off at the studio, or we arrange a courier to collect it. Lelo tells you if any return cost applies."],
        ["Get your replacement", "Once we've checked the wig, we send the same wig in the same length, with tracking."],
    ],
];
