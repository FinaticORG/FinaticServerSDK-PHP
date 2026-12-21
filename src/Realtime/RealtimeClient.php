<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server\Realtime;

use Finatic\Server\FinaticApiException;

/**
 * Realtime event stream over WebSocket (beta: realtime is rolling out and may
 * not be enabled on every environment yet). Get one with `$finatic->realtime()`.
 *
 * It is a blocking loop: subscribe, then call run(); it returns when close()
 * is called (for example from a handler), the server closes normally, or a
 * fatal error ends it (check status() and error()). Reconnects (with a fresh
 * ticket and resume from the last sequence), pings and de-duplication are
 * handled inside run(). Use webhooks for durable delivery and REST to reload
 * state after onResumeGap.
 *
 * Handlers receive ['sequence' => int, 'subscriptionId' => string, 'event' => array]
 * where event is the webhook body. An event counts as handled only when its
 * handler returns: if the handler throws, the error goes to onError and the
 * event is neither marked as seen nor used as the resume position, so a resume
 * replays it (unless a later event on the stream is handled first).
 */
final class RealtimeClient
{
    public const STATUS_IDLE = 'idle';
    public const STATUS_CONNECTING = 'connecting';
    public const STATUS_OPEN = 'open';
    public const STATUS_RECONNECTING = 'reconnecting';
    public const STATUS_CLOSED = 'closed';
    public const STATUS_ERROR = 'error';

    public const PING_INTERVAL_SECONDS = 30.0;
    public const MAX_MISSED_PONGS = 2;
    public const BACKOFF_BASE_SECONDS = 0.5;
    public const BACKOFF_MAX_SECONDS = 30.0;
    public const DEDUPE_CAPACITY = 1000;
    /** Frames per second the server accepts when its ready frame carries no limit. */
    public const DEFAULT_MESSAGES_PER_SECOND = 10;
    /** Extra wait (seconds) past the one-second window, so clock skew cannot put a frame inside it. */
    public const PACING_MARGIN_SECONDS = 0.05;
    private const FATAL_TICKET_STATUSES = [400, 401, 403, 404, 422];

    /** @var array<string,array{events:?list<string>,accounts:?list<string>,handler:callable}> */
    private array $subscriptions = [];
    /** @var list<callable> */
    private array $statusListeners = [];
    /** @var list<callable> */
    private array $errorListeners = [];
    /** @var list<callable> */
    private array $gapListeners = [];
    /** @var array<string,true> insertion ordered, oldest first */
    private array $seen = [];
    private string $status = self::STATUS_IDLE;
    private ?RealtimeError $lastError = null;
    private ?RealtimeSocket $socket = null;
    private bool $ready = false;
    /** @var list<string> frames waiting for room in the one-second window (in order) */
    private array $outbox = [];
    /** @var list<float> times of the last `rateLimit` sends on this socket */
    private array $sentAt = [];
    private int $rateLimit = self::DEFAULT_MESSAGES_PER_SECOND;
    private int $attempt = 0;
    private int $nextSubscriptionId = 1;
    private ?int $lastSequence = null;
    private int $pendingPings = 0;
    private float $nextPingAt = 0.0;
    /** Reconnect when no ready frame arrives by this time (2 heartbeats after connect). */
    private float $readyDeadline = INF;
    private float $heartbeat;
    private bool $stopped = false;

    /** @var callable():array{ticket:string,url:string} */
    private $getTicket;
    /** @var callable(string):RealtimeSocket */
    private $socketFactory;
    private string $websocketClass;
    /** @var callable(float):void */
    private $sleep;
    /** @var callable():float */
    private $random;
    /** @var callable():float */
    private $now;

    /**
     * Options:
     *  - socket_factory (callable(string $url): RealtimeSocket): default uses textalk/websocket
     *  - websocket_class (string): client class of the default transport (default textalk's \WebSocket\Client)
     *  - heartbeat_seconds (float, default 30; the server's ready frame may override it)
     *  - sleep (callable(float)), random (callable(): float in [0,1)), now (callable(): float): injectable for tests
     *
     * @param callable():array{ticket:string,url:string} $getTicket fetches a fresh one-time ticket; called on every connect
     * @param array<string,mixed> $options
     * @throws \LogicException when no socket_factory is given and textalk/websocket is not installed
     */
    private ?object $forwardTarget = null;

