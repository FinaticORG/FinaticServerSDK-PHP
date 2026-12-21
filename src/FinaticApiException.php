<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/** An API error envelope ({"error": {...}}) or an HTTP failure from a helper call. */
class FinaticApiException extends \RuntimeException
{
    /** Categories the API uses. */
    public const CATEGORIES = ['AUTHENTICATION', 'AUTHORIZATION', 'VALIDATION', 'RATE_LIMITED', 'REAUTH_REQUIRED', 'PROVIDER_ERROR', 'CONFLICT', 'NOT_FOUND', 'INTERNAL'];

    /** True for the statuses the transport retries (429, 502, 503, 504): trying again later may succeed. */
    public readonly bool $retryable;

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
        /** Normalized error category (one of CATEGORIES); see errorCode for the API's own code. */
        public readonly ?string $category = null,
        /** Seconds the server asked to wait (Retry-After), when present. */
        public readonly ?float $retryAfter = null,
    ) {
        $this->retryable = in_array($statusCode, RetryMiddleware::RETRYABLE_STATUSES, true);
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
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        $code = is_string($error['code'] ?? null) && $error['code'] !== '' ? $error['code'] : null;
        $category = self::categoryOf($error, $code, $message, $status);
        return new self(
            $message,
            $status,
            $code ?? $category,
            self::firstString($traceId, $error['trace_id'] ?? null),
            $error,
            null,
            self::fieldOf($error),
            $category,
            $retryAfter,
        );
    }

    public static function fromApiException(ApiException $e): self
    {
        $body = $e->getResponseBody();
        $decoded = is_string($body) ? json_decode($body, true) : (is_object($body) ? json_decode((string) json_encode($body), true) : null);
        $retryAfter = null;
        $headerTrace = null;
        $headerRequest = null;
        foreach ($e->getResponseHeaders() ?? [] as $name => $value) {
            $text = is_array($value) ? (string) ($value[0] ?? '') : (string) $value;
            switch (strtolower((string) $name)) {
                case 'retry-after':
                    $retryAfter = RetryMiddleware::parseRetryAfter($text);
                    break;
                case 'x-trace-id':
                    $headerTrace = $text;
                    break;
                case 'x-request-id':
                    $headerRequest = $text;
                    break;
            }
        }
        $trace = self::firstString(is_array($decoded) ? ($decoded['trace_id'] ?? null) : null, $headerTrace, $headerRequest);
        $status = $e->getCode();
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            return self::fromEnvelope($decoded['error'], $trace, $status, $retryAfter);
        }
        // Not an envelope: FastAPI-style validation body, other JSON, plain text or no body.
        $message = is_array($decoded) && is_string($decoded['message'] ?? null) && $decoded['message'] !== '' ? $decoded['message'] : $e->getMessage();
        $category = self::categoryOf([], null, $message, $status);
        $field = is_array($decoded) ? self::fieldOf([], $decoded['detail'] ?? null) : null;
        return new self($message, $status, $category, $trace, ['body' => $body], $e, $field, $category, $retryAfter);
    }

    private static function firstString(mixed ...$values): ?string
    {
        foreach ($values as $v) {
            if (is_string($v) && $v !== '') {
                return $v;
            }
        }
        return null;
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
        foreach (is_array($error['fields'] ?? null) ? $error['fields'] : [] as $item) {
            if (is_array($item) && is_string($item['path'] ?? null) && $item['path'] !== '') {
                $candidates[] = $item['path'];
                break;
            }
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

    /**
     * The category the API sent when it is a known one, else the code when it is, else a legacy code,
     * else reauth/provider hints in the message, else the HTTP status, else INTERNAL.
     *
     * @param array<string,mixed> $error
     */
    private static function categoryOf(array $error, ?string $code, string $message, int $status): string
    {
        foreach ([$error['category'] ?? null, $code] as $c) {
            if (is_string($c) && in_array($c, self::CATEGORIES, true)) {
                return $c;
            }
        }
        $legacy = [
            'AUTH_ERROR' => 'AUTHENTICATION',
            'ACCESS_DENIED' => 'AUTHORIZATION',
            'VALIDATION_ERROR' => 'VALIDATION',
            'SESSION_NOT_FOUND' => 'NOT_FOUND',
            'ACCOUNT_NOT_FOUND' => 'NOT_FOUND',
        ];
        if ($code !== null && isset($legacy[$code])) {
            return $legacy[$code];
        }
        $lower = strtolower($message);
        if (str_contains($lower, 'reauth') || str_contains($lower, 're-authoriz')) {
            return 'REAUTH_REQUIRED';
        }
        if (str_contains($lower, 'provider') || str_contains($lower, 'broker')) {
            return 'PROVIDER_ERROR';
        }
        return match ($status) {
            401 => 'AUTHENTICATION',
            403 => 'AUTHORIZATION',
            404 => 'NOT_FOUND',
            409 => 'CONFLICT',
            422 => 'VALIDATION',
            429 => 'RATE_LIMITED',
            default => 'INTERNAL',
        };
    }
}
