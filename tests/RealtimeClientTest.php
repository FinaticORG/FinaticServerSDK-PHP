<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\FinaticApiException;
use Finatic\Server\FinaticServer;
use Finatic\Server\Realtime\RealtimeClient;
use Finatic\Server\Realtime\RealtimeError;
use Finatic\Server\Realtime\RealtimeSocket;
use Finatic\Server\Realtime\TextalkSocket;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class FakeSocket implements RealtimeSocket
{
    /** @var list<string> */
    public array $sent = [];
    /** @var list<string> */
    public array $auth = [];
    public bool $closed = false;
    /** @param list<string|int|callable> $script */
    public function __construct(private array $script, private \Closure $advance)
    {
    }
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
        if ($this->script === []) {
            ($this->advance)($timeoutSeconds);
            return null;
        }
        $next = array_shift($this->script);
        return is_callable($next) ? $next() : $next;
    }
    public function close(int $code = 1000): void { $this->closed = true; }
    /** @return list<array<string,mixed>> */
    public function frames(): array { return array_map(fn ($s) => json_decode($s, true), $this->sent); }
}

final class FakeWsClient
{
    public static array $queue = [];
    public bool $connected = true;
    public function __construct(public string $url, public array $opts) {}
    public function setTimeout(int $s): void {}
    public function send(string $t): void {}
    public function isConnected(): bool { return $this->connected; }
    public function getCloseStatus(): ?int { return 4401; }
    public function close(int $code = 1000): void { $this->connected = false; }
    public function receive(): ?string
    {
        $next = array_shift(self::$queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if ($next === 'closed') {
            $this->connected = false;
        }
        return $next;
    }
}

final class FakeWsTimeoutException extends \RuntimeException
{
}

final class RealtimeClientTest extends TestCase
{
    private float $clock = 1000.0;
    /** @var list<float> */
    private array $slept = [];
    /** @var list<string> */
    private array $urls = [];
    /** @var list<FakeSocket> */
    private array $sockets = [];
    private int $tickets = 0;

    private static function ready(array $extra = []): string
    {
        return (string) json_encode(['type' => 'ready', 'latestSequence' => 5, 'heartbeatSeconds' => 30] + $extra);
    }

    private static function event(string $sub, int $seq, string $id): string
    {
        return (string) json_encode(['type' => 'event', 'subscriptionId' => $sub, 'sequence' => $seq, 'event' => ['eventId' => $id, 'eventType' => 'account.orders.updated']]);
    }

    /**
     * @param list<list<string|int|callable>> $scripts one script per connection
     * @param array<int,\Throwable> $ticketFailures ticket attempts (1-based) that fail
     */
    private function client(array $scripts, array $ticketFailures = []): RealtimeClient
    {
        $advance = function (float $s): void { $this->clock += $s; };
        return new RealtimeClient(
            function () use ($ticketFailures): array {
                $this->tickets++;
                if (isset($ticketFailures[$this->tickets])) {
                    throw $ticketFailures[$this->tickets];
                }
                return ['ticket' => 'tk ' . $this->tickets, 'url' => 'wss://rt.test/ws'];
            },
            [
                'socket_factory' => function (string $url) use (&$scripts, $advance): RealtimeSocket {
                    $this->urls[] = $url;
                    $socket = new FakeSocket(array_shift($scripts) ?? [1000], $advance);
                    return $this->sockets[] = $socket;
                },
                'sleep' => fn (float $s) => $this->slept[] = $s,
                'random' => fn () => 0.5,
                'now' => fn () => $this->clock,
            ],
        );
    }