    /** @internal Keeps `realtime()->createRealtimeTicket()` (the generated API) working. */
    public function forwardTo(object $target): void
    {
        $this->forwardTarget = $target;
    }

    /** @param array<int,mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        if ($this->forwardTarget !== null && method_exists($this->forwardTarget, $name)) {
            return $this->forwardTarget->{$name}(...$arguments);
        }
        throw new \BadMethodCallException(sprintf('Call to undefined method %s::%s()', self::class, $name));
    }

    public function __construct(callable $getTicket, array $options = [])
    {
        $this->getTicket = $getTicket;
        $this->socketFactory = $options['socket_factory'] ?? null; // resolved on first connect so realtime() works without the websocket package
        $this->websocketClass = (string) ($options['websocket_class'] ?? TextalkSocket::CLIENT_CLASS);
        $this->heartbeat = (float) ($options['heartbeat_seconds'] ?? self::PING_INTERVAL_SECONDS);
        $this->sleep = $options['sleep'] ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->random = $options['random'] ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
        $this->now = $options['now'] ?? static fn (): float => microtime(true);
    }

    /**
     * @param string $clientClass class of the websocket library's client (overridable for tests)
     * @return callable(string):RealtimeSocket
     */
    public static function defaultSocketFactory(string $clientClass = TextalkSocket::CLIENT_CLASS): callable
    {
        if (!class_exists($clientClass)) {
            throw new \LogicException('Realtime needs a WebSocket library: run `composer require textalk/websocket` or pass a socket_factory option.');
        }
        return static fn (string $url): RealtimeSocket => new TextalkSocket($url, $clientClass);
    }

    /**
     * @param callable(array{sequence:int,subscriptionId:string,event:array<string,mixed>}):void $handler
     * @param list<string>|null $events   event types to receive (null = all)
     * @param list<string>|null $accounts granted account ids (null = all granted)
     */
    public function subscribe(callable $handler, ?array $events = null, ?array $accounts = null): RealtimeSubscription
    {
        $id = 's' . $this->nextSubscriptionId++;
        $this->subscriptions[$id] = ['events' => $events, 'accounts' => $accounts, 'handler' => $handler];
        if ($this->ready) {
            $this->sendSubscribe($id);
        }
        return new RealtimeSubscription($id, fn () => $this->unsubscribe($id));
    }

    /** idle, connecting, open, reconnecting, closed or error. */
    public function status(): string
    {
        return $this->status;
    }

    /** The error behind the `error` status, if any. */
    public function error(): ?RealtimeError
    {
        return $this->lastError;
    }

    /**
     * @param callable(string,?RealtimeError):void $listener
     * @return \Closure():void removes the listener
     */
    public function onStatusChange(callable $listener): \Closure
    {
        return $this->addListener($this->statusListeners, $listener);
    }

    /**
     * Server error frames (invalid_subscription, rate_limited, ...) and handler exceptions.
     *
     * @param callable(RealtimeError):void $listener
     * @return \Closure():void
     */
    public function onError(callable $listener): \Closure
    {
        return $this->addListener($this->errorListeners, $listener);
    }

    /**
     * Missed events cannot be replayed: reload state through REST.
     *
     * `earliestSequence` is null when the server has nothing buffered.
     *
     * @param callable(array{action:string,fromSequence:int,earliestSequence:?int,latestSequence:int}):void $listener
     * @return \Closure():void
     */
    public function onResumeGap(callable $listener): \Closure
    {
        return $this->addListener($this->gapListeners, $listener);
    }

    /** Stop run() and close the connection. Safe to call from a handler. */
    public function close(): void
    {
        $this->stopped = true;
        $this->dropSocket();
        $this->attempt = 0;
        $this->lastSequence = null;
        $this->seen = [];
        $this->setStatus(self::STATUS_CLOSED);
    }

