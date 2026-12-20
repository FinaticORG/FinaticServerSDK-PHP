<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\RetryMiddleware;
use Finatic\Server\Version;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class RetryMiddlewareTest extends TestCase
{
    /** @var list<float> */
    private array $slept = [];
    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @param list<mixed> $queue */
    private function client(array $queue, int $maxRetries = 3): Client
    {
        $mock = new MockHandler($queue);
        $record = function (RequestInterface $r, array $o) use ($mock) {
            $this->sent[] = $r;
            return $mock($r, $o);
        };
        $stack = HandlerStack::create($record);
        $stack->unshift(new RetryMiddleware($maxRetries, fn (float $s) => $this->slept[] = $s, fn () => 0.5, fn () => 1_000_000.0), 'finatic_retry');
        return new Client(['handler' => $stack, 'http_errors' => false]);
    }

    public function testRetriesGetOnRetryableStatuses(): void
    {
        foreach ([429, 502, 503, 504] as $status) {
            $this->slept = $this->sent = [];
            $resp = $this->client([new Response($status), new Response($status), new Response(200)])->get('https://x/');
            self::assertSame(200, $resp->getStatusCode());
            self::assertCount(3, $this->sent);
            self::assertSame([0.25, 0.5], $this->slept, "full jitter for $status");
            self::assertSame(Version::HEADER_VALUE, $this->sent[0]->getHeaderLine('X-Finatic-SDK'));
        }
    }

    public function testDoesNotRetryOtherStatuses(): void
    {
        self::assertSame(500, $this->client([new Response(500), new Response(200)])->get('https://x/')->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function testWritesRetriedOnlyWithIdempotencyKey(): void
    {
        $resp = $this->client([new Response(503), new Response(200)])->post('https://x/', ['body' => '{"a":1}']);
        self::assertSame(503, $resp->getStatusCode());
        self::assertCount(1, $this->sent);

        $this->sent = [];
        $resp = $this->client([new Response(503), new Response(200)])->post('https://x/', ['body' => '{"a":1}', 'headers' => ['Idempotency-Key' => 'k1']]);
        self::assertSame(200, $resp->getStatusCode());
        self::assertCount(2, $this->sent);
        self::assertSame('{"a":1}', (string) $this->sent[1]->getBody());

        $this->sent = [];
        $this->client([new Response(503), new Response(200)])->delete('https://x/', ['headers' => ['Idempotency-Key' => '  ']]);
        self::assertCount(1, $this->sent);
    }

    public function testHonorsRetryAfter(): void
    {
        $this->client([new Response(429, ['Retry-After' => '2']), new Response(200)])->get('https://x/');
        self::assertSame([2.0], $this->slept);
        $this->sent = [];
        $resp = $this->client([new Response(429, ['Retry-After' => '61']), new Response(200)])->get('https://x/');
        self::assertSame(429, $resp->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function testRetriesWhenHttpErrorsAlreadyThrew(): void
    {
        // Default Guzzle (http_errors on) rejects 5xx before callers see them; the retry must still apply.
        $mock = new MockHandler([new Response(503), new Response(429, ['Retry-After' => '1']), new Response(200)]);
        $stack = HandlerStack::create(function (RequestInterface $r, array $o) use ($mock) {
            $this->sent[] = $r;
            return $mock($r, $o);
        });
        $stack->push(new RetryMiddleware(3, fn (float $s) => $this->slept[] = $s, fn () => 0.5, fn () => 1_000_000.0), 'finatic_retry');
        self::assertSame(200, (new Client(['handler' => $stack]))->get('https://x/')->getStatusCode());
        self::assertSame([0.25, 1.0], $this->slept);

        $this->sent = $this->slept = [];
        $stack = HandlerStack::create(new MockHandler([new Response(503), new Response(503)]));
        $stack->push(new RetryMiddleware(1, fn (float $s) => $this->slept[] = $s, fn () => 0.5), 'finatic_retry');
        try {
            (new Client(['handler' => $stack]))->get('https://x/');
            self::fail('expected the final 503');
        } catch (RequestException $e) {
            self::assertSame(503, $e->getResponse()->getStatusCode());
        }
        self::assertCount(1, $this->slept);
    }

    public function testParseRetryAfter(): void
    {
        $now = 1_800_000_000.0;
        self::assertEqualsWithDelta(5.0, RetryMiddleware::parseRetryAfter(gmdate('D, d M Y H:i:s', (int) $now + 5) . ' GMT', $now), 0.001);
        self::assertNull(RetryMiddleware::parseRetryAfter('soon'));
        self::assertNull(RetryMiddleware::parseRetryAfter(''));
        foreach (['-3', '+1 hour', 'now', 'tomorrow', 'NAN', 'INF', '1e30', '0x10', '1.', 'Wed, 21 Oct 2015 07:28:00 PST', 'Thu, 21 Oct 2015 07:28:00 GMT'] as $hostile) {
            self::assertNull(RetryMiddleware::parseRetryAfter($hostile), $hostile);
        }
        self::assertSame(2.5, RetryMiddleware::parseRetryAfter('2.5'));
    }

    public function testMaxRetriesAndDisable(): void
    {
        $resp = $this->client(array_fill(0, 5, new Response(503)))->get('https://x/');
        self::assertSame(503, $resp->getStatusCode());
        self::assertCount(4, $this->sent);
        $this->sent = [];
        $this->client([new Response(503), new Response(200)], 0)->get('https://x/');
        self::assertCount(1, $this->sent);
    }

    public function testRetriesConnectionErrors(): void
    {
        $req = new Request('GET', 'https://x/');
        $resp = $this->client([new ConnectException('refused', $req), new ConnectException('refused', $req), new Response(200)])->get('https://x/');
        self::assertSame(200, $resp->getStatusCode());
        self::assertCount(2, $this->slept);

        $this->slept = [];
        $resp = $this->client([new RequestException('connection reset', $req), new Response(200)])->get('https://x/');
        self::assertSame(200, $resp->getStatusCode());
        self::assertCount(1, $this->slept, 'a transport error without a response is retried');
    }

    public function testNetworkErrorOnUnkeyedWriteIsNotRetried(): void
    {
        $req = new Request('POST', 'https://x/');
        try {
            $this->client([new ConnectException('refused', $req), new Response(200)])->post('https://x/', ['body' => 'x']);
            self::fail('expected the connection error');
        } catch (ConnectException) {
        }
        self::assertCount(1, $this->sent);
        self::assertSame([], $this->slept);
    }

    public function testConnectionErrorWithRetriesDisabled(): void
    {
        $req = new Request('GET', 'https://x/');
        $this->expectException(ConnectException::class);
        $this->client([new ConnectException('refused', $req)], 0)->get('https://x/');
    }

    public function testBackoffCapAndRetryableRequest(): void
    {
        self::assertLessThanOrEqual(RetryMiddleware::MAX_BACKOFF_SECONDS, RetryMiddleware::backoffDelay(20, 0.9999));
        self::assertTrue(RetryMiddleware::isRetryableRequest(new Request('HEAD', 'https://x/')));
        self::assertFalse(RetryMiddleware::isRetryableRequest(new Request('TRACE', 'https://x/')));
    }
}
