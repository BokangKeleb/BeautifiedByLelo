<?php
/*
 * Help assistant: a chat-style FAQ widget shown on customer pages.
 *
 * It is NOT AI and NOT a live chat. Answers are fixed text written here, so they
 * can never be wrong in a surprising way, and nothing the visitor types is sent
 * anywhere (the search box only filters these questions inside the browser).
 * Anything it cannot answer goes to "Message Lelo" (the website enquiry form).
 *
 * To change an answer, edit faq_assistant_items() below.
 */
require_once __DIR__ . "/orders.php";

/* Opening days and hours, worked out from the appointment settings in config.php. */
function faq_opening_hours(array $site): string
{
    $names = [1 => "Mon", 2 => "Tue", 3 => "Wed", 4 => "Thu", 5 => "Fri", 6 => "Sat", 7 => "Sun"];
    $days = $site["appointment_days"] ?? [1, 2, 3, 4, 5, 6];
    $slots = $site["appointment_slots"] ?? ["09:00", "16:00"];
    $minutes = (int) ($site["appointment_minutes"] ?? 60);
    sort($days);
    $consecutive = $days === range((int) reset($days), (int) end($days));
    $dayText = $consecutive && count($days) > 2
        ? $names[reset($days)] . "–" . $names[end($days)]
        : implode(", ", array_map(fn($d) => $names[$d] ?? "", $days));
    $close = date("H:i", strtotime(end($slots) . " +$minutes minutes"));
    return $dayText . ", " . reset($slots) . "–" . $close;
}

/* Every question and answer. Answers are trusted HTML written here; dynamic values are escaped. */
function faq_assistant_items(array $site): array
{
    $link = fn(string $path, string $text) => '<a href="' . e(url($path)) . '">' . e($text) . '</a>';
    $hours = e(faq_opening_hours($site));

    return [
        // ---------- Ordering ----------
        ["topic" => "Ordering", "q" => "How do I place an order?",
         "a" => "Choose a wig in the " . $link("products.php", "shop") . ", pick the length and add it to your cart. At checkout you choose delivery or collection and pay securely with PayFast. You need a free account so you can track your order.",
         "k" => "order buy purchase checkout cart how"],
        ["topic" => "Ordering", "q" => "Is the wig in stock?",
         "a" => "Each product page shows the stock for the length you pick (for example \"Only 2 left in this length\"). If a length is sold out you can't add it to your cart.",
         "k" => "stock available sold out length"],
        ["topic" => "Ordering", "q" => "Do you have a sale on?",
         "a" => "Current sales show in the bar at the top of the page and on the " . $link("products.php?sale=1", "On sale") . " page. Sale prices are already applied in your cart, so no code is needed.",
         "k" => "sale discount promo code coupon special price"],
        ["topic" => "Ordering", "q" => "What's the difference between a lace front and a closure?",
         "a" => "A <strong>lace front</strong> has sheer lace along the whole front hairline, so it looks natural and can be styled away from your face. A <strong>closure</strong> has a smaller lace piece where the parting sits, so it needs less work but is less flexible in how you part it. Not sure? " . $link("appointments.php", "Book a consultation") . ".",
         "k" => "lace front closure difference frontal which"],

        // ---------- Delivery ----------
        ["topic" => "Delivery", "q" => "How long does delivery take?",
         "a" => "We prepare your order in 3–5 days after your payment is confirmed. The Courier Guy then delivers in about 3–5 days, so usually 6–10 days in total. Faster courier options may be offered at checkout.",
         "k" => "delivery long time days shipping when arrive courier"],
        ["topic" => "Delivery", "q" => "How much is delivery?",
         "a" => "Checkout shows live prices from The Courier Guy for your address before you pay. Collection is free.",
         "k" => "delivery cost price shipping fee how much courier"],
        ["topic" => "Delivery", "q" => "Can I collect my order?",
         "a" => "Yes. Choose <strong>Collection</strong> at checkout; it is free. Collect from " . e(order_collection_address()) . ". Collections are by appointment, and we'll message you when your order is ready to collect.",
         "k" => "collect collection pick up pickup free"],
        ["topic" => "Delivery", "q" => "Where is my order?",
         "a" => "Log in and open " . $link("account.php?tab=orders", "My account → Orders") . " to see each step, from payment to delivery. We also email you when the status changes. Once it's shipped, you'll see The Courier Guy waybill number and a button to track it on their website.",
         "k" => "where track tracking status order my order waybill courier guy out for delivery"],

        // ---------- Payments ----------
        ["topic" => "Payments", "q" => "How can I pay?",
         "a" => "Payments go through <strong>PayFast</strong>, South Africa's secure payment gateway. You'll see the available payment methods on the PayFast page. We never see or store your card details.",
         "k" => "pay payment card eft payfast method secure"],
        ["topic" => "Payments", "q" => "I paid but my order still says unpaid",
         "a" => "PayFast usually confirms within a few minutes, so please <strong>don't pay again</strong>. Refresh your order page after a few minutes. If it still says unpaid, message Lelo with your order number.",
         "k" => "paid unpaid pending payment not showing confirm twice"],
        ["topic" => "Payments", "q" => "Why was my unpaid order cancelled?",
         "a" => "We hold the stock for 60 minutes while you pay. If payment isn't completed in that time, the order cancels itself and the stock is released. You can simply place a new order.",
         "k" => "cancelled unpaid expired 60 minutes hold cancel"],

        // ---------- Exchanges ----------
        ["topic" => "Exchanges", "q" => "Can I exchange a wig?",
         "a" => "Yes, if it arrived damaged or faulty, or isn't what you ordered. You'll get the same wig in the same length. Send your request within <strong>7 days</strong> of your order being delivered or collected. Wigs that were worn, washed, cut, coloured or styled, and custom-made wigs, can't be exchanged. Read the full " . $link("about.php#exchange-policy", "exchange policy") . ".",
         "k" => "exchange return refund damaged faulty wrong policy days deadline"],
        ["topic" => "Exchanges", "q" => "How do I request an exchange?",
         "a" => "Log in and go to " . $link("exchange.php", "Exchanges") . ", choose the wig from your delivered or collected order (within 7 days) and add clear photos of the problem. Lelo reviews every request. If it's approved, you drop the wig off at the studio or we arrange a courier to collect it. Once we've checked it, we send your replacement with tracking. You'll get an email at each step.",
         "k" => "request exchange how photos return steps"],

        // ---------- Custom wigs ----------
        ["topic" => "Custom wigs", "q" => "How does a custom wig work?",
         "a" => "Send a " . $link("customise.php", "custom wig request") . " with 1–4 pictures of the look you want, plus the colour, hair type and length in inches. Lelo sends you a quotation. If you accept, the wig goes into your cart, you pay, and she starts making it.",
         "k" => "custom made to order bespoke request quote how price cost"],
        ["topic" => "Custom wigs", "q" => "How long does a custom wig take?",
         "a" => "It depends on the style. Lelo includes the timing with your quotation, so you know before you pay.",
         "k" => "custom long time how many days make"],
        ["topic" => "Custom wigs", "q" => "Where do I see my quotation?",
         "a" => "In " . $link("account.php?tab=requests", "My account → Custom wigs") . ". You also get an email when Lelo sends it.",
         "k" => "quote quotation price custom where see"],

        // ---------- Appointments ----------
        ["topic" => "Appointments", "q" => "What appointments can I book?",
         "a" => "Consultations, fittings and wig installations. Pick a date and time on the " . $link("appointments.php", "booking page") . ". Your request stays pending until Lelo approves it.",
         "k" => "appointment book consultation fitting installation install"],
        ["topic" => "Appointments", "q" => "When are you open?",
         "a" => "Appointments are available " . $hours . ". Fittings and collections are by appointment only.",
         "k" => "open hours time when days opening"],
        ["topic" => "Appointments", "q" => "Can I book more than one appointment?",
         "a" => "You can book one appointment per day and have up to 3 upcoming appointments at a time.",
         "k" => "more than one multiple several limit appointments"],
        ["topic" => "Appointments", "q" => "How do I cancel an appointment?",
         "a" => "Open the " . $link("appointments.php", "booking page") . " and use <strong>Cancel</strong> next to the appointment under My appointments.",
         "k" => "cancel appointment reschedule change"],

        // ---------- Account ----------
        ["topic" => "My account", "q" => "I didn't get the confirmation email",
         "a" => "Check your spam or junk folder. You can ask for a new link on the " . $link("login.php", "login page") . " (\"Resend the confirmation email\"). The link works for 24 hours.",
         "k" => "email confirm verification verify not received spam"],
        ["topic" => "My account", "q" => "I forgot my password",
         "a" => "Use " . $link("forgot-password.php", "Forgot password") . " on the login page and we'll email you a reset link.",
         "k" => "forgot password reset login can't log in"],

        // ---------- Wig care ----------
        ["topic" => "Wig care", "q" => "How do I look after my wig?",
         "a" => "General tips: detangle gently from the ends up with a wide-tooth comb, wash with a sulfate-free shampoo and conditioner, let it air-dry on a stand, keep heat low and use heat protectant, and store it on a stand or in its bag. Ask Lelo for advice for your specific wig.",
         "k" => "care wash maintain look after store comb heat"],
    ];
}

