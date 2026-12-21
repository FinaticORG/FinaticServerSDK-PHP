<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/** A webhook delivery failed verification; $reason is a stable code (REASON_* constants). */
final class WebhookVerificationException extends \RuntimeException
{
    public const MISSING_SIGNATURE = 'missing_signature';
    public const INVALID_SIGNATURE_FORMAT = 'invalid_signature_format';
    public const SIGNATURE_MISMATCH = 'signature_mismatch';
    public const INVALID_PAYLOAD = 'invalid_payload';
    /** Kept for compatibility; no longer raised (freshness uses the signed send time). */
    public const MISSING_TIMESTAMP = 'missing_timestamp';
    public const TIMESTAMP_OUTSIDE_TOLERANCE = 'timestamp_outside_tolerance';

    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct('finatic webhook: ' . $reason . ($message !== '' ? ': ' . $message : ''));
    }
}