    public function testReadyEventDedupeGapAndHandlerError(): void
    {
        $got = [];
        $client = $this->client([[
            self::ready(),
            self::event('s1', 6, 'e1'),
            self::event('s1', 7, 'e1'),
            self::event('s1', 8, 'e2'),
            self::event('s2', 9, 'e1'),
            self::event('s1', 10, 'boom'),
            'not json',
            '{"type":"mystery"}',
            (string) json_encode(['type' => 'resume_gap', 'fromSequence' => 11, 'earliestSequence' => 20, 'latestSequence' => 30]),
            fn () => $this->sockets[0]->sent[] = 'marker',
            1000,
        ]]);
        $statuses = [];
        $client->onStatusChange(function (string $s, ?RealtimeError $e) use (&$statuses) { $statuses[] = $s; });
        $errors = $gaps = [];
        $client->onError(function (RealtimeError $e) use (&$errors) { $errors[] = $e; });
        $client->onResumeGap(function (array $g) use (&$gaps) { $gaps[] = $g; });
        $client->subscribe(function (array $m) use (&$got) {
            if ($m['event']['eventId'] === 'boom') {
                throw new \RuntimeException('handler failed');
            }
            $got[] = [$m['subscriptionId'], $m['sequence'], $m['event']['eventId']];
        }, ['account.orders.updated'], ['acct_1']);
        $client->subscribe(function (array $m) use (&$got) { $got[] = [$m['subscriptionId'], $m['sequence'], $m['event']['eventId']]; });
        $client->run();

        self::assertSame([['s1', 6, 'e1'], ['s1', 8, 'e2'], ['s2', 9, 'e1']], $got);
        self::assertSame('handler_error', $errors[0]->errorCode);
        self::assertSame('s1', $errors[0]->subscriptionId);
        self::assertSame([['action' => 'refresh_via_rest', 'fromSequence' => 11, 'earliestSequence' => 20, 'latestSequence' => 30]], $gaps);
        self::assertSame(['connecting', 'open', 'closed'], $statuses);
        self::assertSame('closed', $client->status());
        self::assertSame('wss://rt.test/ws', $this->urls[0]);
        self::assertSame('tk 1', json_decode($this->sockets[0]->auth[0], true)['ticket']);
        $frames = array_values(array_filter($this->sockets[0]->frames()));
        self::assertSame(['type' => 'subscribe', 'requestId' => 's1', 'subscriptionId' => 's1', 'eventTypes' => ['account.orders.updated'], 'accountIds' => ['acct_1']], $frames[0]);
        self::assertSame(['type' => 'subscribe', 'requestId' => 's2', 'subscriptionId' => 's2'], $frames[1]);
    }

    public function testEventsWithoutEventIdAreNotDeduped(): void
    {
        $noId = fn (int $seq) => (string) json_encode(['type' => 'event', 'subscriptionId' => 's1', 'sequence' => $seq, 'event' => ['eventType' => 'account.orders.updated']]);
        $client = $this->client([[self::ready(), $noId(6), $noId(7), (string) json_encode(['type' => 'event', 'subscriptionId' => 's1', 'sequence' => 8, 'event' => ['eventId' => '']]), 1000]]);
        $got = [];
        $client->subscribe(function (array $m) use (&$got) { $got[] = $m['sequence']; });
        $client->run();
        self::assertSame([6, 7, 8], $got);
    }

    public function testEventDecimalsAreExactTextNotFloats(): void
    {
        $raw = '{"type":"event","subscriptionId":"s1","sequence":6,"event":{"eventId":"e1","quantity":0.1234567890123456789012,"big":12345678901234567890,"count":3,"note":"1.5"}}';
        $client = $this->client([[self::ready(), $raw, 1000]]);
        $got = [];
        $client->subscribe(function (array $m) use (&$got) { $got = $m['event']; });
        $client->run();
        self::assertSame('0.1234567890123456789012', $got['quantity']);
        self::assertSame('12345678901234567890', $got['big']);
        self::assertSame(3, $got['count']);
        self::assertSame('1.5', $got['note']);
    }

    public function testHandlerFailureIsReplayedOnResume(): void
    {
        $client = $this->client([
            [self::ready(), self::event('s1', 6, 'e1'), self::event('s1', 7, 'boom'), 1006],
            [self::ready(), self::event('s1', 7, 'boom'), 1000],
        ]);
        $fail = true;
        $got = [];
        $client->onError(fn () => null);
        $client->subscribe(function (array $m) use (&$got, &$fail) {
            if ($m['event']['eventId'] === 'boom' && $fail) {
                $fail = false;
                throw new \RuntimeException('handler failed');
            }
            $got[] = $m['event']['eventId'];
        });
        $client->run();
        self::assertContains(['type' => 'resume', 'fromSequence' => 6], $this->sockets[1]->frames(), 'the failed event is not the resume position');
        self::assertSame(['e1', 'boom'], $got, 'the failed event is not marked as seen');
    }

