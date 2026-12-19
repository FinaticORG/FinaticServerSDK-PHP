<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/**
 * Verify Finatic webhook deliveries.
 *
 * Finatic signs each delivery two ways (both mirrored as X-Finatic-*):
 *  - v1: `Finatic-Signature: sha256=<hex>` = HMAC-SHA256(secret, rawBody)
 *  - v2: `Finatic-Signature-Timestamp: <unix seconds of the SEND attempt>` and
 *        `Finatic-Signature-V2: v2=<hex>` = HMAC-SHA256(secret, "<ts>.<rawBody>")
 * The secret is used as its UTF-8 bytes, as-is. During a secret rotation the
 * signature headers may hold several comma-separated entries (one per active
 * secret). The replay window is measured against the signed send time (v2)
 * only, never the event time in the body. Deliveries are at-least-once:
 * deduplicate on eventId.
 */
final class Webhooks
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const SIGNATURE_HEADERS = ['finatic-signature', 'x-finatic-signature'];
    public const TIMESTAMP_HEADERS = ['finatic-signature-timestamp', 'x-finatic-signature-timestamp'];
    public const SIGNATURE_V2_HEADERS = ['finatic-signature-v2', 'x-finatic-signature-v2'];

    /**
     * Constant-time check of "sha256=<hex>" (comma-separated list allowed) against
     * HMAC-SHA256(secret, rawBody). No replay window.
     *
     * @param string|list<string> $secret one secret, or several during a rotation
     */
    public static function verifySignature(string $rawBody, ?string $signatureHeader, string|array $secret): bool
    {
        $entries = self::entries((string) $signatureHeader, 'sha256=');
        $secrets = self::secrets($secret);
        if ($entries === null || $secrets === []) {
            return false;
        }
        return self::anyMatch($secrets, $entries, static fn (string $s): string => hash_hmac('sha256', $rawBody, $s));
    }

    /**
     * Verify a delivery and return the decoded event.
     *
     * @param string $rawBody the request body exactly as received (e.g. file_get_contents('php://input'))
     * @param array<string,string|list<string>> $headers request headers; names are case-insensitive,
     *        values may be strings or PSR-7 style lists ($request->getHeaders())
     * @param string|list<string> $secret the endpoint secret, or a list while a rotation overlaps
     * @param int|null $toleranceSeconds replay window checked against the signed send-time header;
     *        null or a value <= 0 skips it. Deliveries with only the legacy v1 signature have no
     *        trusted send time, so no window applies to them.
     *
     * @throws WebhookVerificationException
     */
    public static function verify(string $rawBody, array $headers, string|array $secret, ?int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS, ?\DateTimeInterface $now = null): WebhookEvent
    {
        $secrets = self::secrets($secret);
        if ($secrets === []) {
            throw new \InvalidArgumentException('verify() needs the endpoint signing secret');
        }
        $timestamp = self::header($headers, self::TIMESTAMP_HEADERS);
        $v2 = self::header($headers, self::SIGNATURE_V2_HEADERS);
        if ($timestamp === null && $v2 === null) {
            self::verifyV1($rawBody, $headers, $secrets);
        } else {
            self::verifyV2($rawBody, $timestamp, $v2, $secrets, $toleranceSeconds, $now);
        }

        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'webhook body is not valid JSON');
        }
        if (!is_array($event) || array_is_list($event) && $event !== []) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'webhook body must be a JSON object');
        }
        return self::validated($event, $rawBody, self::parseInstant($event['createdAt'] ?? null));
    }

    /**
     * @param array<string,mixed> $headers
     * @param list<string> $secrets
     */
    private static function verifyV1(string $rawBody, array $headers, array $secrets): void
    {
        $signature = self::header($headers, self::SIGNATURE_HEADERS);
        if ($signature === null) {
            throw new WebhookVerificationException(WebhookVerificationException::MISSING_SIGNATURE, 'Finatic-Signature header is missing');
        }
        $entries = self::entries($signature, 'sha256=');
        if ($entries === null) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_SIGNATURE_FORMAT, 'Finatic-Signature must be sha256=<hex>');
        }
        if (!self::anyMatch($secrets, $entries, static fn (string $s): string => hash_hmac('sha256', $rawBody, $s))) {
            throw new WebhookVerificationException(WebhookVerificationException::SIGNATURE_MISMATCH, 'webhook signature does not match');
        }
    }

    /** @param list<string> $secrets */
    private static function verifyV2(string $rawBody, ?string $timestamp, ?string $v2, array $secrets, ?int $toleranceSeconds, ?\DateTimeInterface $now): void
    {
        if ($timestamp === null || $v2 === null || preg_match('/^[0-9]{1,12}$/', $timestamp) !== 1) {
            throw new WebhookVerificationException(
                WebhookVerificationException::INVALID_SIGNATURE_FORMAT,
                'Finatic-Signature-Timestamp and Finatic-Signature-V2 must both be present; the timestamp is Unix seconds'
            );
        }
        $entries = self::entries($v2, 'v2=');
        if ($entries === null) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_SIGNATURE_FORMAT, 'Finatic-Signature-V2 must be v2=<hex>');
        }
        $signed = $timestamp . '.' . $rawBody;
        if (!self::anyMatch($secrets, $entries, static fn (string $s): string => hash_hmac('sha256', $signed, $s))) {
            throw new WebhookVerificationException(WebhookVerificationException::SIGNATURE_MISMATCH, 'webhook signature does not match');
        }
        if ($toleranceSeconds !== null && $toleranceSeconds > 0) {
            $nowTs = (float) ($now ?? new \DateTimeImmutable())->format('U.u');
            $skew = abs($nowTs - (float) $timestamp);
            if ($skew > $toleranceSeconds) {
                throw new WebhookVerificationException(
                    WebhookVerificationException::TIMESTAMP_OUTSIDE_TOLERANCE,
                    sprintf('webhook send time is %.0fs from now (tolerance %ds)', $skew, $toleranceSeconds)
                );
            }
        }
    }

    /**
     * @param string|list<string> $secret
     * @return list<string>
     */
    private static function secrets(string|array $secret): array
    {
        return array_values(array_filter(is_array($secret) ? $secret : [$secret], static fn ($s): bool => is_string($s) && $s !== ''));
    }

    /** @return list<string>|null lower-case hex of every entry, or null if any entry is malformed */
    private static function entries(string $header, string $prefix): ?array
    {
        $out = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (!str_starts_with($part, $prefix) || preg_match('/^[0-9a-fA-F]{64}$/', substr($part, strlen($prefix))) !== 1) {
                return null;
            }
            $out[] = strtolower(substr($part, strlen($prefix)));
        }
        return $out;
    }

    /**
     * Compares every secret against every entry (no early exit).
     *
     * @param list<string> $secrets
     * @param list<string> $entries
     * @param callable(string):string $mac
     */
    private static function anyMatch(array $secrets, array $entries, callable $mac): bool
    {
        $matched = false;
        foreach ($secrets as $secret) {
            $expected = $mac($secret);
            foreach ($entries as $hex) {
                if (hash_equals($expected, $hex)) {
                    $matched = true;
                }
            }
        }
        return $matched;
    }

    /** @param array<string,mixed> $event */
    private static function validated(array $event, string $rawBody, ?\DateTimeImmutable $createdAt): WebhookEvent
    {
        $invalid = static fn (string $why) => new WebhookVerificationException(
            WebhookVerificationException::INVALID_PAYLOAD,
            "signature is valid but the body does not match FDXWebhookPayload: $why"
        );
        foreach (['companyAccountId', 'environment', 'eventId', 'eventType'] as $field) {
            if (!is_string($event[$field] ?? null)) {
                throw $invalid("$field must be a string");
            }
        }
        if ($createdAt === null) {
            throw $invalid('createdAt must be an ISO-8601 date-time');
        }
        $resource = $event['resource'] ?? null;
        if (!is_array($resource) || !is_string($resource['resourceId'] ?? null) || !is_string($resource['resourceType'] ?? null)) {
            throw $invalid('resource needs resourceId and resourceType');
        }
        $data = $event['data'] ?? null;
        if ($data !== null && !is_array($data)) {
            throw $invalid('data must be an object');
        }
        $optional = static fn (string $k): ?string => is_string($event[$k] ?? null) ? $event[$k] : null;
        return new WebhookEvent(
            $event['eventId'],
            $event['eventType'],
            $createdAt,
            $event['environment'],
            $event['companyAccountId'],
            $optional('accountId'),
            $optional('grantId'),
            $resource,
            $data,
            $optional('schemaVersion'),
            $event,
            $rawBody,
        );
    }

    /**
     * @param array<string,mixed> $headers
     * @param list<string>        $names lower-case, in priority order
     */
    private static function header(array $headers, array $names): ?string
    {
        $lowered = [];
        foreach ($headers as $key => $value) {
            $lowered[strtolower((string) $key)] ??= $value;
        }
        foreach ($names as $name) {
            $value = $lowered[$name] ?? null;
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        return null;
    }

    private static function parseInstant(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $text = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|z|[+-]\d{2}:?\d{2})?$/', $text) !== 1) {
            return null;
        }
        try {
            $hasZone = preg_match('/(Z|z|[+-]\d{2}:?\d{2})$/', $text) === 1;
            return new \DateTimeImmutable($text, $hasZone ? null : new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
