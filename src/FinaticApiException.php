<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/** An API error envelope ({"error": {...}}) or an HTTP failure from a helper call. */
class FinaticApiException extends \RuntimeException
{
    /** @param array<string,mixed> $details */
    public function __construct(
        string $message,
        public readonly int $statusCode = 0,
        public readonly ?string $errorCode = null,
        public readonly ?string $traceId = null,
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        $text = 'finatic: ' . ($errorCode !== null && $errorCode !== '' ? "$errorCode: " : '') . ($message !== '' ? $message : 'request failed');
        if ($statusCode !== 0) {
            $text .= " (HTTP $statusCode)";
        }
        parent::__construct($text, $statusCode, $previous);
    }

    /** @param array<string,mixed>|null $error */
    public static function fromEnvelope(?array $error, ?string $traceId, int $status = 0): self
    {
        $error ??= [];
        return new self(
            is_string($error['message'] ?? null) ? $error['message'] : '',
            $status,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            $traceId,
            $error,
        );
    }

    public static function fromApiException(ApiException $e): self
    {
        $body = $e->getResponseBody();
        $decoded = is_string($body) ? json_decode($body, true) : null;
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $error = $decoded['error'];
            return new self(
                is_string($error['message'] ?? null) ? $error['message'] : '',
                $e->getCode(),
                is_string($error['code'] ?? null) ? $error['code'] : null,
                is_string($decoded['trace_id'] ?? null) ? $decoded['trace_id'] : null,
                $error,
                $e,
            );
        }
        return new self($e->getMessage(), $e->getCode(), null, null, ['body' => $body], $e);
    }
}
