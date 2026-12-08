<?php
/* A notification link always returns to this authenticated conversation. */
require_once 'includes/shop.php';
require_once 'includes/auth.php';
require_once 'includes/security.php';
require_once 'includes/messages.php';

$userId = (int) customer_id();
$messageId = (int) (filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0);
$thread = message_thread($pdo, $messageId);
$allowed = $thread && message_thread_can_view($pdo, $thread, $userId);
if (!$allowed) { http_response_code(404); }
$errors = [];
$reply = '';
if ($allowed && isset($_SESSION['message_reply_draft']) && (int) ($_SESSION['message_reply_draft']['user_id'] ?? 0) === $userId
    && (int) ($_SESSION['message_reply_draft']['message_id'] ?? 0) === $messageId) {
    $reply = (string) ($_SESSION['message_reply_draft']['body'] ?? '');
    unset($_SESSION['message_reply_draft']);
}
$requestKey = bin2hex(random_bytes(32));

if ($allowed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = is_string($_POST['action'] ?? 'reply') ? ($_POST['action'] ?? 'reply') : '';
    if (in_array($action, ['resolve', 'reopen'], true)) {
        $expectedVersion = filter_var($_POST['lifecycle_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($expectedVersion === false) {
            $errors[] = 'Please refresh the conversation and try again.';
        } else {
            try {
                message_lifecycle_change($pdo, $messageId, $userId, 'customer', $action, $expectedVersion);
                if ($action === 'reopen' && is_string($_POST['reply_draft'] ?? null) && mb_strlen($_POST['reply_draft']) <= 2000 && trim($_POST['reply_draft']) !== '') {
                    $_SESSION['message_reply_draft'] = ['user_id' => $userId, 'message_id' => $messageId, 'body' => $_POST['reply_draft']];
                }
                flash('success', $action === 'resolve' ? 'Conversation marked resolved. Your history is kept.' : 'Conversation reopened. You can continue replying here.');
                if (($_POST['reply_source'] ?? '') === 'account') { redirect("account.php?tab=messages&conversation=$messageId#conversation-$messageId"); }
                redirect("message.php?id=$messageId");
            } catch (DomainException $ex) {
                $errors[] = $ex->getMessage();
            } catch (Throwable $ex) {
                error_log('Website conversation status could not be saved: ' . $ex->getMessage());
                $errors[] = 'The conversation status could not be saved. Please refresh and try again.';
            }
        }
        $thread = message_thread($pdo, $messageId);
    } else {
    $reply = is_string($_POST['reply'] ?? null) ? trim(str_replace("\r\n", "\n", $_POST['reply'])) : '';
    $requestKey = is_string($_POST['request_token'] ?? null) ? $_POST['request_token'] : '';
    if (mb_strlen($reply) < 5 || mb_strlen($reply) > 2000) {
        $errors[] = 'Your reply must be between 5 and 2000 characters.';
    }
    if (!preg_match('/^[a-f0-9]{64}$/', $requestKey)) {
        $errors[] = 'Please reload the conversation and try again.';
        $requestKey = bin2hex(random_bytes(32));
    }
    if (!$errors) {
        try {
            $replyId = message_reply_create($pdo, $messageId, $userId, 'customer', $reply, $requestKey);
            flash('success', 'Your reply was saved in this conversation.');
            if (($_POST['reply_source'] ?? '') === 'account') {
                redirect("account.php?tab=messages&conversation=$messageId#reply-$replyId");
            }
            redirect("message.php?id=$messageId#reply-$replyId");
        } catch (DomainException $ex) {
            $errors[] = $ex->getMessage();
            $thread = message_thread($pdo, $messageId);
        } catch (Throwable $ex) {
            error_log('Website customer reply could not be saved: ' . $ex->getMessage());
            $errors[] = 'Your reply could not be saved. Please try again.';
        }
    }
    }
}
if ($allowed) {
    $thread = message_thread($pdo, $messageId);
    $allowed = $thread && message_thread_can_view($pdo, $thread, $userId);
    if (!$allowed) { http_response_code(404); }
}
$replies = $allowed ? message_replies($pdo, $messageId) : [];
if ($allowed) {
    message_mark_read($pdo, $messageId, 'customer', $userId, message_read_snapshot($thread, $replies));
}
$flash = flash_take();
$pageTitle = 'Website conversation';
$pageStyles = ['css/conversations.css'];
include 'includes/header.php';
?>
<main>
    <section class="page-hero"><h1>Website conversation</h1><p>View and reply to messages from Beautified by Lelo.</p></section>
    <section style="max-width:850px;margin:32px auto;padding:0 20px 40px">
        <?php if (!$allowed): ?>
            <h2>Conversation unavailable</h2>
            <p>This conversation is available to its sender. If you contacted us before registering, sign in with a verified account using the email address from your message.</p>
            <p><a href="<?= e(url('account.php?tab=messages')) ?>">Back to My account</a></p>
        <?php else: ?>
            <p><a href="<?= e(url('account.php?tab=messages')) ?>">Back to My account</a></p>
            <?php foreach ($flash as $notice): ?><p class="form-alert <?= $notice['type'] === 'error' ? 'form-alert-error' : '' ?>" role="status"><?= e($notice['message']) ?></p><?php endforeach; ?>
            <h2><?= e($thread['subject']) ?></h2>
            <p class="muted">The badge updates automatically when new messages arrive. Refresh this page to load new replies.</p>
            <?php
            $conversationThread = $thread;
            $conversationReplies = $replies;
            $conversationErrors = $errors;
            $conversationReplyValue = $reply;
            $conversationRequestToken = $requestKey;
            $conversationReplySource = 'message';
            include __DIR__ . '/includes/conversation.php';
            ?>
        <?php endif; ?>
    </section>
</main>
<?php include 'includes/footer.php'; ?>
