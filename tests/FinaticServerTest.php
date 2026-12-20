<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\FinaticApiException;
use Finatic\Server\FinaticServer;
use Finatic\Server\PortalUrl;
use Finatic\Server\Version;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class FinaticServerTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $seen = [];

    private static function envelope(mixed $data, mixed $meta = null): string
    {
        return (string) json_encode(['success' => ['data' => $data, 'meta' => $meta], 'error' => null, 'trace_id' => 't']);
    }

    /**
     * @param array<string,callable(RequestInterface):array{int,string}> $routes
     * @param array<string,mixed> $options
     */
    private function server(array $routes, array $options = [], string $apiKey = 'key_123'): FinaticServer
    {
        $handler = function (RequestInterface $r, array $o) use ($routes) {
            $this->seen[] = $r;
            $route = $routes[$r->getMethod() . ' ' . $r->getUri()->getPath()] ?? null;
            if ($route === null) {
                return Create::promiseFor(new Response(404, [], '{}'));
            }
            [$status, $body] = $route($r);
            return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], $body));
        };
        return new FinaticServer($apiKey, $options + ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
    }

    /** @return array<string,callable(RequestInterface):array{int,string}> */
    private static function sessionRoutes(?string $userId): array
    {
        return [
            'POST /api/v1/session/init' => fn (RequestInterface $r) => $r->getHeaderLine('x-api-key') === 'key_123'
                ? [200, self::envelope(['one_time_token' => 'ott_1', 'expires_at' => '2026-12-12T12:00:00Z'])]
                : [401, '{"error":{"message":"bad key","code":"unauthorized"},"trace_id":"t"}'],
            'POST /api/v1/session/start' => fn (RequestInterface $r) => $r->getHeaderLine('One-Time-Token') === 'ott_1'
                ? [200, self::envelope(array_filter(['session_id' => 'sess_1', 'company_id' => 'co_1', 'status' => 'active', 'expires_at' => '2026-12-12T13:00:00Z', 'user_id' => $userId]))]
                : [401, '{"error":{"message":"bad token"}}'],
            'GET /api/v1/session/portal' => fn (RequestInterface $r) => $r->getHeaderLine('x-session-id') === 'sess_1'
                ? [200, self::envelope(['portal_url' => 'https://connect.finatic.dev/portal/tok?x=1'])]
                : [401, '{"error":{"message":"no session"}}'],
        ];
    }

    public function testStartSessionAndHeaders(): void
    {
        $c = $this->server(self::sessionRoutes('user_1'), ['environment' => 'sandbox']);
        $s = $c->startSession('user_1');
        self::assertSame('sess_1', $s->sessionId);
        self::assertTrue($s->authenticated);
        self::assertSame('user_1', $s->userId);
        self::assertSame('active', $s->status);
        self::assertSame('sess_1', $c->sessionId());
        foreach ($this->seen as $r) {
            self::assertSame(Version::HEADER_VALUE, $r->getHeaderLine('X-Finatic-SDK'), (string) $r->getUri());
            self::assertSame('sandbox', $r->getHeaderLine('X-Finatic-Environment'));
        }
        self::assertSame('', $this->seen[1]->getHeaderLine('x-api-key'), 'session/start must not carry the API key');
        self::assertSame('{"user_id":"user_1"}', (string) $this->seen[1]->getBody());
    }

    public function testResolveEnvironment(): void
    {
        putenv('FINATIC_API_ENVIRONMENT');
        self::assertSame('sandbox', FinaticServer::resolveEnvironment('fntc_sandbox_abc'));
        self::assertSame('live', FinaticServer::resolveEnvironment('fntc_live_abc'));
        self::assertSame('live', FinaticServer::resolveEnvironment('key_123'));
        self::assertSame('live', FinaticServer::resolveEnvironment('fntc_sandbox_abc', 'live'));
        self::assertSame('sandbox', FinaticServer::resolveEnvironment('fntc_live_abc', 'sandbox'));
        putenv('FINATIC_API_ENVIRONMENT=sandbox');
        try {
            self::assertSame('sandbox', FinaticServer::resolveEnvironment('fntc_live_abc'));
        } finally {
            putenv('FINATIC_API_ENVIRONMENT');
        }
    }

    public function testSandboxKeySendsSandboxHeaderAndOverrideWins(): void
    {
        putenv('FINATIC_API_ENVIRONMENT');
        foreach ([[[], 'sandbox'], [['environment' => 'live'], 'live']] as [$options, $expected]) {
            $this->seen = [];
            $c = $this->server(self::sessionRoutes('user_1'), $options, 'fntc_sandbox_abc');
            try {
                $c->getToken();
            } catch (FinaticApiException) {
                // the fake API only accepts key_123; only the request headers matter here
            }
            self::assertNotEmpty($this->seen);
            foreach ($this->seen as $r) {
                self::assertSame($expected, $r->getHeaderLine('X-Finatic-Environment'));
            }
        }
    }

    public function testPortalOnlySessionIsNotAuthenticated(): void
    {
        $s = $this->server(self::sessionRoutes(null))->startSession();
        self::assertFalse($s->authenticated);
        self::assertNull($s->userId);
    }

    public function testGetTokenApiError(): void
    {
        try {
            $this->server(self::sessionRoutes(null), [], 'wrong')->getToken();
            self::fail('expected an exception');
        } catch (FinaticApiException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertSame('unauthorized', $e->errorCode);
            self::assertSame('t', $e->traceId);
            self::assertStringContainsString('bad key', $e->getMessage());
        }
    }

    public function testMaxRetriesFromEnvironment(): void
    {
        putenv('FINATIC_MAX_RETRIES=0');
        try {
            $calls = 0;
            $c = new FinaticServer('k', ['base_url' => 'https://api.test', 'handler' => function () use (&$calls) {
                $calls++;
                return Create::promiseFor(new Response(503, [], '{}'));
            }]);
            try {
                $c->getToken();
            } catch (FinaticApiException) {
            }
            self::assertSame(1, $calls);
        } finally {
            putenv('FINATIC_MAX_RETRIES');
        }
    }

    public function testGetPortalUrl(): void
    {
        $c = $this->server(self::sessionRoutes(null));
        try {
            $c->getPortalUrl();
            self::fail('portal URL before a session must fail');
        } catch (\LogicException) {
        }
        $c->startSession();
        $url = $c->getPortalUrl([
            'mode' => 'dark', 'theme' => 'default', 'brokers' => ['alpaca'], 'kind' => 'broker',
            'asset_classes' => ['equity', 'crypto'], 'asset_types' => ['equity'], 'capabilities' => ['trading'],
            'stage' => ['production', 'beta'], 'email' => 'a@b.co',
        ]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $want = ['x' => '1', 'mode' => 'dark', 'theme' => 'default', 'type' => 'broker', 'asset_classes' => 'equity,crypto',
            'functional_capabilities' => 'trading', 'stage' => 'production,beta', 'email' => 'a@b.co'];
        foreach ($want as $k => $v) {
            self::assertSame($v, $q[$k] ?? null, $k);
        }
        self::assertSame('["alpaca"]', base64_decode($q['brokers']));
        self::assertStringStartsWith('https://connect.finatic.dev/portal/tok?', $url);
    }

    public function testPortalUrlCustomThemeAndInvalid(): void
    {
        $url = PortalUrl::build('https://connect.finatic.dev/p', ['theme' => ['custom' => ['primary' => '#000']]]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        self::assertSame('custom', $q['theme']);
        self::assertSame('{"primary":"#000"}', base64_decode($q['themeObject']));
        self::assertStringContainsString('theme=dark', PortalUrl::build('https://h/p', ['theme' => ['preset' => 'dark']]));
        $this->expectException(\InvalidArgumentException::class);
        PortalUrl::build('not a url');
    }

    private static function order(string $id): array
    {
        return ['orderId' => $id, 'accountId' => 'acct_1', 'status' => 'filled'];
    }

    private static function fill(string $id): array
    {
        return ['fillId' => $id, 'orderId' => 'ord_1', 'securityId' => 'AAPL', 'securityIdType' => 'ticker', 'assetType' => 'equity',
            'side' => 'buy', 'quantity' => '1', 'price' => '10', 'executedAt' => '2026-12-12T15:00:00Z'];
    }

    public function testIterateOrdersFollowsPageToken(): void
    {
        $tokens = [];
        $c = $this->server(['GET /api/v1/accounts/acct_1/orders' => function (RequestInterface $r) use (&$tokens) {
            parse_str($r->getUri()->getQuery(), $q);
            $token = $q['pageToken'] ?? '';
            $tokens[] = $token;
            return match ($token) {
                '' => [200, self::envelope([self::order('o1'), self::order('o2')], ['has_more' => true, 'next_page_token' => 'p2'])],
                'p2' => [200, self::envelope([self::order('o3')], ['has_more' => false])],
                default => [500, '{}'],
            };
        }]);
        $c->setSession('sess_1');
        $ids = [];
        foreach ($c->iterateOrders('acct_1', 2) as $order) {
            $ids[] = $order->getOrderId();
        }
        self::assertSame(['o1', 'o2', 'o3'], $ids);
        self::assertSame(['', 'p2'], $tokens);
        self::assertSame('sess_1', $this->seen[0]->getHeaderLine('x-session-id'));
    }

    public function testIterateThrowsOnRepeatedToken(): void
    {
        $calls = 0;
        $c = $this->server(['GET /api/v1/accounts/acct_1/transactions' => function () use (&$calls) {
            $calls++;
            return [200, self::envelope([['id' => 't']], ['has_more' => true, 'next_page_token' => 'same'])];
        }]);
        $rows = 0;
        try {
            foreach ($c->iterateTransactions('acct_1') as $row) {
                $rows++;
            }
            self::fail('expected a PaginationException');
        } catch (\Finatic\Server\PaginationException) {
        }
        self::assertSame(2, $rows);
        self::assertSame(2, $calls);
    }

    public function testIterateOrderFillsFollowsOffset(): void
    {
        $offsets = [];
        $c = $this->server(['GET /api/v1/accounts/acct_1/orders/ord_1/fills' => function (RequestInterface $r) use (&$offsets) {
            parse_str($r->getUri()->getQuery(), $q);
            $offset = $q['offset'] ?? '0';
            $offsets[] = $offset;
            return $offset === '0'
                ? [200, self::envelope([self::fill('f1'), self::fill('f2')], ['has_more' => true, 'next_offset' => 2])]
                : [200, self::envelope([self::fill('f3')], ['has_more' => false])];
        }]);
        $ids = array_map(fn ($f) => $f->getFillId(), iterator_to_array($c->iterateOrderFills('acct_1', 'ord_1', 2), false));
        self::assertSame(['f1', 'f2', 'f3'], $ids);
        self::assertSame(['0', '2'], $offsets);
    }

    public function testIterateSurfacesApiErrorAndOtherResources(): void
    {
        $c = $this->server([
            'GET /api/v1/accounts/acct_1/positions' => fn () => [403, '{"error":{"message":"no grant","code":"forbidden"},"trace_id":"t"}'],
            'GET /api/v1/accounts/acct_1/balances' => fn () => [200, self::envelope([['a' => '1'], ['a' => '2']], ['has_more' => false])],
        ]);
        self::assertCount(2, iterator_to_array($c->iterateBalances('acct_1'), false));
        try {
            iterator_to_array($c->iteratePositions('acct_1'));
            self::fail('expected an exception');
        } catch (FinaticApiException $e) {
            self::assertSame('forbidden', $e->errorCode);
            self::assertSame(403, $e->statusCode);
        }
    }

    public function testOrderCommandsSendEveryOrderField(): void
    {
        $result = ['accepted' => true, 'action' => 'PLACE', 'message' => 'submitted'];
        $c = $this->server([
            'POST /api/v1/accounts/acct_1/orders' => fn () => [200, self::envelope($result)],
            'PATCH /api/v1/accounts/acct_1/orders/ord_1' => fn () => [200, self::envelope($result)],
        ]);
        $c->setSession('sess_1');
        $order = [
            'symbol' => 'AAPL', 'assetType' => 'equity', 'orderQty' => '1.5', 'action' => 'buy', 'orderType' => 'limit', 'price' => '190.25', 'timeInForce' => 'day',
            'finaticInstrumentId' => 'finatic:equity:AAPL', 'instrumentId' => 611092087,
            'acmeBrokerRoutingHint' => ['venue' => 'SMART', 'allOrNone' => true],
        ];
        $c->placeOrder('acct_1', $order, 'idem-1', 'alpaca');
        $c->modifyOrder('acct_1', 'ord_1', ['orderQty' => 2, 'price' => '191.00', 'stopPrice' => '189.50', 'acmeBrokerRoutingHint' => ['venue' => 'ARCA']], 'idem-2');

        [$place, $modify] = $this->seen;
        self::assertSame('POST', $place->getMethod());
        self::assertSame('idem-1', $place->getHeaderLine('Idempotency-Key'));
        $sent = json_decode((string) $place->getBody(), true);
        // amounts are exact JSON number literals, not quoted text
        self::assertSame(array_merge($order, ['orderQty' => 1.5, 'price' => 190.25]), $sent['order'], 'every order field, including unknown provider fields, is sent');
        self::assertStringContainsString('"orderQty":1.5,', (string) $place->getBody());
        self::assertSame('alpaca', $sent['broker']);

        self::assertSame('PATCH', $modify->getMethod());
        self::assertSame('idem-2', $modify->getHeaderLine('Idempotency-Key'));
        self::assertSame(['orderQty' => 2, 'price' => 191, 'stopPrice' => 189.5, 'acmeBrokerRoutingHint' => ['venue' => 'ARCA']], json_decode((string) $modify->getBody(), true)['order']);
        self::assertStringContainsString('"stopPrice":189.5,', (string) $modify->getBody());

        // The generated API used directly keeps the fields too.
        $body = new \Finatic\Server\Model\AccountOrderCommandRequest(['order' => ['symbol' => 'MSFT', 'providerOnly' => 'x']]);
        $this->seen = [];
        FinaticServer::call(fn () => $c->accounts()->placeOrder('acct_1', 'idem-3', $body));
        self::assertSame(['symbol' => 'MSFT', 'providerOnly' => 'x'], json_decode((string) $this->seen[0]->getBody(), true)['order']);
    }

    public function testOrderAssetTypeIsSentAsTheWireValue(): void
    {
        $result = ['accepted' => true, 'action' => 'PLACE', 'message' => 'submitted'];
        $c = $this->server(['POST /api/v1/accounts/acct_1/orders' => fn () => [200, self::envelope($result)]]);
        $c->setSession('sess_1');
        $c->placeOrder('acct_1', ['symbol' => 'AAPL', 'assetType' => 'OPTION', 'orderQty' => 1], 'idem-1');
        $c->placeOrder('acct_1', ['symbol' => 'X', 'asset_type' => ' Crypto ', 'orderQty' => 1], 'idem-2');
        $c->placeOrder('acct_1', ['symbol' => 'X', 'assetType' => 'SomethingNew', 'orderQty' => 1], 'idem-3');
        $c->placeOrder('acct_1', ['symbol' => 'FED', 'assetType' => 'EVENT_CONTRACT', 'positionEffect' => ' Open', 'orderQty' => 1], 'idem-4');
        $sent = array_map(fn ($r) => json_decode((string) $r->getBody(), true)['order'], $this->seen);
        self::assertSame('equity_option', $sent[0]['assetType']);
        self::assertSame('crypto', $sent[1]['asset_type']);
        self::assertSame('SomethingNew', $sent[2]['assetType'], 'unknown values pass through');
        self::assertSame(['event_contract', 'open'], [$sent[3]['assetType'], $sent[3]['positionEffect']]);
        self::assertNull(FinaticServer::toOrderAssetTypeWire(3));

        $this->seen = [];
        try {
            $c->placeOrder('acct_1', ['symbol' => 'FED', 'assetType' => 'event_contract', 'orderQty' => 1], 'idem-5');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('positionEffect', $e->getMessage());
        }
        self::assertSame([], $this->seen, 'no request is sent');
    }

    public function testPortalUrlErrorDoesNotEchoTheUrl(): void
    {
        try {
            \Finatic\Server\PortalUrl::build('not a url?token=secret-portal-token');
            self::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('secret-portal-token', $e->getMessage());
        }
    }

    public function testOrderCommandsRequireKeyAndPayload(): void
    {
        $c = $this->server([]);
        try {
            $c->placeOrder('acct_1', ['symbol' => 'AAPL'], ' ');
            self::fail('blank Idempotency-Key accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $c->placeOrder('acct_1', [], 'k');
    }

    public function testApiAccessorsShareConfiguration(): void
    {
        $c = $this->server([]);
        self::assertSame($c->accounts(), $c->accounts());
        foreach ([$c->accountGrants(), $c->sessions(), $c->integrations(), $c->userLifecycle(), $c->webhooks()] as $api) {
            self::assertSame($c->config(), $api->getConfig());
        }
        self::assertSame('https://api.test', $c->config()->getHost());
        self::assertNull($c->companyId());
        self::assertNull($c->userId());
        self::assertNotNull($c->httpClient());
    }
}