    /** Connect and process events until close(), a normal server close, or a fatal error. */
    public function run(): void
    {
        if ($this->subscriptions === []) {
            return;
        }
        $this->stopped = false;
        $this->lastError = null;
        while (!$this->stopped) {
            if ($this->socket === null) {
                $this->connect();
                continue;
            }
            $this->flushOutbox();
            $wakeAt = $this->ready ? $this->nextPingAt : min($this->nextPingAt, $this->readyDeadline);
            if ($this->outbox !== []) {
                $wakeAt = min($wakeAt, ($this->now)() + $this->windowWait());
            }
            $message = $this->socket->receive(max(0.01, $wakeAt - ($this->now)()));
            if (is_string($message)) {
                $this->handleMessage($message);
            } elseif (is_int($message)) {
                $this->socket = null;
                $this->handleClose($message);
            }
            if (!$this->stopped && $this->socket !== null && !$this->ready && ($this->now)() >= $this->readyDeadline) {
                // The server accepted the socket but never sent ready.
                $this->scheduleReconnect(false);
                continue;
            }
            if (!$this->stopped && $this->socket !== null) {
                $this->flushOutbox();
                if ($this->ready && ($this->now)() >= $this->nextPingAt) {
                    $this->ping();
                }
            }
        }
    }

    private function unsubscribe(string $id): void
    {
        if (!isset($this->subscriptions[$id])) {
            return;
        }
        unset($this->subscriptions[$id]);
        if ($this->subscriptions === []) {
            $this->close();
        } elseif ($this->ready) {
            $this->send(['type' => 'unsubscribe', 'subscriptionId' => $id]);
        }
    }

    /** @param list<callable> $listeners */
    private function addListener(array &$listeners, callable $listener): \Closure
    {
        $listeners[] = $listener;
        $index = array_key_last($listeners);
        return static function () use (&$listeners, $index): void {
            unset($listeners[$index]);
        };
    }

    private function setStatus(string $status, ?RealtimeError $error = null): void
    {
        $this->lastError = $error;
        if ($status === $this->status && $error === null) {
            return;
        }
        $this->status = $status;
        foreach ($this->statusListeners as $listener) {
            $listener($status, $error);
        }
    }

    private function connect(): void
    {
        $this->setStatus($this->attempt === 0 ? self::STATUS_CONNECTING : self::STATUS_RECONNECTING);
        try {
            $ticket = ($this->getTicket)();
        } catch (\Throwable $e) {
            $status = $e instanceof FinaticApiException ? $e->statusCode : null;
            if ($status !== null && in_array($status, self::FATAL_TICKET_STATUSES, true)) {
                $this->fail(new RealtimeError($e->getMessage(), $status, null, $e));
            } else {
                $this->scheduleReconnect(false);
            }
            return;
        }
        // The ticket goes in the first message, never in the URL (proxy and access logs).
        $url = $ticket['url'];
        try {
            $this->socketFactory ??= self::defaultSocketFactory($this->websocketClass);
        } catch (\LogicException $e) {
            $this->fail(new RealtimeError($e->getMessage(), 'no_websocket', null, $e));
            return;
        }
        try {
            $this->socket = ($this->socketFactory)($url);
            $this->socket->send((string) json_encode(['type' => 'auth', 'ticket' => $ticket['ticket']]));
        } catch (\Throwable) {
            $this->socket?->close(1000);
            $this->socket = null;
            $this->scheduleReconnect(false);
            return;
        }
        // Until the ready frame arrives, wake at least every heartbeat; give up after two.
        $this->nextPingAt = ($this->now)() + $this->heartbeat;
        $this->readyDeadline = ($this->now)() + 2 * $this->heartbeat;
        $this->pendingPings = 0;
        $this->outbox = [];
        $this->sentAt = [];
    }

    private function handleClose(int $code): void
    {
        $this->ready = false;
        if ($code === 4400 || $code === 4403) {
            $this->fail(new RealtimeError(
                $code === 4403
                    ? 'No granted account left; run Finatic Connect again'
                    : 'Realtime connection closed for a malformed message',
                $code,
            ));
        } elseif ($code === 1000) {
            $this->stopped = true;
            $this->setStatus(self::STATUS_CLOSED);
        } else {
            // 4401/4410 get a new ticket at once; everything else (including 4429) backs off.
            $this->scheduleReconnect(($code === 4401 || $code === 4410) && $this->attempt === 0);
        }
    }

    private function fail(RealtimeError $error): void
    {
        $this->stopped = true;
        $this->dropSocket();
        $this->attempt = 0;
        $this->setStatus(self::STATUS_ERROR, $error);
    }

