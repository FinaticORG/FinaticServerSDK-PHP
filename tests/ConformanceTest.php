<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\ApiException;
use Finatic\Server\FinaticApiException;
use Finatic\Server\FinaticServer;
use Finatic\Server\Pagination;
use Finatic\Server\PaginationException;
use Finatic\Server\PortalUrl;
use Finatic\Server\Realtime\RealtimeClient;
use Finatic\Server\Realtime\RealtimeSocket;
use Finatic\Server\RetryMiddleware;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

/** Scripted socket for the realtime scenarios (one script per connection). */
final class ConformanceSocket implements RealtimeSocket
{
    /** @var list<string> */
    public array $sent = [];
    /** @param list<string|int|callable> $script */
    public function __construct(private array $script)
    {
    }
    /** @var list<string> */
    public array $auth = [];
    public function send(string $text): void
    {
        if ((json_decode($text, true)['type'] ?? null) === 'auth') {
            $this->auth[] = $text;
            return;
        }
        $this->sent[] = $text;
    }
    public function receive(float $timeoutSeconds): string|int|null
    {
        $next = array_shift($this->script);
        return is_callable($next) ? $next() : ($next ?? 1000);
    }
    public function close(int $code = 1000): void
    {
    }
}

/** Runs the shared cross-SDK vectors in tests/conformance against the public API. */
final class ConformanceTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function vectors(string $name): array
    {
        $raw = file_get_contents(__DIR__ . '/conformance/' . $name . '.json');
        self::assertIsString($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    private static function cases(string $file, string $key): iterable
    {
        foreach (self::vectors($file)[$key] as $i => $case) {
            yield ($case['name'] ?? (string) $i) => [$case];
        }
    }

    /** @return array<string,string> */
    private static function decodeQuery(string $url): array
    {
        $out = [];
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[rawurldecode($k)] = rawurldecode($v);
        }
        return $out;
    }

    // ---- portal-url.json ----

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function portalCases(): iterable
    {
        return self::cases('portal-url', 'cases');
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('portalCases')]
    public function testPortalUrl(array $case): void
    {
        $url = PortalUrl::build($case['base_url'], $case['options']);
        $q = self::decodeQuery($url);
        $expect = $case['expect'];
        foreach ($expect['params'] ?? [] as $k => $v) {
            self::assertSame($v, $q[$k] ?? null, "param $k");
        }
        foreach ($expect['absent'] ?? [] as $k) {
            self::assertArrayNotHasKey($k, $q, "param $k must be absent");
        }
        foreach ($expect['preserved'] ?? [] as $k => $v) {
            self::assertSame($v, $q[$k] ?? null, "preserved $k");
        }
        if (isset($expect['theme_object_json'])) {
            self::assertEquals($expect['theme_object_json'], json_decode((string) base64_decode($q['themeObject'] ?? '', true), true));
        }
        if (isset($expect['brokers_json'])) {
            self::assertSame($expect['brokers_json'], json_decode((string) base64_decode($q['brokers'] ?? '', true), true));
        }
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function invalidBaseUrls(): iterable
    {
        return self::cases('portal-url', 'invalid_base_urls');
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidBaseUrls')]
    public function testPortalUrlRejectsInvalidBase(array $case): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PortalUrl::build($case['base_url'], []);
    }

    // ---- errors.json ----

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function errorCases(): iterable
    {
        return self::cases('errors', 'cases');
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('errorCases')]
    public function testErrorNormalization(array $case): void
    {
        $e = FinaticApiException::fromApiException(new ApiException(
            '[' . $case['status'] . '] failed',
            $case['status'],
            array_map(static fn ($v) => [$v], $case['headers'] ?? []),
            json_encode($case['body']),
        ));
        $actual = [
            'category' => $e->category,
            'code' => $e->errorCode,
            'status' => $e->statusCode,
            'field' => $e->field,
            'trace_id' => $e->traceId,
            'retryable' => $e->retryable,
        ];
        foreach ($case['expect'] as $k => $v) {
            if ($k === 'message') {
                self::assertStringContainsString($v, $e->getMessage());
            } else {
                self::assertSame($v, $actual[$k], $k);
            }
        }
    }

    // ---- retry.json ----

    public function testRetryConstants(): void
    {
        $c = self::vectors('retry')['constants'];
        self::assertSame($c['max_retries_default'], RetryMiddleware::DEFAULT_MAX_RETRIES);
        self::assertEquals($c['base_delay_ms'], RetryMiddleware::BASE_DELAY_SECONDS * 1000);
        self::assertEquals($c['max_backoff_ms'], RetryMiddleware::MAX_BACKOFF_SECONDS * 1000);
        self::assertEquals($c['retry_after_max_ms'], RetryMiddleware::MAX_RETRY_AFTER_SECONDS * 1000);
        self::assertSame($c['retryable_statuses'], RetryMiddleware::RETRYABLE_STATUSES);
        $r = RetryMiddleware::isRetryableRequest(new Request('POST', 'https://x.test', [$c['idempotency_header'] => 'k-1']));
        self::assertTrue($r);
    }

    public function testRetryableRequests(): void
    {
        foreach (self::vectors('retry')['retryable_requests'] as $case) {
            $req = new Request($case['method'], 'https://x.test', $case['headers']);
            self::assertSame($case['expect'], RetryMiddleware::isRetryableRequest($req), $case['method'] . ' ' . json_encode($case['headers']));
        }
    }

    public function testRetryableStatuses(): void
    {
        foreach (self::vectors('retry')['retryable_statuses'] as $case) {
            self::assertSame($case['expect'], in_array($case['status'], RetryMiddleware::RETRYABLE_STATUSES, true), (string) $case['status']);
        }
    }

    public function testRetryAfter(): void
    {
        $v = self::vectors('retry');
        $now = (float) strtotime($v['now_utc']);
        foreach ($v['retry_after'] as $case) {
            $got = RetryMiddleware::parseRetryAfter((string) ($case['value'] ?? ''), $now);
            self::assertSame($case['expect_ms'], $got === null ? null : (int) round($got * 1000), json_encode($case['value']));
        }
    }

    public function testBackoff(): void
    {
        foreach (self::vectors('retry')['backoff'] as $case) {
            $ms = (int) floor(round(RetryMiddleware::backoffDelay($case['attempt'], $case['random']) * 1000, 6));
            self::assertSame($case['expect_ms'], $ms, 'attempt ' . $case['attempt']);
        }
    }

    public function testIdempotency(): void
    {
        $rules = self::vectors('retry')['idempotency'];
        $seen = [];
        for ($i = 0; $i < 50; $i++) {
            $key = FinaticServer::newIdempotencyKey();
            self::assertMatchesRegularExpression('/' . $rules['generated_key_pattern'] . '/', $key);
            $seen[$key] = true;
        }
        self::assertCount(50, $seen);

        $server = new FinaticServer('key_1', ['base_url' => 'https://api.test', 'handler' => static fn () => throw new \LogicException('no request expected')]);
        $calls = [
            'place_order' => fn (string $k) => $server->placeOrder('a', ['symbol' => 'X'], $k),
            'modify_order' => fn (string $k) => $server->modifyOrder('a', 'o', ['quantity' => 1], $k),
            'cancel_order' => fn (string $k) => $server->cancelOrder('a', 'o', $k),
        ];
        self::assertSame($rules['required_for'], array_keys($calls));
        foreach ($calls as $name => $call) {
            foreach (['', '   '] as $blank) {
                try {
                    $call($blank);
                    self::fail("$name accepted a blank key");
                } catch (\InvalidArgumentException) {
                    self::assertTrue($rules['blank_key_rejected']);
                }
            }
        }
    }

    // ---- realtime.json ----

    private float $clock = 1000.0;
    /** @var list<float> */
    private array $slept = [];

    /**
     * @param list<list<string|int|callable>> $scripts one per connection
     * @param callable(int):void|null $onSleep gets the sleep count after each backoff sleep
     * @param list<ConformanceSocket> $sockets filled with the sockets created
     */
    private function realtime(array $scripts, array &$sockets, ?callable $getTicket = null, ?callable $onSleep = null): RealtimeClient
    {
        $this->slept = [];
        $client = null;
        $client = new RealtimeClient(
            $getTicket ?? static fn (): array => ['ticket' => 'tk', 'url' => 'wss://rt.test/ws'],
            [
                'socket_factory' => function (string $url) use (&$scripts, &$sockets): RealtimeSocket {
                    return $sockets[] = new ConformanceSocket(array_shift($scripts) ?? [1000]);
                },
                'sleep' => function (float $s) use (&$client, $onSleep): void {
                    $this->slept[] = $s;
                    if ($onSleep !== null) {
                        $onSleep(count($this->slept));
                    }
                    $this->clock += $s;
                },
                'random' => static fn (): float => 0.5,
                'now' => fn (): float => $this->clock,
            ],
        );
        return $client;
    }

    private static function lastSequence(RealtimeClient $client): ?int
    {
        $p = new \ReflectionProperty($client, 'lastSequence');
        return $p->getValue($client);
    }

    public function testRealtimeConstants(): void
    {
        $c = self::vectors('realtime')['constants'];
        self::assertEquals($c['ping_interval_ms'], RealtimeClient::PING_INTERVAL_SECONDS * 1000);
        self::assertSame($c['max_missed_pongs'], RealtimeClient::MAX_MISSED_PONGS);
        self::assertEquals($c['backoff_base_ms'], RealtimeClient::BACKOFF_BASE_SECONDS * 1000);
        self::assertEquals($c['backoff_max_ms'], RealtimeClient::BACKOFF_MAX_SECONDS * 1000);
        self::assertSame($c['dedupe_capacity'], RealtimeClient::DEDUPE_CAPACITY);
        $fatal = new \ReflectionClassConstant(RealtimeClient::class, 'FATAL_TICKET_STATUSES');
        self::assertSame(self::vectors('realtime')['fatal_ticket_statuses'], $fatal->getValue());

        $urls = [];
        $socket = new ConformanceSocket([1000]);
        $client = new RealtimeClient(fn () => ['ticket' => 'a b', 'url' => 'wss://rt.test/ws'], ['socket_factory' => function (string $url) use (&$urls, &$client, $socket) {
            $urls[] = $url;
            $client->close();
            return $socket;
        }]);
        $client->subscribe(static function (array $m): void {
        });
        $client->run();
        // The ticket now travels in the first auth message, not the URL; the vector
        // parameter stays for the deprecated legacy path.
        self::assertSame('wss://rt.test/ws', $urls[0]);
        self::assertSame('a b', json_decode($socket->auth[0], true)['ticket']);
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function ticketFailures(): iterable
    {
        foreach (self::vectors('realtime')['ticket_failures'] as $case) {
            yield (string) $case['status'] => [$case];
        }
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('ticketFailures')]
    public function testTicketFailures(array $case): void
    {
        $sockets = [];
        $client = null;
        $client = $this->realtime([], $sockets, function () use ($case): array {
            throw new FinaticApiException('ticket failed', $case['status']);
        }, function () use (&$client): void {
            $client->close();
        });
        $client->subscribe(static function (array $m): void {
        });
        $client->run();
        if ($case['expect'] === 'fail') {
            self::assertSame(RealtimeClient::STATUS_ERROR, $client->status());
            self::assertSame([], $this->slept);
        } else {
            self::assertSame('reconnect_backoff', $case['expect']);
            self::assertCount(1, $this->slept, 'backs off once');
            self::assertGreaterThan(0.0, $this->slept[0]);
        }
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function closeCodes(): iterable
    {
        foreach (self::vectors('realtime')['close_codes'] as $i => $case) {
            yield $case['code'] . ' attempt ' . $case['attempt'] => [$case];
        }
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('closeCodes')]
    public function testCloseCodes(array $case): void
    {
        $attempt = $case['attempt'];
        // $attempt earlier connections drop with 1006 (backoff), then the connection under test closes.
        $scripts = array_fill(0, $attempt, [1006]);
        $scripts[] = [$case['code']];
        $sockets = [];
        $client = null;
        $client = $this->realtime($scripts, $sockets, null, function (int $n) use (&$client, $attempt): void {
            if ($n === $attempt + 1) {
                $client->close();
            }
        });
        $client->subscribe(static function (array $m): void {
        });
        $client->run();
        switch ($case['expect']) {
            case 'closed':
                self::assertSame(RealtimeClient::STATUS_CLOSED, $client->status());
                self::assertCount($attempt, $this->slept);
                break;
            case 'fail':
                self::assertSame(RealtimeClient::STATUS_ERROR, $client->status());
                self::assertCount($attempt, $this->slept);
                break;
            case 'reconnect_now':
                self::assertCount($attempt + 1, $this->slept);
                self::assertSame(0.0, $this->slept[$attempt]);
                break;
            case 'reconnect_backoff':
                self::assertCount($attempt + 1, $this->slept);
                self::assertGreaterThan(0.0, $this->slept[$attempt]);
                break;
            default:
                self::fail('unknown expectation ' . $case['expect']);
        }
    }

    public function testBackoffCeiling(): void
    {
        foreach (self::vectors('realtime')['backoff_ceiling_ms'] as $case) {
            $n = $case['attempt'];
            $sockets = [];
            $client = null;
            $client = $this->realtime(array_fill(0, $n + 1, [1006]), $sockets, null, function (int $count) use (&$client, $n): void {
                if ($count === $n + 1) {
                    $client->close();
                }
            });
            $client->subscribe(static function (array $m): void {
            });
            $client->run();
            // random is fixed at 0.5, so the wait is half the ceiling.
            self::assertEquals($case['expect'], $this->slept[$n] * 2000, 'attempt ' . $n);
        }
    }

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function scenarios(): iterable
    {
        return self::cases('realtime', 'scenarios');
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('scenarios')]
    public function testScenarios(array $case): void
    {
        $encode = static fn (array $frames): array => array_map(static fn (array $f): string => (string) json_encode($f), $frames);
        $client = null;
        $lastSequence = null;
        $stop = function () use (&$client, &$lastSequence): ?string {
            $lastSequence = self::lastSequence($client);
            $client->close();
            return null;
        };
        if (isset($case['frames'])) {
            $scripts = [[...$encode($case['frames']), $stop]];
        } else {
            $scripts = [
                [...$encode($case['frames_first_socket']), $case['close_code']],
                [...$encode($case['frames_second_socket']), $stop],
            ];
        }
        $sockets = [];
        $client = $this->realtime($scripts, $sockets);
        $delivered = [];
        $gap = null;
        $client->onResumeGap(function (array $g) use (&$gap): void {
            $gap = $g;
        });
        $client->subscribe(function (array $m) use (&$delivered): void {
            $delivered[] = $m['event']['eventId'];
        });
        $client->run();

        $decode = static fn (ConformanceSocket $s): array => array_map(static fn (string $t): mixed => json_decode($t, true), $s->sent);
        $expect = $case['expect'];
        if (isset($expect['delivered_event_ids'])) {
            self::assertSame($expect['delivered_event_ids'], $delivered);
        }
        if (isset($expect['last_sequence'])) {
            self::assertSame($expect['last_sequence'], $lastSequence);
        }
        if (isset($expect['first_sent'])) {
            self::assertSame($expect['first_sent'], array_slice($decode($sockets[0]), 0, count($expect['first_sent'])));
        }
        if (isset($expect['second_socket_sent'])) {
            self::assertSame($expect['second_socket_sent'], array_slice($decode($sockets[1]), 0, count($expect['second_socket_sent'])));
        }
        if (isset($expect['gap'])) {
            self::assertSame($expect['gap'], $gap);
        }
    }

    // ---- pagination.json ----

    /** @return iterable<string,array{0:array<string,mixed>}> */
    public static function paginationCases(): iterable
    {
        return self::cases('pagination', 'cases');
    }

    /** @param array<string,mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('paginationCases')]
    public function testPagination(array $case): void
    {
        $cursors = [];
        $fetched = 0;
        $fetch = function (string|int|null $cursor) use ($case, &$cursors, &$fetched): object {
            $cursors[] = $cursor === 0 || $cursor === '' ? null : $cursor; // a zero offset counts as none
            self::assertLessThan(count($case['pages']), $fetched, 'fetched past the vector\'s last page');
            $page = $case['pages'][$fetched++];
            return new class ($page) {
                /** @param array<string,mixed> $page */
                public function __construct(private array $page)
                {
                }
                public function getError(): ?array
                {
                    return $this->page['error'] ?? null;
                }
                public function getTraceId(): ?string
                {
                    return null;
                }
                public function getSuccess(): object
                {
                    $page = $this->page;
                    return new class ($page) {
                        /** @param array<string,mixed> $page */
                        public function __construct(private array $page)
                        {
                        }
                        /** @return list<mixed> */
                        public function getData(): array
                        {
                            return $this->page['rows'] ?? [];
                        }
                        /** @return array<string,mixed> */
                        public function getMeta(): array
                        {
                            return $this->page['meta'] ?? [];
                        }
                    };
                }
            };
        };
        $rows = [];
        $failure = null;
        try {
            foreach (Pagination::paginate($fetch, $case['mode']) as $row) {
                $rows[] = $row;
            }
        } catch (FinaticApiException | PaginationException $e) {
            $failure = $e;
        }
        $expect = $case['expect'];
        self::assertSame($expect['rows'], $rows);
        self::assertSame($expect['fetch_cursors'], $cursors);
        if (isset($expect['error_code'])) {
            if ($expect['error_code'] === PaginationException::CODE) {
                self::assertInstanceOf(PaginationException::class, $failure);
                self::assertSame($expect['error_code'], $failure->errorCode);
            } else {
                self::assertInstanceOf(FinaticApiException::class, $failure);
                self::assertSame($expect['error_code'], $failure->errorCode);
            }
        } else {
            self::assertNull($failure);
        }
    }
}
