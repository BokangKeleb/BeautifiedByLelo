<?php

require_once "../includes/admin_auth.php";
require_once "../includes/security.php";
require_once "../includes/messages.php";

/* Messages sent through the website's Contact page. */

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, "UTF-8"); }

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $id = (int) ($_POST["id"] ?? 0);
    $action = $_POST["action"] ?? "";

    if (in_array($action, ['resolve', 'reopen'], true)) {
        try {
            $version = filter_var($_POST['lifecycle_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($version === false) { throw new DomainException('Please refresh the conversation and try again.'); }
            message_lifecycle_change($pdo, $id, (int) admin_id(), 'admin', $action, $version);
            flash('success', $action === 'resolve' ? 'Enquiry resolved. Its history has been kept.' : 'Conversation reopened.');
        } catch (OutOfBoundsException | DomainException $ex) {
            flash('error', $ex->getMessage());
        }
    } elseif ($action === "read" || $action === "unread") {
        try {
            if ($action === 'read') {
                message_mark_read($pdo, $id, 'admin', (int) admin_id(), max(0, (int) ($_POST['through_reply_id'] ?? 0)));
            } else {
                message_mark_unread($pdo, $id, 'admin', (int) admin_id());
            }
        } catch (OutOfBoundsException $ex) {
            flash('error', 'That message no longer exists.');
        }
    } elseif ($action === "reply") {
        $reply = trim(str_replace("\r\n", "\n", $_POST["reply"] ?? ""));
        $stmt = $pdo->prepare("SELECT * FROM contact_messages WHERE id = ?");
        $stmt->execute([$id]);
        $msg = $stmt->fetch();

        if (!$msg) {
            flash("error", "That message no longer exists.");
        } elseif (mb_strlen($reply) < 5 || mb_strlen($reply) > 2000) {
            flash("error", "Your reply must be between 5 and 2000 characters.");
        } else {
            try {
                message_reply_create($pdo, $id, (int) admin_id(), 'admin', $reply, (string) ($_POST['request_token'] ?? ''));
                flash("success", "Your reply was saved on the website. Its email notification is queued.");
            } catch (DomainException $ex) {
                flash('error', $ex->getMessage());
            } catch (Throwable $ex) {
                error_log('Website admin reply could not be saved: ' . $ex->getMessage());
                flash("error", "The reply could not be saved. Please open the conversation and try again.");
            }
        }
    } elseif ($action === "delete") {
        flash('error', 'Conversation history is retained. Use Mark resolved to close an enquiry.');
    }
    redirect("admin/messages.php" . (in_array($action, ['reply', 'resolve', 'reopen'], true) ? '?message=' . $id . '#message-' . $id : ''));
}

$selectedId = (int) ($_GET['message'] ?? 0);
$messageView = in_array($_GET['show'] ?? '', ['open', 'unread', 'closed', 'all'], true) ? $_GET['show'] : 'open';
$messageReplies = [];
$unreadState = message_unread_state($pdo, 'admin', (int) admin_id());
if ($selectedId > 0) {
    $thread = message_thread($pdo, $selectedId);
    $messages = $thread ? [$thread] : [];
    if ($thread) {
        $messageReplies[$selectedId] = message_replies($pdo, $selectedId);
        message_mark_read($pdo, $selectedId, 'admin', (int) admin_id(), message_read_snapshot($thread, $messageReplies[$selectedId]));
        $unreadState = message_unread_state($pdo, 'admin', (int) admin_id());
    }
} else {
    if ($messageView === 'unread') {
        $unreadIds = array_keys(array_filter($unreadState['conversations']));
        if ($unreadIds) {
            $stmt = $pdo->prepare('SELECT * FROM contact_messages WHERE id IN (' . implode(',', array_fill(0, count($unreadIds), '?')) . ') ORDER BY last_activity_at DESC, id DESC');
            $stmt->execute($unreadIds);
            $messages = $stmt->fetchAll();
        } else {
            $messages = [];
        }
    } else {
        $messageWhere = $messageView === 'all' ? '' : ($messageView === 'closed' ? "WHERE lifecycle_status <> 'open'" : "WHERE lifecycle_status = 'open'");
        $messages = $pdo->query("SELECT * FROM contact_messages $messageWhere ORDER BY last_activity_at DESC, id DESC")->fetchAll();
    }
}
$unread = (int) $unreadState['unread'];
$flash = flash_take();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages | Beautified By Lelo</title>
    <?php include __DIR__ . "/../includes/favicon.php"; ?>
    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: #f7f7f7;
            color: #222;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 250px;
            height: 100vh;
            background: #111;
            color: white;
            padding-top: 25px;
        }

        .logo {
            font-size: 25px;
            font-weight: bold;
            padding: 0 25px 35px;
        }

        .sidebar a {
            display: block;
            padding: 18px 25px;
            color: white;
            text-decoration: none;
            font-size: 17px;
        }

        .sidebar a:hover {
            background: #2b2b2b;
        }

        .sidebar a.active {
            background: #2b2b2b;
        }

        /* MAIN */

        .main {
            margin-left: 250px;
            padding: 40px;
        }

        .page-header {
            margin-bottom: 30px;
        }

        .page-header h1 {
            margin: 0 0 8px;
            font-size: 32px;
        }

        .page-header p {
            margin: 0;
            color: #666;
        }

        /* CARD */

        .card {
            background: white;
            border-radius: 18px;
            padding: 30px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.06);
        }

        .card h2 {
            margin-top: 0;
            margin-bottom: 25px;
        }

        /* TABLE */

        .table-container {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1000px;
        }

        th {
            background: #f2f2f2;
            text-align: left;
            padding: 16px;
            font-size: 15px;
        }

        td {
            padding: 16px;
            border-bottom: 1px solid #e5e5e5;
            vertical-align: middle;
        }

        tr:hover {
            background: #fafafa;
        }

        /* STATUS */

        .status {
            display: inline-block;
            padding: 7px 13px;
            border-radius: 20px;
            font-size: 13px;
            font-weight: bold;
        }

        .pending {
            background: #fff3cd;
            color: #856404;
        }

        .confirmed {
            background: #d9f2df;
            color: #1f6b32;
        }

        .completed {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancelled {
            background: #f8d7da;
            color: #842029;
        }

        /* ACTIONS */

        .actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        button {
            border: none;
            border-radius: 8px;
            padding: 9px 13px;
            cursor: pointer;
            font-size: 13px;
        }

        .confirm-btn {
            background: #111;
            color: white;
        }

        .complete-btn {
            background: #d9eaf7;
            color: #1d5276;
        }

        .cancel-btn {
            background: #f1f1f1;
            color: #842029;
        }

        button:hover {
            opacity: 0.85;
        }

        .notes {
            max-width: 250px;
            line-height: 1.5;
            color: #555;
        }

        .no-appointments {
            text-align: center;
            padding: 50px;
            color: #777;
        }

        /* MOBILE */

        @media (max-width: 900px) {

            .sidebar {
                width: 200px;
            }

            .main {
                margin-left: 200px;
                padding: 25px;
            }

        }

    
        .btn { display: inline-block; border: none; border-radius: 8px; padding: 9px 14px; cursor: pointer; font-size: 13px; text-decoration: none; background: #f1f1f1; color: #222; }
        .btn-black { background: #111; color: #fff; }
        .btn-danger { background: #f8d7da; color: #842029; }
        .msg { background: #fff; border-radius: 16px; padding: 22px 24px; box-shadow: 0 3px 15px rgba(0,0,0,0.06); margin-bottom: 16px; border-left: 5px solid #ddd; }
        .msg.unread { border-left-color: #c9a24d; }
        .msg h3 { margin: 0 0 4px; font-size: 17px; }
        .msg .meta { color: #777; font-size: 13px; margin-bottom: 12px; }
        .msg p.body { white-space: pre-wrap; line-height: 1.6; margin: 0 0 16px; }
        .msg .row { display: flex; gap: 8px; flex-wrap: wrap; }
        .new { background: #c9a24d; color: #111; font-size: 11px; font-weight: bold; padding: 3px 9px; border-radius: 99px; margin-left: 8px; }
        .alert { padding: 12px 16px; border-radius: 10px; margin-bottom: 20px; background: #d9f2df; color: #1f6b32; }
        .alert.error { background: #fdecea; color: #8a1f17; }
        .replied { background: #d9f2df; color: #1f6b32; font-size: 11px; font-weight: bold; padding: 3px 9px; border-radius: 99px; margin-left: 8px; }
        .reply-box { background: #f6f6f6; border-radius: 10px; padding: 12px 14px; margin: 0 0 16px; font-size: 14px; white-space: pre-wrap; }
        details.reply summary { cursor: pointer; display: inline-block; }
        details.reply textarea { width: 100%; min-height: 110px; margin: 10px 0; padding: 10px; border: 1px solid #ccc; border-radius: 8px; font: inherit; }
    </style>
</head>
<body class="bbl-admin">

<?php require_once __DIR__ . '/../includes/admin_sidebar.php'; ?>

<div class="main">
    <div class="page-header">
        <h1>Messages</h1>
        <p><span data-message-total><?= $unread ?></span> unread messages. General enquiries archive after <?= message_lifecycle_inactivity_days() ?> days without a new message. Closed history stays available.</p>
    </div>

    <nav class="filters" aria-label="Conversation filters">
        <?php foreach (['open' => 'Open enquiries', 'unread' => 'Unread', 'closed' => 'Closed history', 'all' => 'Show all'] as $viewKey => $viewLabel): ?>
            <a href="messages.php?show=<?= h($viewKey) ?>" class="<?= $messageView === $viewKey && $selectedId === 0 ? 'on' : '' ?>"><?= h($viewLabel) ?></a>
        <?php endforeach; ?>
    </nav>

    <?php foreach ($flash as $m): ?><div class="alert <?= $m["type"] === "error" ? "error" : "" ?>"><?= h($m["message"]) ?></div><?php endforeach; ?>

    <?php if (!$messages): ?><div class="card"><p>No messages.</p></div><?php endif; ?>

    <?php foreach ($messages as $m): ?>
        <?php
            $messageId = (int) $m['id'];
            $replies = $messageReplies[$messageId] ?? message_replies($pdo, $messageId);
            $throughReplyId = message_read_snapshot($m, $replies);
            $threadUnread = (int) ($unreadState['conversations'][$messageId] ?? 0);
            $isOpen = $m['lifecycle_status'] === 'open';
            $context = message_context_resolve($pdo, $m['context_type'], (int) ($m['context_id'] ?? 0), $m['user_id'] === null ? null : (int) $m['user_id']);
        ?>
        <article id="message-<?= $messageId ?>" class="msg <?= $threadUnread ? 'unread' : '' ?>" data-message-thread="<?= $messageId ?>">
            <h3><?= h($m["subject"]) ?><span class="message-unread-badge" data-message-thread-unread="<?= $messageId ?>"<?= $threadUnread ? '' : ' hidden' ?>><?= $threadUnread ?></span><?php if ($m["replied_at"]): ?><span class="replied">REPLIED</span><?php endif; ?></h3>
            <div class="meta"><?= h($m["name"]) ?> · <?= h($m["email"]) ?><?= $m["phone"] ? " · " . h($m["phone"]) : "" ?> · <?= h(date("j M Y, H:i", strtotime($m["created_at"]))) ?></div>
            <p><span class="status"><?= $isOpen ? 'Open' : ($m['lifecycle_status'] === 'resolved' ? 'Resolved' : 'Archived after inactivity') ?></span>
                <?php if ($context && $context['type'] !== 'general'): ?><a class="btn" href="<?= h(url($context['admin_path'])) ?>">View <?= h($context['label']) ?></a><?php endif; ?>
                <?php if (!$isOpen && $m['closed_at']): ?><small>Closed <?= h(date('j M Y, H:i', strtotime($m['closed_at']))) ?>. Reopen to continue this conversation.</small><?php endif; ?>
            </p>
            <p class="body"><?= h($m["message"]) ?></p>
            <?php if (!$replies && $m["reply_text"]): ?>
                <div class="reply-box"><strong>Your reply (<?= h(date("j M Y, H:i", strtotime($m["replied_at"]))) ?>):</strong><br><?= h($m["reply_text"]) ?></div>
            <?php endif; ?>
            <?php foreach ($replies as $replyRow): ?>
                <div class="reply-box" id="reply-<?= (int) $replyRow['id'] ?>"><strong><?= $replyRow['sender_role'] === 'admin' ? 'Lelo' : h($m['name']) ?> (<?= h(date('j M Y, H:i', strtotime($replyRow['created_at']))) ?>):</strong><br><?= h($replyRow['body']) ?></div>
            <?php endforeach; ?>
            <div class="row">
                <a class="btn" href="messages.php?message=<?= (int) $m['id'] ?>#message-<?= (int) $m['id'] ?>">Open conversation</a>
                <?php if ($isOpen): ?>
                <details class="reply" style="width:100%" data-message-open data-message-id="<?= $messageId ?>" data-message-through="<?= $throughReplyId ?>">
                    <summary class="btn btn-black">Reply on website</summary>
                    <form method="POST" action="messages.php"><?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int) $m["id"] ?>"><input type="hidden" name="action" value="reply">
                        <input type="hidden" name="request_token" value="<?= h(bin2hex(random_bytes(32))) ?>">
                        <label class="admin-field-label" for="admin-reply-<?= (int) $m['id'] ?>">Your reply</label>
                        <textarea id="admin-reply-<?= (int) $m['id'] ?>" name="reply" minlength="5" maxlength="2000" required placeholder="Write your reply to <?= h($m["name"]) ?>..."></textarea>
                        <button class="btn btn-black">Send reply</button>
                    </form>
                </details>
                <form method="POST" action="messages.php"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $m["id"] ?>">
                    <input type="hidden" name="through_reply_id" value="<?= $throughReplyId ?>">
                    <input type="hidden" name="action" value="<?= $threadUnread ? 'read' : 'unread' ?>">
                    <button class="btn"><?= $threadUnread ? 'Mark as read' : 'Mark unread' ?></button></form>
                <?php endif; ?>
                <form method="POST" action="messages.php"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $messageId ?>">
                    <input type="hidden" name="action" value="<?= $isOpen ? 'resolve' : 'reopen' ?>">
                    <input type="hidden" name="lifecycle_version" value="<?= (int) $m['lifecycle_version'] ?>">
                    <button class="btn<?= $isOpen ? '' : ' btn-black' ?>"><?= $isOpen ? 'Mark resolved' : 'Reopen conversation' ?></button></form>
            </div>
        </article>
    <?php endforeach; ?>
</div>
</body>
</html>