    private function dropSocket(): void
    {
        $this->ready = false;
        $this->outbox = [];
        $this->sentAt = [];
        $socket = $this->socket;
        $this->socket = null;
        if ($socket !== null) {
            try {
                $socket->close(1000);
            } catch (\Throwable) {
                // Already closed.
            }
        }
    }

    private function scheduleReconnect(bool $immediate): void
    {
        $this->dropSocket();
        $ceiling = min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_BASE_SECONDS * (2 ** min($this->attempt, 10)));
        $delay = $immediate ? 0.0 : ($this->random)() * $ceiling;
        $this->attempt++;
        $this->setStatus(self::STATUS_RECONNECTING);
        ($this->sleep)($delay);
    }

    private function ping(): void
    {
        if ($this->pendingPings >= self::MAX_MISSED_PONGS) {
            $this->scheduleReconnect(false);
            return;
        }
        $this->pendingPings++;
        $this->send(['type' => 'ping']);
        $this->nextPingAt = ($this->now)() + $this->heartbeat;
    }

    private function handleMessage(string $data): void
    {
        $frame = json_decode($data, true);
        if (is_array($frame) && ($frame['type'] ?? null) === 'event') {
            // Money in an event stays exact text; protocol numbers such as heartbeatSeconds stay numbers.
            try {
                $frame = \Finatic\Server\ExactJson::decode($data);
            } catch (\JsonException) {
                return;
            }
        }
        if (!is_array($frame)) {
            return;
        }
        switch ($frame['type'] ?? null) {
            case 'ready':
                $this->handleReady($frame);
                break;
            case 'event':
                $this->handleEvent($frame);
                break;
            case 'pong':
                $this->pendingPings = 0;
                break;
            case 'resume_gap':
                $this->handleResumeGap($frame);
                break;
            case 'error':
                $this->handleServerError($frame);
                break;
            default:
                break;
        }
    }

    /** @param array<string,mixed> $frame */
    private function handleReady(array $frame): void
    {
        $this->ready = true;
        $this->attempt = 0;
        $limits = $frame['limits'] ?? null;
        $perSecond = is_array($limits) ? ($limits['maxMessagesPerSecond'] ?? null) : null;
        $this->rateLimit = is_int($perSecond) && $perSecond > 0 ? $perSecond : self::DEFAULT_MESSAGES_PER_SECOND;
        foreach (array_keys($this->subscriptions) as $id) {
            $this->sendSubscribe($id);
        }
        if ($this->lastSequence === null) {
            $this->lastSequence = is_int($frame['latestSequence'] ?? null) ? $frame['latestSequence'] : 0;
        } else {
            $this->send(['type' => 'resume', 'fromSequence' => $this->lastSequence]);
        }
        $heartbeat = $frame['heartbeatSeconds'] ?? null;
        if ((is_int($heartbeat) || is_float($heartbeat)) && $heartbeat > 0) {
            $this->heartbeat = (float) $heartbeat;
        }
        $this->pendingPings = 0;
        $this->nextPingAt = ($this->now)() + $this->heartbeat;
        $this->setStatus(self::STATUS_OPEN);
    }

    /** @param array<string,mixed> $frame */
    private function handleEvent(array $frame): void
    {
        $sequence = $frame['sequence'] ?? null;
        $subscriptionId = $frame['subscriptionId'] ?? null;
        $event = $frame['event'] ?? null;
        // A malformed frame is ignored whole: it must not move the resume position.
        if (!is_int($sequence) || $sequence < 0 || !is_string($subscriptionId) || !is_array($event) || ($event !== [] && array_is_list($event))) {
            return;
        }
        $subscription = $this->subscriptions[$subscriptionId] ?? null;
        $eventId = $event['eventId'] ?? '';
        $eventId = is_scalar($eventId) ? (string) $eventId : '';
        if ($subscription === null || $this->isDuplicate($subscriptionId, $eventId)) {
            $this->lastSequence = max($this->lastSequence ?? 0, $sequence);
            return;
        }
        try {
            ($subscription['handler'])(['sequence' => $sequence, 'subscriptionId' => $subscriptionId, 'event' => $event]);
        } catch (\Throwable $e) {
            // Not handled: leave the resume position and dedupe set alone so a resume can replay it.
            $this->emitError(new RealtimeError($e->getMessage() !== '' ? $e->getMessage() : 'Realtime handler threw', 'handler_error', $subscriptionId, $e));
            return;
        }
        if ($this->stopped) {
            return; // close() from the handler reset the stream state.
        }
        $this->markSeen($subscriptionId, $eventId);
        $this->lastSequence = max($this->lastSequence ?? 0, $sequence);
    }

    /** At-least-once delivery: an event already handled for this subscription. Events with no eventId are never deduped. */
    private function isDuplicate(string $subscriptionId, string $eventId): bool
    {
        return $eventId !== '' && isset($this->seen[$subscriptionId . ':' . $eventId]);
    }

    private function markSeen(string $subscriptionId, string $eventId): void
    {
        if ($eventId === '') {
            return;
        }
        $this->seen[$subscriptionId . ':' . $eventId] = true;
        if (count($this->seen) > self::DEDUPE_CAPACITY) {
            unset($this->seen[array_key_first($this->seen)]);
        }
    }

    /** @param array<string,mixed> $frame */
    private function handleResumeGap(array $frame): void
    {
        $from = $frame['fromSequence'] ?? null;
        $earliest = $frame['earliestSequence'] ?? null;
        $latest = $frame['latestSequence'] ?? null;
        // Ignored whole unless valid; earliestSequence is null when nothing is buffered.
        if (!is_int($from) || $from < 0 || !is_int($latest) || $latest < 0 || ($earliest !== null && (!is_int($earliest) || $earliest < 0))) {
            return;
        }
        $gap = [
            'action' => 'refresh_via_rest',
            'fromSequence' => $from,
            'earliestSequence' => $earliest,
            'latestSequence' => $latest,
        ];
        // The app reloads state now; later resumes start from the live position.
        $this->lastSequence = max($this->lastSequence ?? 0, $gap['latestSequence']);
        foreach ($this->gapListeners as $listener) {
            $listener($gap);
        }
    }

    /** @param array<string,mixed> $frame */
    private function handleServerError(array $frame): void
    {
        $code = is_scalar($frame['code'] ?? null) ? (string) $frame['code'] : '';
        $requestId = is_string($frame['requestId'] ?? null) ? $frame['requestId'] : null;
        $rejected = $requestId !== null && isset($this->subscriptions[$requestId]);
        $this->emitError(new RealtimeError(is_string($frame['message'] ?? null) ? $frame['message'] : $code, $code, $requestId));
        if ($rejected && $code === 'invalid_subscription') {
            // It would be rejected again on every reconnect.
            $this->unsubscribe($requestId);
        }
    }

    private function emitError(RealtimeError $error): void
    {
        foreach ($this->errorListeners as $listener) {
            $listener($error);
        }
    }

    private function sendSubscribe(string $id): void
    {
        $s = $this->subscriptions[$id];
        $frame = ['type' => 'subscribe', 'requestId' => $id, 'subscriptionId' => $id];
        if ($s['events'] !== null) {
            $frame['eventTypes'] = $s['events'];
        }
        if ($s['accounts'] !== null) {
            $frame['accountIds'] = $s['accounts'];
        }
        $this->send($frame);
    }

    /**
     * Send now when the one-second window has room, else queue (in order) behind it: the server
     * drops frames past ready.limits.maxMessagesPerSecond.
     *
     * @param array<string,mixed> $message
     */
    private function send(array $message): void
    {
        if ($this->socket === null) {
            return;
        }
        $this->outbox[] = (string) json_encode($message);
        $this->flushOutbox();
    }

    /** Seconds until one more frame may be sent without exceeding the per-second limit. */
    private function windowWait(): float
    {
        if (count($this->sentAt) < $this->rateLimit) {
            return 0.0;
        }
        $oldest = $this->sentAt[count($this->sentAt) - $this->rateLimit];
        return max(0.0, $oldest + 1.0 + self::PACING_MARGIN_SECONDS - ($this->now)());
    }

    private function flushOutbox(): void
    {
        while ($this->outbox !== [] && $this->socket !== null && $this->windowWait() === 0.0) {
            $frame = array_shift($this->outbox);
            $this->sentAt[] = ($this->now)();
            $this->sentAt = array_slice($this->sentAt, -$this->rateLimit);
            try {
                $this->socket->send($frame);
            } catch (\Throwable) {
                // The read side reports the close.
            }
        }
    }
}
