# Changelog

## Unreleased

- **Docs (orders):** the modify-order example, the `placeOrder()` doc comment and the order tests use the wire field names (`orderQty`, `action`, `price`, `stopPrice`, `timeInForce`); `quantity`, `side` and `limitPrice` were not the order-command contract.
- **Fix (orders):** `placeOrder()`/`modifyOrder()` send a known `assetType`/`asset_type` as its lowercase wire value (uppercase aliases such as `OPTION` become `equity_option`, as in the Node SDK; unknown values pass through). An Event Contract order without `positionEffect` `open`/`close` throws `InvalidArgumentException` before any request. New `FinaticServer::toOrderAssetTypeWire()`.
- **BREAKING (pagination):** when `has_more` is true but the next cursor is missing, empty, already used (including A-B-A loops) or does not advance, iteration throws the new `PaginationException` after the rows already fetched, instead of stopping silently with a truncated listing.
- **Fix (retry):** `Retry-After` accepts only delta-seconds (digits, optional fraction) or an exact IMF-fixdate HTTP-date. Signs, exponents and relative `strtotime()` phrases such as `+1 hour` or `now` are ignored and the normal backoff applies.
- **Fix (portal):** the invalid-portal-URL error no longer includes the URL, which carries a secret token.
- **Fix (realtime):** events with no `eventId` are never de-duplicated; before, every such event after the first was dropped.
- **Fix (realtime):** a connection whose server never sends `ready` reconnects after two heartbeats (60 s by default) instead of staying `connecting` forever.
- **Fix (realtime):** an event whose handler throws is reported through `onError` and is not marked as handled: it does not move the resume position or enter the dedupe set, so a resume replays it (unless a later event is handled first).
- **Feature (webhooks):** signature v2. `Finatic-Signature-Timestamp` + `Finatic-Signature-V2` sign `<send time>.<body>`; the replay window is measured on the signed send time (not the body `createdAt`), so late deliveries verify. v1-only deliveries still verify (no freshness check). Verification accepts several secrets for rotation.
- **BREAKING (webhooks):** the summary events `account.orders.updated` and `account.transactions.updated` are no longer in the event catalog; use the per-item `order.*` / `account.transaction.created` events. `account.risk.updated` is now in the catalog.
- **Fix (models):** money and open-enum fields of orders, fills and positions (`quantity`, `price`, `commission`, `marketValue`, `costBasis`, `status`, `assetType`...) decoded to empty objects. They are now strings; a JSON number is read as its plain decimal text (`DecimalText`), and every other number field is a decimal string too, so money never passes through settype()/binary float formatting.
- **BREAKING (models):** the empty union classes (`Quantity`, `Quantity1`, `Price`, `Status`, ...) are gone; number fields are typed `string` instead of `float`.
- **Fix (webhooks):** `verify()` no longer rejects a validly signed delivery whose data shape is unknown. **BREAKING:** grouped-sync summaries are gone from the API (`account.orders.updated` / `account.transactions.updated`): `decodeGroupedSync()`, `GROUPED_SYNC_EVENT_RESOURCES` and `WebhookEvent::$syncSummary` are removed; `$event->data` holds the body data. Signature verification is unchanged.
- **Spec:** regenerated from FinaticAPI develop: adds `createConnectLink`, `rotateWebhookSecret`, `resumeWebhookSubscription`, `listWebhookRedeliveries`, `createWebhookRedelivery`, `getWebhookRedelivery`. **BREAKING:** removes `company()` / `CompanyApi` (mt-ingest-host routes) and `iterateAccountResource` (`GET /accounts/{accountId}/{resource}`), both removed from the API.
- **BREAKING (realtime):** the resume-gap `earliestSequence` is `?int` (null when the server holds no events) instead of being coerced to 0; callers that compared it to an int must handle null.

## 0.4.1

### Fixes

- **sdk:** keep realtime() API reachable, extract field from details.errors, fix order sample

## 0.4.0

### Features

- **sdk:** bring the PHP server SDK to the shared helper-layer contract

## 0.3.0

### Features

- **spec:** regenerate from FinaticAPI 3c69819a995e

### Fixes

- **generate:** escape apostrophes in generated PHP string defaults

## 0.2.0

### Features

- expose company() and realtime() generated API accessors
- **spec:** regenerate from FinaticAPI 6e52f604; infer environment from key prefix

### Fixes

- **mock:** include required syncStatus in account mock
- **ci:** remove unconditional dependency auto-enable (#9)
- **ci:** stage release and spec-sync changes with plain git add -A

## 0.1.0

First release of the PHP server SDK, at parity with the Python and Node server
SDKs. Licensed under the Apache License, Version 2.0.

### Features

- Generated client for the curated FinaticAPI server surface (38 operations:
  sessions, accounts, orders, fills, positions, balances, transactions, account
  grants, integrations, user lifecycle, webhook subscriptions) from
  FinaticORG/FinaticAPI@fd1d64a with openapi-generator 7.18.0 (`php-nextgen`).
- `FinaticServer` client with `getToken`, `startSession` (returns a `Session`
  with `authenticated`, `status`, `providedUserIdRejected`,
  `portalConnectionManagementPending`), `getPortalUrl` with Connect options,
  shared configuration for every generated API, and `FinaticServer::call()`
  to turn error envelopes into `FinaticApiException`.
- `placeOrder` / `modifyOrder` helpers (required `Idempotency-Key`). The order
  payload is a plain associative array, so provider-specific fields are sent
  as given (the generator would otherwise drop them from the typed
  `AccountOrderPayload`).
- `Webhooks::verify()`: HMAC-SHA256 over the raw body (`Finatic-Signature` /
  `X-Finatic-Signature: sha256=<hex>`), `hash_equals` compare, replay window
  on the signed `createdAt` (300 s default), stable failure reasons,
  grouped-sync summaries decoded into `syncSummary`, newer event types
  accepted. Verified against the sender-signed fixtures shared with the Python
  and Node SDKs.
- `RetryMiddleware` (Guzzle): retries idempotent requests (GET/HEAD/OPTIONS,
  writes with an `Idempotency-Key`) on 429/502/503/504 and network errors or
  timeouts,
  full-jitter backoff, `Retry-After` honored up to 60 s. `max_retries` /
  `FINATIC_MAX_RETRIES`.
- Generator-based pagination: `iterateOrders`, `iteratePositions`,
  `iterateBalances`, `iterateTransactions`, `iterateAccountResource`
  (page tokens) and `iterateOrderFills` (offsets).
- `X-Finatic-SDK: finatic/server-sdk/<version>` on every request.
