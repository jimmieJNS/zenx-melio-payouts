<?php
if (!defined('IS_ADMIN_FLAG') && PHP_SAPI !== 'cli') { die('Illegal Access'); }
/**
 * Melio webhook receiver. Standard Webhooks signed deliveries only.
 * Returns 503 until a webhook secret is saved in admin Settings, so
 * nothing is accepted before credentials exist. Logs event type/id
 * only - never the payload, never secrets.
 */
require_once dirname(__DIR__, 5) . '/catalog/includes/classes/ZenxMelioManager.php';
require_once dirname(__DIR__, 5) . '/catalog/includes/classes/ZenxMelioClient.php';

function zm_webhook_reply(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['ok' => $code < 300, 'message' => $msg]);
    exit;
}

ZenxMelioManager::ensureSchema();
$s = ZenxMelioManager::settings();
if (($s['enabled'] ?? '0') !== '1' || trim((string)($s['webhook_secret'] ?? '')) === '') {
    zm_webhook_reply(503, 'Melio webhooks not configured yet.');
}
$body = (string)file_get_contents('php://input');
$id = (string)($_SERVER['HTTP_WEBHOOK_ID'] ?? '');
$ts = (string)($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '');
$sig = (string)($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '');
if (!ZenxMelioManager::verifyWebhook((string)$s['webhook_secret'], $id, $ts, $body, $sig)) {
    ZenxMelioManager::audit('melio-webhook', 'webhook_rejected', 0, 'Bad signature or stale timestamp.');
    zm_webhook_reply(401, 'Invalid signature.');
}
$event = json_decode($body, true);
$type = is_array($event) ? (string)($event['type'] ?? $event['event'] ?? 'unknown') : 'unknown';
$resourceId = '';
if (is_array($event)) {
    $resourceId = (string)($event['data']['id'] ?? $event['resource_id'] ?? $event['id'] ?? '');
}
global $db;
$paymentId = 0;
if ($resourceId !== '') {
    $r = $db->Execute("SELECT payment_id FROM " . ZenxMelioManager::tables()['payments']
        . " WHERE melio_payment_id = '" . ZenxMelioManager::esc($resourceId) . "' LIMIT 1");
    if (!$r->EOF) {
        $paymentId = (int)$r->fields['payment_id'];
        $db->Execute("UPDATE " . ZenxMelioManager::tables()['payments']
            . " SET last_event = '" . ZenxMelioManager::esc(substr($type, 0, 100))
            . "', last_event_at = NOW(), last_modified = NOW() WHERE payment_id = " . $paymentId);
    }
}
if ($paymentId > 0 && strpos($type, 'api.payment.') === 0) {
    // Payload is a notification only: fetch current state and apply it
    // (production Zen Books post/reverse happens inside apply).
    ZenxMelioManager::refreshPayment($paymentId, 'melio-webhook');
}
ZenxMelioManager::audit('melio-webhook', 'webhook_received', $paymentId,
    'Event ' . substr($type, 0, 80) . ($resourceId !== '' ? ' resource ' . substr($resourceId, 0, 60) : ''));
zm_webhook_reply(200, 'Received.');