    public function testNoReadyFrameReconnects(): void
    {
        $client = $this->client([[], [self::ready(), 1000]]);
        $client->subscribe(fn () => null);
        $statuses = [];
        $client->onStatusChange(function (string $s) use (&$statuses) { $statuses[] = $s; });
        $start = $this->clock;
        $client->run();
        self::assertSame(2, $this->tickets);
        self::assertGreaterThanOrEqual($start + 60.0, $this->clock, 'waits two heartbeats for ready');
        self::assertLessThan($start + 61.0, $this->clock);
        self::assertSame(['connecting', 'reconnecting', 'open', 'closed'], $statuses);
    }

    public function testReconnectGetsNewTicketAndResumes(): void
    {
        $client = $this->client([
            [self::ready(), self::event('s1', 6, 'e1'), 1006],
            [self::ready(), self::event('s1', 7, 'e1'), 1000],
        ]);
        $count = 0;
        $client->subscribe(function () use (&$count) { $count++; });
        $statuses = [];
        $client->onStatusChange(function (string $s) use (&$statuses) { $statuses[] = $s; });
        $client->run();
        self::assertSame(2, $this->tickets);
        self::assertSame([0.25], $this->slept);
        self::assertSame(1, $count, 'e1 is not delivered twice across the reconnect');
        self::assertContains(['type' => 'resume', 'fromSequence' => 6], $this->sockets[1]->frames());
        self::assertNotContains(['type' => 'resume', 'fromSequence' => 6], $this->sockets[0]->frames());
        self::assertSame(['connecting', 'open', 'reconnecting', 'open', 'closed'], $statuses);
    }

    public function testFatalCloseCodes(): void
    {
        foreach ([4403, 4400] as $code) {
            $this->tickets = 0;
            $client = $this->client([[self::ready(), $code]]);
            $client->subscribe(fn () => null);
            $client->run();
            self::assertSame('error', $client->status());
            self::assertSame($code, $client->error()?->errorCode);
            self::assertSame(1, $this->tickets, 'no retry after a fatal close');
        }
    }

    public function testReticketOnceImmediatelyThenBackoff(): void
    {
        $this->slept = [];
        $this->tickets = 0;
        $client = $this->client([[4401], [4410], [1000]]);
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame(3, $this->tickets);
        // First 4401: immediate; second 4410 (attempt > 0, no ready in between): backoff 0.5 * min(30, 0.5*2).
        self::assertSame([0.0, 0.5], $this->slept);
        self::assertSame('closed', $client->status());
    }

    public function testTicketFailures(): void
    {
        foreach ([400, 401, 403, 404, 422] as $status) {
            $this->tickets = 0;
            $client = $this->client([], [1 => new FinaticApiException('nope', $status)]);
            $client->subscribe(fn () => null);
            $client->run();
            self::assertSame('error', $client->status(), "HTTP $status is fatal");
            self::assertSame($status, $client->error()?->errorCode);
        }
        $this->tickets = 0;
        $this->slept = [];
        $client = $this->client([[1000]], [1 => new FinaticApiException('down', 503), 2 => new FinaticApiException('offline', 0)]);
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame(3, $this->tickets);
        self::assertSame([0.25, 0.5], $this->slept);
        self::assertSame('closed', $client->status());
    }

    public function testSocketFactoryFailureBacksOff(): void
    {
        $fail = true;
        $client = new RealtimeClient(
            fn () => ['ticket' => 't', 'url' => 'wss://x/y?a=1'],
            [
                'socket_factory' => function (string $url) use (&$fail): RealtimeSocket {
                    if ($fail) {
                        $fail = false;
                        throw new \RuntimeException('refused');
                    }
                    self::assertSame('wss://x/y?a=1', $url);
                    return new FakeSocket([1000], fn () => null);
                },
                'sleep' => fn (float $s) => $this->slept[] = $s,
                'random' => fn () => 1.0,
            ],
        );
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame([0.5], $this->slept);
    }

    public function testPingTimeoutReconnects(): void
    {
        $client = $this->client([[self::ready()], [self::ready(), 1000]]);
        $client->subscribe(fn () => null);
        $client->run();
        $pings = count(array_filter($this->sockets[0]->frames(), fn ($f) => ($f['type'] ?? '') === 'ping'));
        self::assertSame(2, $pings, 'two pings go unanswered, the third deadline reconnects');
        self::assertCount(2, $this->sockets);
        self::assertTrue($this->sockets[0]->closed, 'the stale socket is dropped');
        self::assertSame(2, $this->tickets);
        self::assertSame([0.25], $this->slept);
        self::assertGreaterThanOrEqual(1090.0, $this->clock);
    }

