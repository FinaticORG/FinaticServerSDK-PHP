<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

use Finatic\Server\Model\FDXSyncSummaryData;

/**
 * Verify Finatic webhook deliveries.
 *
 * Finatic signs each delivery with HMAC-SHA256 over the exact raw request body,
 * keyed with the endpoint signing secret (its UTF-8 bytes, used as-is), and
 * sends `Finatic-Signature: sha256=<hex>` (mirrored as X-Finatic-Signature).
 * The Finatic-Timestamp header is not signed, so the replay window is measured
 * from the signed body's createdAt. Deliveries are at-least-once: deduplicate
 * on eventId.
 */
final class Webhooks
{
    public const DEFAULT_TOLERANCE_SECONDS = 300;
    public const SIGNATURE_HEADERS = ['finatic-signature', 'x-finatic-signature'];
    public const GROUPED_SYNC_EVENT_RESOURCES = [
        'account.orders.updated' => 'orders',
        'account.transactions.updated' => 'transactions',
    ];

    /** Constant-time check of "sha256=<hex>" against HMAC-SHA256(secret, rawBody). No replay window. */
    public static function verifySignature(string $rawBody, ?string $signatureHeader, string $secret): bool
    {
        $sig = trim((string) $signatureHeader);
        if ($secret === '' || !str_starts_with($sig, 'sha256=') || preg_match('/^[0-9a-fA-F]{64}$/', substr($sig, 7)) !== 1) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $secret), strtolower(substr($sig, 7)));
    }

    /**
     * Verify a delivery and return the decoded event.
     *
     * @param string $rawBody the request body exactly as received (e.g. file_get_contents('php://input'))
     * @param array<string,string|list<string>> $headers request headers; names are case-insensitive,
     *        values may be strings or PSR-7 style lists ($request->getHeaders())
     * @param int|null $toleranceSeconds replay window; null or a value <= 0 skips it (manual redelivery)
     *
     * @throws WebhookVerificationException
     */
    public static function verify(string $rawBody, array $headers, string $secret, ?int $toleranceSeconds = self::DEFAULT_TOLERANCE_SECONDS, ?\DateTimeInterface $now = null): WebhookEvent
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('verify() needs the endpoint signing secret');
        }
        $signature = self::header($headers, self::SIGNATURE_HEADERS);
        if ($signature === null) {
            throw new WebhookVerificationException(WebhookVerificationException::MISSING_SIGNATURE, 'Finatic-Signature header is missing');
        }
        if (!str_starts_with($signature, 'sha256=') || preg_match('/^[0-9a-fA-F]{64}$/', substr($signature, 7)) !== 1) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_SIGNATURE_FORMAT, 'Finatic-Signature must be sha256=<hex>');
        }
        if (!self::verifySignature($rawBody, $signature, $secret)) {
            throw new WebhookVerificationException(WebhookVerificationException::SIGNATURE_MISMATCH, 'webhook signature does not match');
        }

        try {
            $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'webhook body is not valid JSON');
        }
        if (!is_array($event) || array_is_list($event) && $event !== []) {
            throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'webhook body must be a JSON object');
        }

        $createdAt = self::parseInstant($event['createdAt'] ?? null);
        if ($toleranceSeconds !== null && $toleranceSeconds > 0) {
            if ($createdAt === null) {
                throw new WebhookVerificationException(WebhookVerificationException::MISSING_TIMESTAMP, 'webhook body has no valid createdAt');
            }
            $nowTs = (float) ($now ?? new \DateTimeImmutable())->format('U.u');
            $skew = abs($nowTs - (float) $createdAt->format('U.u'));
            if ($skew > $toleranceSeconds) {
                throw new WebhookVerificationException(
                    WebhookVerificationException::TIMESTAMP_OUTSIDE_TOLERANCE,
                    sprintf('webhook createdAt is %.0fs from now (tolerance %ds)', $skew, $toleranceSeconds)
                );
            }
        }
        return self::validated($event, $rawBody, $createdAt);
    }

    /**
     * Typed sync summary of a grouped-sync event (decoded body). Checks the event
     * type, resource scope and count variant; does not authenticate.
     *
     * @param array<string,mixed> $event
     */
    public static function decodeGroupedSync(array $event): FDXSyncSummaryData
    {
        $type = (string) ($event['eventType'] ?? '');
        $expected = self::GROUPED_SYNC_EVENT_RESOURCES[$type] ?? null;
        if ($expected === null) {
            throw new \InvalidArgumentException("'$type' is not a grouped-sync event");
        }
        $resource = is_array($event['resource'] ?? null) ? $event['resource'] : [];
        if (($resource['resourceType'] ?? null) !== $expected) {
            throw new \InvalidArgumentException('grouped event resourceType does not match eventType');
        }
        if (empty($resource['accountId']) || empty($resource['grantId'])) {
            throw new \InvalidArgumentException('grouped event resource requires accountId and grantId');
        }
        $data = $event['data'] ?? null;
        if (!is_array($data)) {
            throw new \InvalidArgumentException('grouped-sync event has no data object');
        }
        foreach (['batchId', 'changeCounts', 'completedAt', 'origin', 'result'] as $field) {
            if (!array_key_exists($field, $data)) {
                throw new \InvalidArgumentException("grouped-sync data is missing $field");
            }
        }
        $hasFills = is_array($data['changeCounts']) && array_key_exists('fillsCreated', $data['changeCounts']);
        if ($type === 'account.orders.updated' && !$hasFills) {
            throw new \InvalidArgumentException('account.orders.updated requires changeCounts.fillsCreated');
        }
        if ($type === 'account.transactions.updated' && $hasFills) {
            throw new \InvalidArgumentException('account.transactions.updated must not include changeCounts.fillsCreated');
        }
        try {
            $summary = ObjectSerializer::deserialize(
                json_decode((string) json_encode($data), false),
                '\\' . FDXSyncSummaryData::class
            );
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('invalid grouped-sync data: ' . $e->getMessage(), 0, $e);
        }
        if (!$summary instanceof FDXSyncSummaryData) {
            throw new \InvalidArgumentException('invalid grouped-sync data');
        }
        return $summary;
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
        $summary = null;
        if (isset(self::GROUPED_SYNC_EVENT_RESOURCES[$event['eventType']])) {
            try {
                $summary = self::decodeGroupedSync($event);
            } catch (\InvalidArgumentException $e) {
                throw new WebhookVerificationException(WebhookVerificationException::INVALID_PAYLOAD, 'invalid grouped-sync event: ' . $e->getMessage());
            }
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
            $summary,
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
