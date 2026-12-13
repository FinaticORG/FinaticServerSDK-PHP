<?php
// Webhook receiver: verify the signature and replay window, dedupe on eventId.
//
//   FINATIC_WEBHOOK_SECRET=... php -S 0.0.0.0:8080 examples/webhook.php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Finatic\Server\WebhookVerificationException;
use Finatic\Server\Webhooks;

$rawBody = (string) file_get_contents('php://input');   // the exact bytes that were signed
try {
    $event = Webhooks::verify($rawBody, getallheaders(), (string) getenv('FINATIC_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    echo $e->reason;   // e.g. signature_mismatch, timestamp_outside_tolerance
    return;
}

// Delivery is at-least-once: dedupe on eventId with a durable store.
$seenFile = sys_get_temp_dir() . '/finatic-webhook-' . sha1($event->eventId);
if (file_exists($seenFile)) {
    http_response_code(200);
    return;
}
touch($seenFile);

error_log("{$event->eventType} {$event->eventId}");
if ($event->syncSummary !== null) {
    error_log('  batch ' . $event->syncSummary->getBatchId() . ' -> ' . $event->syncSummary->getResult()->getResourceUrl());
}
http_response_code(200);