    public function testPongKeepsConnectionAlive(): void
    {
        $client = $this->client([[
            self::ready(['heartbeatSeconds' => 10]),
            function () { $this->clock += 10; return null; },
            function () { $this->clock += 10; return null; },
            '{"type":"pong"}',
            function () { $this->clock += 10; return null; },
            function () { $this->clock += 10; return null; },
            function () { $this->clock += 10; return null; },
            1000,
        ]]);
        $client->subscribe(fn () => null);
        $client->run();
        self::assertCount(1, $this->sockets, 'no reconnect while pongs arrive');
    }

    public function testUnsubscribeAndInvalidSubscription(): void
    {
        $sub1 = null;
        $client = $this->client([[
            self::ready(),
            function () use (&$sub1) { $sub1->unsubscribe(); return null; },
            (string) json_encode(['type' => 'error', 'code' => 'invalid_subscription', 'message' => 'bad filter', 'requestId' => 's2']),
            (string) json_encode(['type' => 'error', 'code' => 'rate_limited', 'message' => 'slow down']),
            function () use (&$sub1) { return null; },
            1000,
        ]]);
        $sub1 = $client->subscribe(fn () => null);
        $client->subscribe(fn () => null);
        $client->subscribe(fn () => null, ['nope']);
        $errors = [];
        $remove = $client->onError(function (RealtimeError $e) use (&$errors) { $errors[] = $e->errorCode; });
        $client->run();
        self::assertSame(['invalid_subscription', 'rate_limited'], $errors);
        $types = array_map(fn ($f) => $f['type'] . ':' . ($f['subscriptionId'] ?? ''), $this->sockets[0]->frames());
        self::assertContains('unsubscribe:s1', $types);
        self::assertContains('unsubscribe:s2', $types);
        $remove();
    }

    public function testLastUnsubscribeClosesAndCloseFromHandler(): void
    {
        $client = $this->client([[self::ready(), self::event('s1', 6, 'e1'), self::event('s1', 7, 'e2')]]);
        $n = 0;
        $client->subscribe(function () use (&$n, &$client) { $n++; $client->close(); });
        $client->run();
        self::assertSame(1, $n);
        self::assertSame('closed', $client->status());
        self::assertTrue($this->sockets[0]->closed);

        $client = $this->client([[self::ready(), fn () => null]]);
        $sub = $client->subscribe(fn () => null);
        $client->subscribe(fn () => null)->unsubscribe();
        self::assertSame('idle', $client->status());
        $client->run();
        $sub->unsubscribe();
        self::assertSame('closed', $client->status());
        (new RealtimeClient(fn () => [], ['socket_factory' => fn () => throw new \LogicException('unused')]))->run();
    }

    public function testMissingLibraryIsAClearError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('textalk/websocket');
        RealtimeClient::defaultSocketFactory('\\No\\Such\\Client');
    }

    public function testTextalkAdapter(): void
    {
        $factory = RealtimeClient::defaultSocketFactory(FakeWsClient::class);
        $socket = $factory('wss://x');
        self::assertInstanceOf(TextalkSocket::class, $socket);
        $socket->send('hi');
        FakeWsClient::$queue = ['{"type":"pong"}', new FakeWsTimeoutException('timeout'), 'closed'];
        self::assertSame('{"type":"pong"}', $socket->receive(0.2));
        self::assertNull($socket->receive(0.2));
        self::assertSame(4401, $socket->receive(0.2));
        $socket->close(1000);
    }

