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
        /** The offending request field, when the API names one. */
        public readonly ?string $field = null,
        /** Error category (error.category, else error.type). */
        public readonly ?string $category = null,
        /** Seconds the server asked to wait (Retry-After), when present. */
        public readonly ?float $retryAfter = null,
    ) {
        $text = 'finatic: ' . ($errorCode !== null && $errorCode !== '' ? "$errorCode: " : '') . ($message !== '' ? $message : 'request failed');
        if ($statusCode !== 0) {
            $text .= " (HTTP $statusCode)";
        }
        parent::__construct($text, $statusCode, $previous);
    }

    /** @param array<string,mixed>|null $error */
    public static function fromEnvelope(?array $error, ?string $traceId, int $status = 0, ?float $retryAfter = null): self
    {
        $error ??= [];
        if ($status === 0 && is_int($error['status'] ?? null)) {
            $status = $error['status'];
        }
        return new self(
            is_string($error['message'] ?? null) ? $error['message'] : '',
            $status,
            is_string($error['code'] ?? null) ? $error['code'] : null,
            $traceId,
            $error,
            null,
            self::fieldOf($error),
            self::categoryOf($error),
            $retryAfter,
        );
    }

    public static function fromApiException(ApiException $e): self
    {
        $body = $e->getResponseBody();
        $decoded = is_string($body) ? json_decode($body, true) : (is_object($body) ? json_decode((string) json_encode($body), true) : null);
        $retryAfter = null;
        foreach ($e->getResponseHeaders() ?? [] as $name => $value) {
            if (strtolower((string) $name) === 'retry-after') {
                $retryAfter = RetryMiddleware::parseRetryAfter(is_array($value) ? (string) ($value[0] ?? '') : (string) $value);
            }
        }
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $error = $decoded['error'];
            return new self(
                is_string($error['message'] ?? null) ? $error['message'] : '',
                $e->getCode(),
                is_string($error['code'] ?? null) ? $error['code'] : null,
                is_string($decoded['trace_id'] ?? null) ? $decoded['trace_id'] : null,
                $error,
                $e,
                self::fieldOf($error),
                self::categoryOf($error),
                $retryAfter,
            );
        }
        // Not an envelope: FastAPI-style validation body, other JSON, plain text or no body.
        $field = is_array($decoded) ? self::fieldOf([], $decoded['detail'] ?? null) : null;
        return new self($e->getMessage(), $e->getCode(), null, null, ['body' => $body], $e, $field, null, $retryAfter);
    }

    /**
     * error.field, else error.details.field, else the first error.fields[].path,
     * else the first error.details.errors[].loc joined by ".", else the first 422 detail[].loc joined by ".".
     *
     * @param array<string,mixed> $error
     */
    private static function fieldOf(array $error, mixed $detail = null): ?string
    {
        $candidates = [$error['field'] ?? null, is_array($error['details'] ?? null) ? ($error['details']['field'] ?? null) : null];
        $fields = $error['fields'] ?? null;
        if (is_array($fields) && is_array($fields[0] ?? null)) {
            $candidates[] = $fields[0]['path'] ?? null;
        }
        $errors = is_array($error['details'] ?? null) ? ($error['details']['errors'] ?? null) : null;
        if (is_array($errors) && is_array($errors[0] ?? null) && is_array($errors[0]['loc'] ?? null)) {
            $candidates[] = implode('.', array_map('strval', $errors[0]['loc']));
        }
        $detail ??= $error['detail'] ?? null;
        if (is_array($detail) && is_array($detail[0] ?? null) && is_array($detail[0]['loc'] ?? null)) {
            $candidates[] = implode('.', array_map('strval', $detail[0]['loc']));
        }
        foreach ($candidates as $c) {
            if (is_string($c) && $c !== '') {
                return $c;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $error */
    private static function categoryOf(array $error): ?string
    {
        foreach ([$error['category'] ?? null, $error['type'] ?? null] as $c) {
            if (is_string($c) && $c !== '') {
                return $c;
            }
        }
        return null;
    }
}
