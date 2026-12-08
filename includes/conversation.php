<?php
// Shared customer transcript and reply form for Account and email deep links.
$conversationId = (int) $conversationThread['id'];
$conversationHasAdminReply = (bool) array_filter($conversationReplies, static fn(array $row): bool => $row['sender_role'] === 'admin');
$conversationStatus = $conversationThread['lifecycle_status'] ?? 'open';
$conversationOpen = $conversationStatus === 'open';
$conversationContext = ($conversationThread['context_type'] ?? 'general') !== 'general'
    ? message_context_resolve($pdo, (string) $conversationThread['context_type'], (int) ($conversationThread['context_id'] ?? 0), customer_id()) : null;
?>
<div class="conversation-status" data-conversation-status="<?= e($conversationStatus) ?>">
    <span class="conversation-state"><?= $conversationOpen ? 'Open' : ($conversationStatus === 'resolved' ? 'Resolved' : 'Closed after inactivity') ?></span>
    <?php if ($conversationContext): ?><a href="<?= e(url($conversationContext['customer_path'])) ?>">About <?= e($conversationContext['label']) ?></a><?php endif; ?>
    <?php if (!$conversationOpen): ?><p><?= $conversationStatus === 'resolved' ? 'This enquiry was marked resolved.' : 'This general enquiry closed after ' . message_lifecycle_inactivity_days() . ' days without a new message.' ?> Your conversation history is kept. Reopen it to continue.</p><?php endif; ?>
    <?php if (!$conversationOpen && !empty($conversationThread['closed_at'])): ?><small>Closed <?= e(date('j M Y, H:i', strtotime($conversationThread['closed_at']))) ?></small><?php endif; ?>
</div>
<?php foreach ($conversationErrors as $conversationError): ?><p class="form-alert form-alert-error" role="alert"><?= e($conversationError) ?></p><?php endforeach; ?>
<div class="conversation-history" aria-label="Conversation history">
    <article id="message-<?= $conversationId ?>" class="conversation-message is-customer" data-sender="customer">
        <div class="conversation-message-meta"><strong>You</strong><time datetime="<?= e(date('c', strtotime($conversationThread['created_at']))) ?>"><?= e(date('j M Y, H:i', strtotime($conversationThread['created_at']))) ?></time></div>
        <p><?= e($conversationThread['message']) ?></p>
    </article>
    <?php if (!$conversationHasAdminReply && !empty($conversationThread['reply_text'])): ?>
        <article class="conversation-message is-admin" data-sender="admin">
            <div class="conversation-message-meta"><strong>Lelo</strong><time datetime="<?= e(date('c', strtotime($conversationThread['replied_at'] ?: $conversationThread['created_at']))) ?>"><?= e(date('j M Y, H:i', strtotime($conversationThread['replied_at'] ?: $conversationThread['created_at']))) ?></time></div>
            <p><?= e($conversationThread['reply_text']) ?></p>
        </article>
    <?php endif; ?>
    <?php foreach ($conversationReplies as $conversationReply): ?>
        <article id="reply-<?= (int) $conversationReply['id'] ?>" class="conversation-message <?= $conversationReply['sender_role'] === 'admin' ? 'is-admin' : 'is-customer' ?>" data-sender="<?= $conversationReply['sender_role'] === 'admin' ? 'admin' : 'customer' ?>">
            <div class="conversation-message-meta"><strong><?= $conversationReply['sender_role'] === 'admin' ? 'Lelo' : 'You' ?></strong><time datetime="<?= e(date('c', strtotime($conversationReply['created_at']))) ?>"><?= e(date('j M Y, H:i', strtotime($conversationReply['created_at']))) ?></time></div>
            <p><?= e($conversationReply['body']) ?></p>
        </article>
    <?php endforeach; ?>
</div>
<?php if ($conversationOpen): ?>
<form class="conversation-reply" id="conversation-reply-<?= $conversationId ?>" method="POST" action="<?= e(url('message.php?id=' . $conversationId)) ?>">
    <h3>Reply to this conversation</h3>
    <?= csrf_field() ?>
    <input type="hidden" name="request_token" value="<?= e($conversationRequestToken) ?>">
    <?php if ($conversationReplySource === 'account'): ?><input type="hidden" name="reply_source" value="account"><?php endif; ?>
    <div class="form-field"><label for="reply-text-<?= $conversationId ?>">Your reply</label><textarea id="reply-text-<?= $conversationId ?>" name="reply" rows="4" minlength="5" maxlength="2000" required><?= e($conversationReplyValue) ?></textarea></div>
    <button class="form-button" type="submit">SEND REPLY</button>
</form>
<?php elseif ($conversationReplyValue !== ''): ?>
    <div class="conversation-unsent"><label for="unsent-reply-<?= $conversationId ?>">Your unsent reply</label><textarea id="unsent-reply-<?= $conversationId ?>" readonly rows="4"><?= e($conversationReplyValue) ?></textarea><p>Reopen this conversation to continue editing your reply.</p></div>
<?php endif; ?>
<form class="conversation-lifecycle" id="conversation-lifecycle-<?= $conversationId ?>" method="POST" action="<?= e(url('message.php?id=' . $conversationId)) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="<?= $conversationOpen ? 'resolve' : 'reopen' ?>">
    <input type="hidden" name="lifecycle_version" value="<?= (int) ($conversationThread['lifecycle_version'] ?? 0) ?>">
    <?php if ($conversationReplySource === 'account'): ?><input type="hidden" name="reply_source" value="account"><?php endif; ?>
    <?php if (!$conversationOpen && $conversationReplyValue !== ''): ?><input type="hidden" name="reply_draft" value="<?= e($conversationReplyValue) ?>"><?php endif; ?>
    <button class="link-button" type="submit"><?= $conversationOpen ? 'Mark as resolved' : 'Reopen conversation' ?></button>
    <p class="muted"><?= $conversationOpen ? 'Finished with this enquiry? Close it while keeping the history.' : 'Reopening keeps the same conversation and its previous messages.' ?></p>
</form>