    public function testServerRealtimeUsesTicketRoute(): void
    {
        $seen = [];
        $handler = function (RequestInterface $r) use (&$seen) {
            $seen[] = $r;
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'success' => ['data' => ['ticket' => 'tk_1', 'url' => 'wss://rt.test/ws', 'expires_at' => '2026-12-12T12:00:30Z'], 'meta' => null],
                'error' => null, 'trace_id' => 't',
            ])));
        };
        $server = new FinaticServer('key', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        try {
            $server->realtime();
            self::fail('needs a session');
        } catch (\LogicException) {
        }
        $server->setSession('sess_1');
        $client = $server->realtime(['socket_factory' => function (string $url): RealtimeSocket {
            $this->urls[] = $url;
            return new FakeSocket([1000], fn () => null);
        }]);
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame(['wss://rt.test/ws'], $this->urls);
        self::assertSame('POST', $seen[0]->getMethod());
        self::assertSame('/api/v1/realtime/ticket', $seen[0]->getUri()->getPath());
        self::assertSame('sess_1', $seen[0]->getHeaderLine('x-session-id'));
    }

    public function testFramesPastTheServerLimitWaitInOrder(): void
    {
        $counts = [];
        $client = $this->client([[
            self::ready(['limits' => ['maxMessagesPerSecond' => 2]]),
            function () use (&$counts) { $counts[] = count($this->sockets[0]->sent); return null; },
            function () { $this->clock += 1.06; return null; },
            function () use (&$counts) { $counts[] = count($this->sockets[0]->sent); return null; },
            1000,
        ]]);
        foreach (['s1', 's2', 's3'] as $ignored) {
            $client->subscribe(fn () => null);
        }
        $client->run();
        // Two frames fit in the first second; the third waits for the window (plus margin) to pass.
        self::assertSame([2, 3], $counts);
        self::assertSame(['s1', 's2', 's3'], array_column($this->sockets[0]->frames(), 'subscriptionId'));
    }

    public function testResumeGapWithNothingBufferedHasANullEarliestSequence(): void
    {
        $client = $this->client([[
            self::ready(),
            (string) json_encode(['type' => 'resume_gap', 'fromSequence' => 7, 'earliestSequence' => null, 'latestSequence' => 9]),
            (string) json_encode(['type' => 'resume_gap', 'fromSequence' => 7, 'earliestSequence' => 'x', 'latestSequence' => 9]),
            1000,
        ]]);
        $gaps = [];
        $client->onResumeGap(function (array $g) use (&$gaps) { $gaps[] = $g; });
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame([['action' => 'refresh_via_rest', 'fromSequence' => 7, 'earliestSequence' => null, 'latestSequence' => 9]], $gaps);
    }

    public function testMalformedEventsAreIgnoredWholeAndDoNotMoveThePosition(): void
    {
        $got = [];
        $bad = [
            ['type' => 'event', 'subscriptionId' => 's1', 'sequence' => 'x', 'event' => ['eventId' => 'b1']],
            ['type' => 'event', 'subscriptionId' => 's1', 'sequence' => 99, 'event' => 'not an object'],
            ['type' => 'event', 'subscriptionId' => 's1', 'sequence' => true, 'event' => ['eventId' => 'b3']],
            ['type' => 'event', 'sequence' => 98, 'event' => ['eventId' => 'b4']],
        ];
        $client = $this->client([
            [self::ready(), ...array_map(fn ($f) => (string) json_encode($f), $bad), self::event('s1', 6, 'e1'), 1006],
            [self::ready(), 1000],
        ]);
        $client->subscribe(function (array $m) use (&$got) { $got[] = $m['event']['eventId']; });
        $client->run();
        self::assertSame(['e1'], $got);
        $resume = array_values(array_filter($this->sockets[1]->frames(), fn ($f) => $f['type'] === 'resume'));
        self::assertSame(6, $resume[0]['fromSequence']);
    }

    public function testMissingWebsocketLibraryIsAFatalError(): void
    {
        $client = new RealtimeClient(fn () => ['ticket' => 't', 'url' => 'wss://rt.test/ws'], ['websocket_class' => '\\Missing\\WebSocketClient']);
        $client->subscribe(fn () => null);
        $client->run();
        self::assertSame(RealtimeClient::STATUS_ERROR, $client->status());
        self::assertSame('no_websocket', $client->error()?->errorCode);
    }

    public function testRealtimeStillForwardsToGeneratedTicketApi(): void
    {
        $seen = [];
        $handler = function (RequestInterface $r) use (&$seen) {
            $seen[] = $r;
            return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
                'success' => ['data' => ['ticket' => 'tk_9', 'url' => 'wss://rt.test/ws', 'expires_at' => '2026-12-12T12:00:30Z'], 'meta' => null],
                'error' => null, 'trace_id' => 't',
            ])));
        };
        $server = new FinaticServer('key', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        $server->setSession('sess_1');
        // Code written against 0.3.x: realtime() returned the generated ticket API.
        $response = $server->realtime()->createRealtimeTicket();
        self::assertSame('tk_9', $response->getSuccess()->getData()->getTicket());
        self::assertSame('/api/v1/realtime/ticket', $seen[0]->getUri()->getPath());
        $this->expectException(\BadMethodCallException::class);
        $server->realtime()->noSuchMethod();
    }
}
