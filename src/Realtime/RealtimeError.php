<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server\Realtime;

/** Failure reported by the realtime client (fatal close, server error frame, handler exception). */
final class RealtimeError extends \RuntimeException
{
    public function __construct(
        string $message,
        /** Server error code, close code, HTTP status of a failed ticket request, or 'handler_error'. */
        public readonly string|int|null $errorCode = null,
        public readonly ?string $subscriptionId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
