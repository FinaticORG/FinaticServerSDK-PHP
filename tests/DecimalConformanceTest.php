<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\FinaticServer;
use Finatic\Server\Realtime\RealtimeClient;
use Finatic\Server\Webhooks;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * The shared decimal vectors (tests/conformance/decimal.json, COV15-04) through every real decode path:
 * REST rows (iterateBalances, untyped rows), the typed fill model, a verified webhook, a realtime event,
 * and the order-body writer. Money never passes through a float.
 */
final class DecimalConformanceTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/conformance/decimal.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function parseCases(): iterable
    {
        foreach (self::vectors()['parse'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function serializeCases(): iterable
    {
        foreach (self::vectors()['serialize'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @return list<array{0:list<string|int>,1:string}> path => expected text */
    private static function expectations(array $case): array
    {
        if (isset($case['fields'])) {
            return array_map(fn ($f, $e) => [[$f], $e], array_keys($case['fields']), array_values($case['fields']));
        }
        return [[$case['path'] ?? [$case['field']], $case['expect']]];
    }

    /** Decimal-value equality: scale is not part of the contract, binary floats are never used. */
    private static function assertDecimalEquals(string $expect, mixed $actual, string $where): void
    {
        // Exact text, or a plain integer (exact in PHP); never a float.
        self::assertTrue(is_string($actual) || is_int($actual), "$where must be exact text or int, got " . get_debug_type($actual));
        self::assertSame(self::canon($expect), self::canon((string) $actual), $where);
    }

    private static function canon(string $d): string
    {
        if (str_contains($d, '.')) {
            $d = rtrim(rtrim($d, '0'), '.');
        }
        return $d === '' || $d === '-' ? '0' : $d;
    }

    private static function dig(mixed $value, array $path): mixed
    {
        foreach ($path as $step) {
            $value = is_object($value) ? ($value->$step ?? null) : ($value[$step] ?? null);
        }
        return $value;
    }

    /** @return list<mixed> the rows of a one-row list call whose page carries $row */
    private static function listRows(string $row, string $call, array $args): array
    {
        $envelope = '{"success":{"data":[' . $row . '],"meta":{"has_more":false,"limit":100}},"error":null,"trace_id":"t"}';
        $handler = fn (RequestInterface $r, array $o) => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], $envelope));
        $c = new FinaticServer('key_123', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        return iterator_to_array($c->$call(...$args), false);
    }

    /**
     * REST decode through the typed models: fills carry quantity/price/commission, order legs carry
     * limitPrice/stopPrice/quantity (and the nested array case), balances carry currentBalance.
     *
     * @param array<string,mixed> $case
     */
    #[DataProvider('parseCases')]
    public function testRestModels(array $case): void
    {
        $inner = substr($case['json'], 1, -1);
        $fields = isset($case['fields']) ? array_keys($case['fields']) : [$case['field'] ?? 'legs'];
        $first = $fields[0];
        if (in_array($first, ['quantity', 'price', 'commission'], true)) {
            $row = '{"fillId":"f1","orderId":"o1","securityId":"AAPL","securityIdType":"ticker","assetType":"equity","side":"buy","executedAt":"2026-12-12T15:00:00Z",' . $inner . '}';
            $fill = self::listRows($row, 'iterateOrderFills', ['acct_1', 'o1'])[0];
            foreach (self::expectations($case) as [$path, $expect]) {
                self::assertDecimalEquals($expect, $fill->{'get' . ucfirst($path[0])}(), 'fill.' . $path[0]);
            }
        } elseif (in_array($first, ['limitPrice', 'stopPrice'], true) || $first === 'legs') {
            $leg = $first === 'legs' ? $inner : '"legs":[{"legIndex":0,"securityId":"AAPL","securityIdType":"ticker","assetType":"equity","side":"buy",' . $inner . '}]';
            $order = self::listRows('{"orderId":"o1","accountId":"a1","status":"filled",' . ($first === 'legs' ? $inner : $leg) . '}', 'iterateOrders', ['acct_1'])[0];
            $leg0 = $order->getLegs()[0];
            $getter = $first === 'legs' ? 'getQuantity' : 'get' . ucfirst($first);
            self::assertDecimalEquals($case['expect'], $leg0->$getter(), 'order leg ' . $first);
        } else {
            self::assertSame('balance', $first);
            $row = '{"balanceId":"b1","accountId":"a1",' . str_replace('"balance"', '"currentBalance"', $inner) . '}';
            $balance = self::listRows($row, 'iterateBalances', ['acct_1'])[0];
            self::assertDecimalEquals($case['expect'], $balance->getCurrentBalance(), 'balance.currentBalance');
        }
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('parseCases')]
    public function testWebhook(array $case): void
    {
        $secret = 'whsec_test';
        $body = '{"companyAccountId":"c","createdAt":"2026-12-12T15:04:05Z","environment":"live","eventId":"evt_1","eventType":"account.future.thing","resource":{"resourceId":"r","resourceType":"x"},"data":' . $case['json'] . '}';
        $event = Webhooks::verify($body, ['Finatic-Signature' => 'sha256=' . hash_hmac('sha256', $body, $secret)], $secret, null);
        foreach (self::expectations($case) as [$path, $expect]) {
            self::assertDecimalEquals($expect, self::dig($event->raw['data'], $path), 'webhook ' . implode('.', $path));
        }
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('parseCases')]
    public function testRealtimeEvent(array $case): void
    {
        $ready = (string) json_encode(['type' => 'ready', 'latestSequence' => 5, 'heartbeatSeconds' => 30]);
        $raw = '{"type":"event","subscriptionId":"s1","sequence":6,"event":' . $case['json'] . '}';
        $socket = new ConformanceSocket([$ready, $raw, 1000]);
        $client = new RealtimeClient(
            fn (): array => ['ticket' => 'tk', 'url' => 'wss://rt.test/ws'],
            ['socket_factory' => fn (string $url) => $socket, 'sleep' => fn (float $s) => null, 'random' => fn () => 0.5, 'now' => fn () => 1000.0],
        );
        $got = [];
        $client->subscribe(function (array $m) use (&$got) { $got = $m['event']; });
        $client->run();
        foreach (self::expectations($case) as [$path, $expect]) {
            self::assertDecimalEquals($expect, self::dig($got, $path), 'realtime ' . implode('.', $path));
        }
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('serializeCases')]
    public function testOrderBodyKeepsTheDecimalDigits(array $case): void
    {
        $captured = null;
        $handler = function (RequestInterface $r, array $o) use (&$captured) {
            $captured = (string) $r->getBody();
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"success":{"data":{}},"error":null,"trace_id":"t"}'));
        };
        $c = new FinaticServer('key_123', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        try {
            $c->placeOrder('acct_1', ['symbol' => 'AAPL', 'assetType' => 'equity', 'orderType' => 'limit', 'action' => 'buy', 'orderQty' => $case['value'], 'price' => $case['value']], 'idem-1');
        } catch (\Throwable) {
            // the stub answer need not decode; only the request body matters
        }
        self::assertIsString($captured);
        // Amounts go out as exact JSON number literals, not quoted text.
        self::assertStringContainsString('"price":' . $case['expect_wire_number'] . '}', $captured);
        self::assertStringContainsString('"orderQty":' . $case['expect_wire_number'] . ',', $captured);
        self::assertStringNotContainsString('finatic-dec', $captured);
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function floatCases(): iterable
    {
        foreach (self::vectors()['serialize_float'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    private function sendOrder(array $order): string
    {
        $captured = null;
        $handler = function (RequestInterface $r, array $o) use (&$captured) {
            $captured = (string) $r->getBody();
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"success":{"data":{}},"error":null,"trace_id":"t"}'));
        };
        $c = new FinaticServer('key_123', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        try {
            $c->placeOrder('acct_1', $order, 'idem-2');
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable) {
            // the stub answer need not decode; only the request body matters
        }
        self::assertIsString($captured);
        return $captured;
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('floatCases')]
    public function testNativeFloatIsSentAsItsShortestDigits(array $case): void
    {
        $d = (float) $case['double'];
        $wire = $this->sendOrder(['symbol' => 'AAPL', 'orderType' => 'limit', 'orderQty' => $d, 'price' => $d, 'legs' => [['quantity' => $d]]]);
        $want = $case['expect_wire_number'];
        self::assertStringContainsString('"price":' . $want . ',', $wire);
        self::assertStringContainsString('"orderQty":' . $want . ',', $wire);
        self::assertStringContainsString('"quantity":' . $want . '}', $wire);
    }

    public function testNonFiniteFloatsAreRejected(): void
    {
        foreach (self::vectors()['serialize_float_reject'] as $text) {
            $d = (float) $text;
            try {
                $this->sendOrder(['symbol' => 'AAPL', 'price' => $text === 'NaN' ? NAN : ($text === 'Infinity' ? INF : -INF)]);
                self::fail("$text was not rejected");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFloatOrderFieldsBecomeShortestTextNotSerializePrecision(): void
    {
        self::assertStringContainsString('"price":187.25', $this->sendOrder(['symbol' => 'AAPL', 'orderQty' => 1, 'price' => 187.25]));
        self::assertStringContainsString('"price":0.1}', $this->sendOrder(['symbol' => 'AAPL', 'price' => 0.1]));
        self::assertStringNotContainsString('0.1000000000000000055511', $this->sendOrder(['symbol' => 'AAPL', 'price' => 0.1]));
    }

    public function testDecimalFieldListIsGeneratedFromTheSharedVectors(): void
    {
        $fields = self::vectors()['fields'];
        self::assertSame($fields, \Finatic\Server\DecimalFields::NAMES);
    }

    public function testBodyContentLengthMatchesTheRewrittenBody(): void
    {
        $length = null;
        $body = null;
        $handler = function (RequestInterface $r, array $o) use (&$length, &$body) {
            $length = $r->getHeaderLine('Content-Length');
            $body = (string) $r->getBody();
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], '{"success":{"data":{}},"error":null,"trace_id":"t"}'));
        };
        $c = new FinaticServer('key_123', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        try {
            $c->placeOrder('acct_1', ['symbol' => 'AAPL', 'price' => '12345678901234567.89', 'clientOrderId' => '187.25'], 'idem-3');
        } catch (\Throwable) {
        }
        self::assertSame((string) strlen((string) $body), $length);
        self::assertStringContainsString('"price":12345678901234567.89', (string) $body);
        self::assertStringContainsString('"clientOrderId":"187.25"', (string) $body);
    }
}
