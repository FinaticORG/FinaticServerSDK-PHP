# Changelog

## Unreleased

### Fixes

- `realtime()` returns the realtime client again with the generated ticket API reachable through it (`realtime()->createRealtimeTicket()` works as in 0.3.x). A missing websocket library is a fatal `no_websocket` error instead of a silent retry.
- `FinaticApiException::field` is now filled from `error.details.errors[0].loc` (API validation errors), and the README order sample uses the API's order body.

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
