<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle middleware: adds X-Finatic-SDK to every request and retries
 * idempotent requests (GET/HEAD/OPTIONS, or writes carrying an
 * Idempotency-Key) on 429/502/503/504 and network errors or timeouts (no
 * response), with full-jitter
 * exponential backoff (0.5 s base, 8 s cap). Retry-After is honored up to
 * 60 s; a longer Retry-After returns the response as is. Writes without an
 * Idempotency-Key are never retried.
 *
 * Works with or without Guzzle's http_errors (it also retries when an HTTP
 * status was already turned into an exception):
 * `$stack->push(new RetryMiddleware(3), 'finatic_retry')`.
 */
final class RetryMiddleware
{
    public const DEFAULT_MAX_RETRIES = 3;
    public const BASE_DELAY_SECONDS = 0.5;
    public const MAX_BACKOFF_SECONDS = 8.0;
    public const MAX_RETRY_AFTER_SECONDS = 60.0;
    public const RETRYABLE_STATUSES = [429, 502, 503, 504];

    /** @var callable(float):void */
    private $sleep;
    /** @var callable():float */
    private $random;
    /** @var callable():float */
    private $now;

    /**
     * @param callable(float):void|null $sleep  seconds; injected for tests
     * @param callable():float|null     $random [0, 1); injected for tests
     * @param callable():float|null     $now    unix seconds; injected for tests
     */
    public function __construct(
        private readonly int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?callable $sleep = null,
        ?callable $random = null,
        ?callable $now = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /** True when the request may be sent again without risking a duplicate effect. */
    public static function isRetryableRequest(RequestInterface $request): bool
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return trim($request->getHeaderLine('Idempotency-Key')) !== '';
        }
        return false;
    }

    /**
     * Seconds a Retry-After value asks for: delta-seconds (digits, optionally with a fraction) or an
     * IMF-fixdate HTTP-date ("Wed, 21 Oct 2015 07:28:00 GMT"). Anything else (signs, exponents, NaN,
     * relative strtotime() phrases such as "+1 hour") is null, so the caller falls back to backoff.
     */
    public static function parseRetryAfter(string $value, ?float $now = null): ?float
    {
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d+)?$/', $text) === 1) {
            $seconds = (float) $text;
            return is_finite($seconds) ? $seconds : null;
        }
        $when = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $text, new \DateTimeZone('UTC'));
        if ($when === false || $when->format('D, d M Y H:i:s \G\M\T') !== $text) {
            return null;
        }
        return max(0.0, $when->getTimestamp() - ($now ?? microtime(true)));
    }

    /** Full-jitter backoff for retry number $attempt (0-based), in seconds. */
    public static function backoffDelay(int $attempt, float $random): float
    {
        $ceiling = min(self::MAX_BACKOFF_SECONDS, self::BASE_DELAY_SECONDS * (2 ** min($attempt, 10)));
        return $random * $ceiling;
    }

    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $request = $request->withHeader(Version::HEADER_NAME, Version::HEADER_VALUE);
            $retryable = $this->maxRetries > 0 && self::isRetryableRequest($request)
                && ($request->getBody()->getSize() === 0 || $request->getBody()->isSeekable());
            return $this->attempt($handler, $request, $options, 0, $retryable);
        };
    }

    private function attempt(callable $handler, RequestInterface $request, array $options, int $attempt, bool $retryable): PromiseInterface
    {
        if ($attempt > 0 && $request->getBody()->isSeekable()) {
            $request->getBody()->rewind();
        }
        return $handler($request, $options)->then(
            function (ResponseInterface $response) use ($handler, $request, $options, $attempt, $retryable) {
                $delay = $retryable ? $this->delayForResponse($response, $attempt) : null;
                if ($delay === null) {
                    return $response;
                }
                ($this->sleep)($delay);
                return $this->attempt($handler, $request, $options, $attempt + 1, $retryable);
            },
            function ($reason) use ($handler, $request, $options, $attempt, $retryable) {
                $delay = null;
                if ($retryable && $reason instanceof RequestException) {
                    if ($reason->hasResponse()) {
                        // http_errors turned the HTTP status into an exception before it reached us.
                        $delay = $this->delayForResponse($reason->getResponse(), $attempt);
                    } elseif ($attempt < $this->maxRetries) {
                        // No response at all: connection reset, DNS, timeout.
                        $delay = self::backoffDelay($attempt, ($this->random)());
                    }
                } elseif ($retryable && $attempt < $this->maxRetries && $reason instanceof ConnectException) {
                    $delay = self::backoffDelay($attempt, ($this->random)());
                }
                if ($delay === null) {
                    return Create::rejectionFor($reason);
                }
                ($this->sleep)($delay);
                return $this->attempt($handler, $request, $options, $attempt + 1, $retryable);
            },
        );
    }

    /** Seconds to wait before retrying this response, or null when it must be returned as is. */
    private function delayForResponse(?ResponseInterface $response, int $attempt): ?float
    {
        if ($response === null || $attempt >= $this->maxRetries || !in_array($response->getStatusCode(), self::RETRYABLE_STATUSES, true)) {
            return null;
        }
        $wait = self::parseRetryAfter($response->getHeaderLine('Retry-After'), ($this->now)());
        if ($wait === null) {
            return self::backoffDelay($attempt, ($this->random)());
        }
        return $wait <= self::MAX_RETRY_AFTER_SECONDS ? $wait : null;
    }
}
