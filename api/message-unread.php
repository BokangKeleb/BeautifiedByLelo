<?php
/* Same-origin, recipient-scoped counts and CSRF-protected read receipts. */
define('BBL_EMAIL_NO_AUTO_DISPATCH', true);
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/messages.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');

function unread_response(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

$role = is_string($_GET['role'] ?? null) ? $_GET['role'] : '';
if (!in_array($role, ['customer', 'admin'], true)) { unread_response(400, ['error' => 'Invalid recipient.']); }
$userId = $role === 'admin' ? admin_id() : customer_id();
if ($userId === null) {
    unread_response(customer_id() !== null || admin_id() !== null ? 403 : 401, ['error' => 'Please sign in.']);
}
if (!message_read_recipient_valid($pdo, $role, $userId)) { unread_response(403, ['error' => 'Access denied.']); }
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    unread_response(405, ['error' => 'Method not allowed.']);
}
if ($method === 'GET' && isset($_GET['action'])) { unread_response(405, ['error' => 'Use POST to change read status.']); }
try {
    if ($method === 'POST') {
        if (!is_string($_POST['csrf'] ?? null) || !csrf_valid()) { unread_response(400, ['error' => 'Please refresh the page and try again.']); }
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'read') {
            $id = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $through = filter_var($_POST['through_reply_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($id === false || $through === false) { unread_response(400, ['error' => 'Invalid conversation.']); }
            message_mark_read($pdo, $id, $role, $userId, $through);
        } elseif ($action === 'notification_read' && $role === 'customer') {
            $id = filter_var($_POST['notification_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) { unread_response(400, ['error' => 'Invalid update.']); }
            if (!message_notification_mark_read($pdo, $id, $userId)) { unread_response(404, ['error' => 'That update is not available.']); }
        } else { unread_response(400, ['error' => 'Invalid action.']); }
    }
    $state = message_unread_state($pdo, $role, $userId);
    $state['csrf'] = csrf_token();
    unread_response(200, $state);
} catch (OutOfBoundsException $ex) {
    unread_response(404, ['error' => 'That conversation is not available.']);
} catch (Throwable $ex) {
    error_log('Unread message status failed: ' . $ex->getMessage());
    unread_response(500, ['error' => 'Message status could not be refreshed.']);
}
