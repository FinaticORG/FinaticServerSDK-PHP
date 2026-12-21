# Finatic Server SDK (PHP)

PHP SDK for embedding Finatic in **your backend**. Keep the company API key on
the server. Mint a 90-second one-time token for a Client SDK (browser or
mobile), or start a session and redirect to Connect.

## Install

```bash
composer require finatic/server-sdk
```

Requires PHP 8.1 or newer with `curl`, `json` and `mbstring`. HTTP goes
through Guzzle 7. The optional [Realtime](#realtime-beta) client also needs
`composer require textalk/websocket`.

## Create a client

Options: `base_url`, `environment`, `max_retries` (default 3; `0` disables),
`handler` (a Guzzle handler) and `guzzle` (extra Guzzle options).

```php
use Finatic\Server\FinaticServer;

$finatic = new FinaticServer(getenv('FINATIC_API_KEY'), ['environment' => 'sandbox']);

// Client SDK (browser/mobile): 90-second token. Never send the API key to a device.
$token = $finatic->getToken();

// Redirect flow: start a session first (getPortalUrl requires it).
$finatic->startSession();
$portalUrl = $finatic->getPortalUrl(['mode' => 'dark']);

// After account.grant.created, start a session for that portal user, then read.
$session = $finatic->startSession('user-from-connect-onSuccess');
if (!$session->authenticated) {
    throw new RuntimeException("session is {$session->status}");
}
$accounts = FinaticServer::call(fn () => $finatic->accounts()->listAccounts())->getSuccess()->getData();
foreach ($finatic->iteratePositions($accounts[0]['accountId']) as $position) {
    // ...
}
```

Runnable versions: [`examples/quickstart.php`](examples/quickstart.php) and
[`examples/webhook.php`](examples/webhook.php).

## Sandbox vs live

The environment is chosen in this order: the `environment` option, the
`FINATIC_API_ENVIRONMENT` variable, the key prefix (`fntc_sandbox_` means
`sandbox`), otherwise `live`. It is sent as `X-Finatic-Environment` on every
request, and `$finatic->environment()` returns what was detected. Sandbox
uses Finatic synthetic data; broker paper/sim accounts stay `live`.

## Auth model

| Credential | Where it lives | Used for |
|------------|----------------|----------|
| Company API key (`x-api-key`) | Your backend only | `getToken`, `startSession`, company session routes |
| One-time token | Handed to a Client SDK, 90-second TTL | `POST /api/v1/session/start` |
| Session id (`x-session-id`) | Held by the client after `startSession` | Account-scoped reads and orders |

`startSession()` returns a `Session` whose `authenticated` flag is separate
from success: account reads need an `active` session that carries the
server-authoritative user id. It also exposes `status`,
`providedUserIdRejected` and `portalConnectionManagementPending`.

Generated operations are on `accounts()`, `accountGrants()`, `session()`,
`sessions()`, `integrations()`, `userLifecycle()` and `webhooks()`; they share
the client's configuration, so they authenticate with the current session.
Wrap a generated call in `FinaticServer::call(fn () => ...)` to turn error
envelopes into exceptions. Order commands take an `Idempotency-Key`; set one so
the call is safe to retry.

## Place an order (idempotency key)

Fetch the broker schema, then send an idempotent command:

```php
$key = FinaticServer::newIdempotencyKey(); // store it with your order record
$schema = FinaticServer::call(fn () => $finatic->accounts()->getOrderSchemas($accountId, 'place'));
$result = $finatic->placeOrder(
    $accountId,
    ['symbol' => 'AAPL', 'assetType' => 'equity', 'orderType' => 'market', 'action' => 'buy', 'orderQty' => '1', 'timeInForce' => 'day'],
    idempotencyKey: $key,
);
$finatic->modifyOrder($accountId, $orderId, ['orderQty' => 2, 'price' => '190.25'], idempotencyKey: FinaticServer::newIdempotencyKey());
$finatic->cancelOrder($accountId, $orderId, idempotencyKey: FinaticServer::newIdempotencyKey());
```

Prices and quantities are decimal strings (`'190.25'`, `'0.000000000000000001'`); the digits go to the API
untouched, and responses give money back as exact text. Never build a price with float arithmetic (`0.1 + 0.2`);
use `bcadd('0.1', '0.2', 2)` and friends. A PHP float is still accepted for compatibility and converted by its
shortest round-trip digits (`0.1` is sent as the number `0.1`); `NaN`/`INF` throw. Amounts are written as exact JSON
numbers, never quoted text.

The order is a plain associative array sent as `{"order": ...}` with every key
preserved, including provider-specific fields and `finaticInstrumentId` /
`instrumentId`. `idempotencyKey` is required for place, modify and cancel (an empty key is
rejected before any request) and is sent as `Idempotency-Key`; it is what lets
the retry layer safely retry the write. With the generated API
directly, pass the same array:
`new AccountOrderCommandRequest(['order' => [...]])`.

## Embed Connect

Connect is the hosted flow at `finatic.dev/connect`. `getPortalUrl($options)`
returns the URL for the current session; options are `theme` (preset string,
`['preset' => ...]` or `['custom' => [...]]`), `brokers`, `kind`
(`broker`/`exchange`), `asset_classes`, `capabilities`, `stage`, `email` and
`mode`. Treat the full URL as secret. Wait for the `account.grant.created`
webhook (or poll accounts on an active session) before account-scoped reads.

## Verify a webhook

Every delivery carries `Finatic-Signature: sha256=<hex>` (also sent as
`X-Finatic-Signature`): HMAC-SHA256 of the exact raw request body, keyed with
your endpoint's signing secret as given (its UTF-8 bytes; do not hex-decode
it). `Webhooks::verify()` checks it in constant time (`hash_equals`), checks
the signed `createdAt` against a replay window (default 300 seconds), and
returns a `WebhookEvent`:

