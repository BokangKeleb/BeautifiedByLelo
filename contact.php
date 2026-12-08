<?php

/*
 * Website enquiries, optionally linked to a customer's own order or request.
 * Messages are saved in the database (so none are lost if email fails),
 * emailed to the owner, and a copy is acknowledged to the sender.
 */

require_once "includes/shop.php";
require_once "includes/security.php";
require_once "includes/payfast.php";
require_once "includes/messages.php";

$site = require __DIR__ . "/includes/config.php";

$topics = ["An order", "An appointment", "A custom wig", "An exchange", "Something else"];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$contextTypeInput = $isPost ? ($_POST['context_type'] ?? 'general') : ($_GET['context'] ?? 'general');
$contextType = is_string($contextTypeInput) ? $contextTypeInput : '';
$contextIdInput = $isPost ? ($_POST['context_id'] ?? 0) : ($_GET['id'] ?? 0);
$contextId = filter_var($contextIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
if ($contextType !== 'general' && customer_id() === null && in_array($contextType, ['order', 'custom', 'exchange', 'appointment'], true)) {
    flash('info', 'Please sign in to message us about your order or request.');
    redirect('login.php?next=' . urlencode('contact.php?context=' . $contextType . '&id=' . (int) $contextId));
}
$context = $contextId === false ? null : message_context_resolve($pdo, $contextType, $contextId, customer_id());
if ($context === null) {
    http_response_code(404);
    $pageTitle = 'Enquiry unavailable';
    include 'includes/header.php';
    ?>
    <main class="cart-page"><h1 class="shop-title">Enquiry unavailable</h1><p>This order or request is not available to this account.</p><p><a href="<?= e(url('account.php')) ?>">View your account</a> or <a href="<?= e(url('contact.php')) ?>">send a general enquiry</a>.</p></main>
    <?php
    include 'includes/footer.php';
    exit;
}
$existingConversation = null;
if (!$isPost && $context['type'] !== 'general') {
    $existingConversation = message_context_existing($pdo, $context['type'], (int) $context['id'], (int) customer_id());
    if ($existingConversation) { redirect('message.php?id=' . (int) $existingConversation['id']); }
}
$contextTopics = ['order' => 'An order', 'custom' => 'A custom wig', 'exchange' => 'An exchange', 'appointment' => 'An appointment'];
$contextTopic = $contextTopics[$context['type']] ?? '';
$errors = [];
$sent = false;
$old = ["name" => "", "email" => "", "phone" => "", "subject" => "", "message" => ""];
if ($contextTopic !== '') { $old['subject'] = $contextTopic; }
$requestKey = bin2hex(random_bytes(32));
$messageId = null;

if (customer_id() !== null) {
    $stmt = $pdo->prepare("SELECT first_name, last_name, email, phone FROM users WHERE user_id = ?");
    $stmt->execute([customer_id()]);
    if ($me = $stmt->fetch()) {
        $old["name"] = $me["first_name"] . " " . $me["last_name"];
        $old["email"] = $me["email"];
        $old["phone"] = (string) $me["phone"];
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    csrf_require();
    $requestKey = is_string($_POST['request_token'] ?? null) ? $_POST['request_token'] : '';
    if (!preg_match('/^[a-f0-9]{64}$/', $requestKey)) {
        $errors[] = "Please reload the form and try again.";
        $requestKey = bin2hex(random_bytes(32));
    }

    foreach ($old as $k => $_) {
        $old[$k] = is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    }
    $old["email"] = strtolower($old["email"]);
    if ($contextTopic !== '') { $old['subject'] = $contextTopic; }

    // Hidden "website" box: only bots fill it in.
    if (($_POST["website"] ?? "") !== "") {
        redirect("contact.php");
    }

    if (!preg_match("/^[\p{L}][\p{L} '\-.]{1,99}$/u", $old["name"])) {
        $errors[] = "Please enter your name (letters only, at least 2 characters).";
    }
    if (strlen($old["email"]) > 150 || !filter_var($old["email"], FILTER_VALIDATE_EMAIL) || !preg_match("/@[^@]+\.[a-z]{2,}$/i", $old["email"])) {
        $errors[] = "Please enter a valid email address for website notifications.";
    }
    if ($old["phone"] !== "") {
        $phone = normalise_phone($old["phone"]);
        if ($phone === null) {
            $errors[] = "That doesn't look like a South African phone number (or leave it blank).";
        } else {
            $old["phone"] = $phone;
        }
    }
    if (!in_array($old["subject"], $topics, true)) {
        $errors[] = "Please choose what your message is about.";
    }
    // Remove hidden control characters (keeps normal line breaks).
    $old["message"] = preg_replace("/[^\P{C}\n]/u", "", str_replace("\r\n", "\n", $old["message"]));

    if (mb_strlen($old["message"]) < 10 || mb_strlen($old["message"]) > 2000) {
        $errors[] = "Please write a message (10 to 2000 characters).";
    } elseif (preg_match_all("/\p{L}/u", $old["message"]) < 5) {
        $errors[] = "Please write your message in words so we can understand it.";
    } elseif (preg_match_all("~https?://|www\.~i", $old["message"]) > 2) {
        $errors[] = "Please don't include more than two web links in your message.";
    }
    $isRetry = false;
    if (!$errors) {
        // A successful retry does not represent another new message for throttling.
        $retry = $pdo->prepare('SELECT id FROM contact_messages WHERE request_key = ?');
        $retry->execute([$requestKey]);
        $isRetry = $retry->fetchColumn() !== false;
        if (!$isRetry) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE kind = 'contact' AND ip = ? AND attempted_at > (NOW() - INTERVAL 1 HOUR)");
            $stmt->execute([client_ip()]);
            if ((int) $stmt->fetchColumn() >= 5) {
                $errors[] = "You've sent a few messages already. Please try again in a while.";
            }
        }
    }
    if (!$errors) {
        $dup = $pdo->prepare("SELECT COUNT(*) FROM contact_messages WHERE email = ? AND message = ? AND created_at > (NOW() - INTERVAL 10 MINUTE) AND (request_key IS NULL OR request_key <> ?)");
        $dup->execute([$old["email"], $old["message"], $requestKey]);
        if ((int) $dup->fetchColumn() > 0) {
            $errors[] = "We already received this exact message. We'll reply as soon as we can.";
        }
    }

    if (!$errors) {

        try {
            $input = $old + ['context_type' => $context['type'], 'context_id' => $context['id']];
            $messageId = message_contact_create($pdo, $input, customer_id(), $requestKey);
            if (!$isRetry) {
                $pdo->prepare("INSERT INTO login_attempts (kind, identifier, ip) VALUES ('contact', ?, ?)")->execute([$old["email"], client_ip()]);
            }
            $sent = true;
        } catch (DomainException $ex) {
            $errors[] = $ex->getMessage();
            if ($context['type'] !== 'general') {
                $existingConversation = message_context_existing($pdo, $context['type'], (int) $context['id'], (int) customer_id());
            }
        } catch (Throwable $ex) {
            error_log("Website message could not be saved: " . $ex->getMessage());
            $errors[] = "Your message could not be saved. Please try again.";
        }
    }
}

$pageTitle = "Contact us";
$pageScripts = ["js/contact.js"];
include "includes/header.php";
?>

<main>

    <section class="page-hero">
        <h1>Contact us</h1>
        <p>Questions about a wig, an order, an appointment or a custom piece? We'd love to hear from you.</p>
    </section>

    <section class="contact-layout">

        <div class="contact-info">

            <a class="contact-card" href="<?= e(url('account.php?tab=messages')) ?>">
                <strong>Your website conversations</strong>
                <span>View messages and reply to Lelo</span>
                <small>Sign in and open My account &rarr; Messages</small>
            </a>

            <a class="contact-card" href="<?= e(url('account.php?tab=orders')) ?>">
                <strong>Help with an order or request</strong>
                <span>Open it in your account and choose Message Lelo</span>
                <small>Keep the details and replies together on the website</small>
            </a>

            <?php if (($site["contact_address"] ?? "") !== ""): ?>
                <div class="contact-card">
                    <strong>Visit us</strong>
                    <span><?= e($site["contact_address"]) ?></span>
                    <small><?= e(($site["contact_hours"] ?? "") !== "" ? $site["contact_hours"] : "By appointment") ?></small>
                </div>
            <?php endif; ?>

            <a class="contact-card" href="<?= e(url("appointments.php")) ?>">
                <strong>Book an appointment</strong>
                <span>Consultation, fitting or installation</span>
                <small>Pick a day and time online</small>
            </a>

            <section class="contact-card" aria-labelledby="contact-social-heading">
                <strong id="contact-social-heading">Social updates</strong>
                <span><a href="<?= e($site['contact_instagram']) ?>" target="_blank" rel="noopener">Instagram</a> &middot; <a href="https://wa.me/<?= e($site['contact_whatsapp']) ?>" target="_blank" rel="noopener">WhatsApp brand channel</a></span>
                <small>For order questions and support, use the website enquiry form.</small>
            </section>

        </div>

        <div class="contact-form-box">

            <?php if ($sent): ?>

                <h2>Message sent</h2>
                <p class="muted">Thank you, <?= e(explode(" ", $old["name"])[0]) ?>. Your message has been saved on the website. Reading and replying requires a verified, active account using the email address you entered. If you do not have an account, register and verify that address.</p>
                <p><a href="<?= e(url("message.php?id=" . (int) $messageId)) ?>">View your conversation</a></p>
                <a href="<?= e(url("index.php")) ?>" class="form-button" style="display:flex;align-items:center;justify-content:center">BACK TO HOME</a>

            <?php else: ?>

                <h2>Send us a message</h2>
                <?php if ($context['type'] !== 'general'): ?><p class="prompt-box">About <?= e($context['label']) ?>. <a href="<?= e(url($context['customer_path'])) ?>">View details</a></p><?php endif; ?>
                <p class="muted">Replies stay in My account &rarr; Messages. Email notifications link back to the conversation; replying to an email will not reach us.</p>
                <p class="muted">General enquiries close after <?= message_lifecycle_inactivity_days() ?> days without a new message. Marking an enquiry resolved closes it immediately. Your history is kept, and you can reopen it if you need more help.</p>
                <?php if (customer_id() === null): ?><p class="muted">Reading replies requires a verified, active account. If your account is disabled, you can still send this form to ask us to review it.</p><?php endif; ?>

                <?php foreach ($errors as $err): ?>
                    <p class="form-alert form-alert-error" role="alert"><?= e($err) ?></p>
                <?php endforeach; ?>
                <?php if ($existingConversation): ?><p class="prompt-box">You already have a conversation about this. <a href="<?= e(url('message.php?id=' . (int) $existingConversation['id'])) ?>">Open that conversation</a>. Your unsent message remains in the form below.</p><?php endif; ?>

                <form method="POST" action="<?= e(url("contact.php")) ?>" id="contact-form" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="request_token" value="<?= e($requestKey) ?>">
                    <input type="hidden" name="context_type" value="<?= e($context['type']) ?>">
                    <input type="hidden" name="context_id" value="<?= (int) ($context['id'] ?? 0) ?>">
                    <div style="position:absolute;left:-9999px" aria-hidden="true">
                        <label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                    </div>

                    <div class="form-row">
                        <div class="form-field"><label for="name">Your name *</label>
                            <input id="name" name="name" value="<?= e($old["name"]) ?>" autocomplete="name" required></div>
                        <div class="form-field"><label for="email">Email *</label>
                            <input id="email" type="email" name="email" value="<?= e($old["email"]) ?>" autocomplete="email" required></div>
                    </div>

                    <div class="form-row">
                        <div class="form-field"><label for="phone">Phone (optional)</label>
                            <input id="phone" type="tel" name="phone" value="<?= e($old["phone"]) ?>" autocomplete="tel" placeholder="072 123 4567"></div>
                        <div class="form-field"><label for="subject">It's about *</label>
                            <?php if ($contextTopic !== ''): ?>
                            <input id="subject" name="subject" value="<?= e($contextTopic) ?>" readonly required>
                            <?php else: ?><select id="subject" name="subject" required>
                                <option value="">Choose…</option>
                                <?php foreach ($topics as $t): ?>
                                    <option <?= $old["subject"] === $t ? "selected" : "" ?>><?= e($t) ?></option>
                                <?php endforeach; ?>
                            </select><?php endif; ?></div>
                    </div>

                    <div class="form-field"><label for="message">Your message *</label>
                        <textarea id="message" name="message" rows="6" maxlength="2000" minlength="10" required><?= e($old["message"]) ?></textarea>
                        <small id="message-count" class="muted">0 / 2000</small></div>

                    <button type="submit" class="form-button">SEND MESSAGE</button>
                </form>

            <?php endif; ?>

        </div>

    </section>

</main>

<?php include "includes/footer.php"; ?>
