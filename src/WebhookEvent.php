<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

use Finatic\Server\Model\FDXSyncSummaryData;

/**
 * A verified webhook delivery. Core fields are validated against the
 * FDXWebhookPayload contract; an eventType newer than this SDK is accepted
 * (isKnownEventType() is then false). Unknown JSON keys stay in $raw.
 */
final class WebhookEvent
{
    /**
     * @param array<string,mixed>      $resource
     * @param array<string,mixed>|null $data
     * @param array<string,mixed>      $raw the full decoded body
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventType,
        public readonly \DateTimeImmutable $createdAt,
        public readonly string $environment,
        public readonly string $companyAccountId,
        public readonly ?string $accountId,
        public readonly ?string $grantId,
        public readonly array $resource,
        public readonly ?array $data,
        public readonly ?string $schemaVersion,
        public readonly array $raw,
        public readonly string $rawBody,
        /** Decoded data of grouped-sync events (account.orders.updated / account.transactions.updated). */
        public readonly ?FDXSyncSummaryData $syncSummary = null,
    ) {
    }

    public function isKnownEventType(): bool
    {
        return in_array($this->eventType, WebhookEventTypes::KNOWN, true);
    }
}
