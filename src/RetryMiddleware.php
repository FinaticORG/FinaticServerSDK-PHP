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
 * Install it innermost so it sees raw responses:
 * `$stack->unshift(new RetryMiddleware(3), 'finatic_retry')`.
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

    /** Seconds a Retry-After value asks for (delta-seconds or HTTP-date); null when absent/invalid. */
    public static function parseRetryAfter(string $value, ?float $now = null): ?float
    {
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (is_numeric($text)) {
            return max(0.0, (float) $text);
        }
        $when = strtotime($text);
        if ($when === false) {
            return null;
        }
        return max(0.0, $when - ($now ?? microtime(true)));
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
                $delay = null;
                if ($retryable && $attempt < $this->maxRetries && in_array($response->getStatusCode(), self::RETRYABLE_STATUSES, true)) {
                    $wait = self::parseRetryAfter($response->getHeaderLine('Retry-After'), ($this->now)());
                    if ($wait === null) {
                        $delay = self::backoffDelay($attempt, ($this->random)());
                    } elseif ($wait <= self::MAX_RETRY_AFTER_SECONDS) {
                        $delay = $wait;
                    }
                }
                if ($delay === null) {
                    return $response;
                }
                ($this->sleep)($delay);
                return $this->attempt($handler, $request, $options, $attempt + 1, $retryable);
            },
            function ($reason) use ($handler, $request, $options, $attempt, $retryable) {
                // No response at all: connection refused/reset, DNS, timeout.
                $network = $reason instanceof ConnectException
                    || ($reason instanceof RequestException && !$reason->hasResponse());
                if ($retryable && $attempt < $this->maxRetries && $network) {
                    ($this->sleep)(self::backoffDelay($attempt, ($this->random)()));
                    return $this->attempt($handler, $request, $options, $attempt + 1, $retryable);
                }
                return Create::rejectionFor($reason);
            },
        );
    }
}