/* The widget's HTML. Rendered once per page by includes/footer.php. */
function faq_assistant_html(array $site): string
{
    $items = faq_assistant_items($site);
    $topics = array_values(array_unique(array_column($items, "topic")));
    $data = json_encode(["topics" => $topics, "items" => $items], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    ob_start(); ?>
    <div class="faq-bot" id="faq-bot">
        <button type="button" class="faq-bot-launcher" id="faq-bot-launcher" aria-expanded="false" aria-controls="faq-bot-panel">
            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 12a8 8 0 0 1-11.6 7.1L4 20l1-4A8 8 0 1 1 20 12Z"/><path d="M9.5 10a2.5 2.5 0 1 1 3.2 2.4c-.5.2-.7.5-.7 1v.3M12 16.5h.01"/></svg>
            <span>Questions?</span>
        </button>

        <section class="faq-bot-panel" id="faq-bot-panel" role="dialog" aria-modal="false" aria-labelledby="faq-bot-title" hidden>
            <header class="faq-bot-head">
                <span class="faq-bot-avatar" aria-hidden="true">BBL</span>
                <div>
                    <h2 id="faq-bot-title">Help assistant</h2>
                    <p>Instant answers to common questions</p>
                </div>
                <button type="button" class="faq-bot-close" id="faq-bot-close" aria-label="Close help">&times;</button>
            </header>

            <div class="faq-bot-log" id="faq-bot-log" aria-live="polite"></div>

            <div class="faq-bot-chips" id="faq-bot-chips"></div>

            <form class="faq-bot-search" id="faq-bot-search" role="search" autocomplete="off">
                <label for="faq-bot-q" class="visually-hidden">Search the questions</label>
                <input type="search" id="faq-bot-q" maxlength="80" placeholder="Type a question, e.g. delivery">
                <button type="submit" aria-label="Search"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
            </form>
            <p class="faq-bot-foot">Not a live chat. <a href="<?= e(url("contact.php")) ?>">Message Lelo</a> for anything else.</p>

            <script type="application/json" id="faq-bot-data"><?= $data ?></script>
        </section>
    </div>
    <?php return ob_get_clean();
}
