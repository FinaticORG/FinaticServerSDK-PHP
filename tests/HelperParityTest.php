<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\FinaticServer;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class HelperParityTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $seen = [];

    /** @param list<Response> $responses */
    private function server(array $responses, string $key = 'key_1', array $options = []): FinaticServer
    {
        $handler = function (RequestInterface $r) use (&$responses) {
            $this->seen[] = $r;
            return Create::promiseFor(array_shift($responses) ?? new Response(500));
        };
        return new FinaticServer($key, $options + ['base_url' => 'https://api.test', 'handler' => $handler]);
    }

    private static function ok(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'success' => ['data' => ['accepted' => true, 'action' => 'CANCEL', 'message' => 'ok'], 'meta' => null], 'error' => null, 'trace_id' => 't',
        ]));
    }

    public function testEnvironmentDetection(): void
    {
        putenv('FINATIC_API_ENVIRONMENT');
        self::assertSame('sandbox', $this->server([], 'fntc_sandbox_abc')->environment());
        self::assertSame('live', $this->server([], 'fntc_live_abc')->environment());
        self::assertSame('live', $this->server([], 'fntc_sandbox_abc', ['environment' => 'live'])->environment());
        self::assertSame('sandbox', $this->server([], 'plain', ['environment' => 'sandbox'])->environment());
    }

    public function testCancelOrderSendsKeyAndRetriesOn503(): void
    {
        $c = $this->server([new Response(503, ['Retry-After' => '0']), self::ok()]);
        $c->setSession('sess_1');
        $result = $c->cancelOrder('acct_1', 'ord_1', 'idem-cancel');
        self::assertTrue($result->getSuccess()->getData()->getAccepted());
        self::assertCount(2, $this->seen, 'a keyed write is retried');
        foreach ($this->seen as $r) {
            self::assertSame('DELETE', $r->getMethod());
            self::assertSame('idem-cancel', $r->getHeaderLine('Idempotency-Key'));
        }
    }

    public function testRetryAfterBeyondCapSurfacesOnTheError(): void
    {
        $c = $this->server([new Response(429, ['Retry-After' => '120'], '{"error":{"code":"rate_limited","message":"slow","type":"rate_limit"},"trace_id":"t9"}')]);
        try {
            $c->accounts()->listAccounts();
            self::fail('expected ApiException');
        } catch (\Finatic\Server\ApiException $e) {
            $err = \Finatic\Server\FinaticApiException::fromApiException($e);
            self::assertSame(429, $err->statusCode);
            self::assertSame(120.0, $err->retryAfter);
            self::assertSame('RATE_LIMITED', $err->category);
            self::assertTrue($err->retryable);
            self::assertSame('t9', $err->traceId);
        }
        self::assertCount(1, $this->seen);
    }

    public function testEmptyIdempotencyKeyRejectedLocally(): void
    {
        $c = $this->server([]);
        foreach ([
            fn () => $c->cancelOrder('a', 'o', ''),
            fn () => $c->placeOrder('a', ['symbol' => 'X'], '  '),
            fn () => $c->modifyOrder('a', 'o', ['quantity' => 1], ''),
        ] as $call) {
            try {
                $call();
                self::fail('empty key accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame([], $this->seen);
    }

    public function testNewIdempotencyKey(): void
    {
        $a = FinaticServer::newIdempotencyKey();
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a);
        self::assertNotSame($a, FinaticServer::newIdempotencyKey());
    }
}