```php
use Finatic\Server\WebhookVerificationException;
use Finatic\Server\Webhooks;

$rawBody = file_get_contents('php://input');
try {
    $event = Webhooks::verify($rawBody, getallheaders(), getenv('FINATIC_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    exit($e->reason); // e.g. signature_mismatch, timestamp_outside_tolerance
}
if (alreadyProcessed($event->eventId)) {
    exit;
}
echo $event->eventType, ' ', $event->eventId;
```

- Pass the raw body string, never a re-encoded array: re-serializing cannot
  reproduce the signed bytes. Headers may be a plain array or PSR-7
  `$request->getHeaders()`; names are matched case-insensitively.
- **Deduplicate on `eventId`.** Delivery is at-least-once: retries and
  redeliveries send the same `eventId` and `createdAt`.
- **Signing (v2) and replay window.** Each delivery carries a signed send-time
  timestamp: `Finatic-Signature-Timestamp` (Unix seconds of this attempt) and
  `Finatic-Signature-V2: v2=<hex>`, an HMAC-SHA256 of `"<timestamp>.<raw body>"`.
  The window (300 seconds by default, either direction) is checked against that
  signed send time, never against the event time, so a late or backlog delivery
  is still accepted. Pass `null` (or `0`) as `$toleranceSeconds` to skip it. The
  legacy `Finatic-Signature: sha256=<hex>` header is still sent and is verified
  when a delivery has no v2 headers (no window applies then). A delivery with
  only one of the two v2 headers is rejected.
- **Secret rotation.** `$secret` may be a list:
  `Webhooks::verify($body, $headers, [$newSecret, $oldSecret])`. A delivery is
  accepted if any listed secret matches any signature entry (during a rotation
  Finatic sends one entry per active secret).
- Failure reasons are stable: `missing_signature`, `invalid_signature_format`,
  `signature_mismatch`, `invalid_payload`, `timestamp_outside_tolerance`.
- An `eventType` newer than this SDK is accepted (`$event->isKnownEventType()`
  is then false); unknown fields stay in `$event->raw`, and `$event->data` is the
  decoded body data whatever its shape.
  The summary events (`account.orders.updated`, `account.transactions.updated`) no longer exist: use the per-item `order.*` and `account.transaction.created` events, and `account.sync.succeeded` for the first sync.

The tests verify deliveries signed by the Finatic webhook sender
(`tests/fixtures/webhook-signature-fixtures.json`, byte-identical in all server
SDKs).

## Errors and retries

Helper methods and `FinaticServer::call()` throw `FinaticApiException`
(`statusCode`, `errorCode`, `traceId`, `details`, plus `field`, `category` and
`retryAfter` when known) for API error envelopes and HTTP failures. `field` is
the offending request field (`error.field`, else `error.details.field`, else
the first `error.fields[].path`, else the first 422 `detail[].loc` joined by
`.`). Network failures and non-JSON bodies surface as the same type with the
status and message. Raw generated calls throw `Finatic\Server\ApiException`;
wrap them with `FinaticServer::call(fn () => ...)`.

Requests are retried on 429/502/503/504 and on network errors or timeouts
(no response): GET/HEAD/OPTIONS
always, writes only when they carry an `Idempotency-Key`. Writes without one
are never retried. Backoff is exponential with full jitter (0.5 s base, 8 s
cap) and `Retry-After` is honored up to 60 seconds; a longer `Retry-After`
returns the response. Configure with the `max_retries` option or
`FINATIC_MAX_RETRIES` (default 3; `0` disables). The policy is the Guzzle
middleware `Finatic\Server\RetryMiddleware`, which you can add to your own
handler stack.

## Paginate

`Pagination::paginate()` turns any generated list call into a lazy
`Generator` of rows. Your closure fetches one page; token mode (default)
receives the page token, offset mode receives the offset:

```php
use Finatic\Server\Pagination;

$api = $finatic->accounts();
foreach (Pagination::paginate(fn (?string $token) => $api->listOrders('acct_123', 100, null, null, null, $token)) as $order) {
    echo $order->getOrderId(), "\n";
}
// Offset paging: Pagination::paginate(fn (int $offset) => $api->listOrderFills(..., $offset), Pagination::OFFSET)
```

Errors surface as `FinaticApiException`. The ready-made
`iterateOrders`, `iteratePositions`, `iterateBalances` and `iterateTransactions`
are generators that follow
`meta.next_page_token`; `iterateOrderFills` follows `meta.next_offset`.
Iteration stops on a repeated token or a non-advancing offset.

## Realtime (beta)

Live events over WebSocket for a started session. Beta: realtime is rolling
out and may not be enabled on every environment yet; keep webhooks for durable
delivery and reload through REST after a resume gap. PHP has no built-in
WebSocket client, so install one: `composer require textalk/websocket`
(without it `realtime()` throws a clear error unless you pass a
`socket_factory` returning a `Finatic\Server\Realtime\RealtimeSocket`).

```php
$finatic->startSession($userId);
$rt = $finatic->realtime();
$rt->onResumeGap(fn (array $gap) => reloadFromRest());
$rt->onError(fn ($e) => error_log($e->getMessage()));
$sub = $rt->subscribe(function (array $m) {
    echo $m['sequence'], ' ', $m['event']['eventType'], "\n"; // $m['event'] is the webhook body
}, ['order.created'], ['acct_123']); // events and accounts are optional filters
$rt->run(); // blocks; call $rt->close() from a handler to stop
```

`run()` fetches a fresh ticket on every connect, pings every 30 seconds
(reconnecting after two missed pongs), reconnects with jittered backoff
(0.5 s to 30 s), resumes from the last sequence, and de-duplicates events per
subscription. A fatal close (4400, 4403) or ticket rejection ends the loop
with `status() === 'error'` and `error()` set. `status()` is one of `idle`,
`connecting`, `open`, `reconnecting`, `closed`, `error`; `onStatusChange`
reports transitions. Handler exceptions go to `onError`.

## SDK identification

Each request sends `X-Finatic-SDK: finatic/server-sdk/<version>` so Finatic
can tell which SDK versions are in use. It carries no user data.

## Package layout

| Path | Role |
|------|------|
| `src/FinaticServer.php`, `Session.php`, `PortalUrl.php`, `RetryMiddleware.php`, `Pagination.php`, `FinaticApiException.php`, `Realtime/`, `Webhooks.php`, `WebhookEvent.php`, `Version.php` | Hand-written client, retries, iterators, webhook verification |
| `src/Api/`, `src/Model/`, `src/Configuration.php`, `src/ObjectSerializer.php`, ... | Generated from the FinaticAPI OpenAPI contract (openapi-generator 7.18.0, `php-nextgen`) |
| `spec/` | Pinned FinaticAPI artifact (+ sha256 provenance) and the curated server spec |
| `scripts/` | `generate.sh`, `tooling.sh` (shared sdk-tooling: curate, drift, pull, version, changelog) |

## Hand-written vs generated files

| Kind | Files |
|------|-------|
| Hand-written (edit these) | `src/`: `FinaticServer`, `Session`, `PortalUrl`, `RetryMiddleware`, `Pagination`, `PaginationException`, `FinaticApiException`, `Realtime/*`, `Webhooks`, `WebhookEvent`, `WebhookEventTypes`, `WebhookVerificationException`, `DecimalFields`, `DecimalText`, `ExactJson`, `Version` |
| Generated from the FinaticAPI OpenAPI contract (do not edit; regenerate with `scripts/generate.sh`) | `src/{Api,Model}/**`, `ApiException`, `Configuration`, `FormDataProcessor`, `HeaderSelector`, `ObjectSerializer` |
| Pinned spec | `spec/` (artifact, provenance, curated server spec) |

`.gitattributes` marks the generated paths `linguist-generated`, so GitHub collapses them in diffs and leaves them out of language statistics. Keep it in step with this table when generated paths change.

## Common commands

| Task | Command |
|------|---------|
| Test | `composer install && vendor/bin/phpunit` |
| Regenerate | `scripts/generate.sh` (needs Docker) |
| Drift check | `scripts/tooling.sh check_drift` |
| Smoke vs mock | `mock/run.sh server && php examples/smoke.php` |

## Documentation

- Quick start: https://finatic.dev/docs/quick-start/quick-start
- Embed Connect: https://finatic.dev/docs/quick-start/account-grants
- API reference: https://finatic.dev/docs/api-reference
- OpenAPI: https://finatic.dev/openapi.json
- Python SDK: https://github.com/FinaticORG/FinaticServerSDK-Python
- Node SDK: https://github.com/FinaticORG/FinaticServerSDK-Node

## License

Licensed under the [Apache License, Version 2.0](LICENSE). See [NOTICE](NOTICE).
The license covers this SDK only; use of the Finatic API and service is subject
to Finatic's terms of service.
