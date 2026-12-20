<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\FinaticApiException;
use Finatic\Server\Realtime\RealtimeClient;
use Finatic\Server\Realtime\RealtimeError;
use Finatic\Server\Realtime\RealtimeSocket;
use Finatic\Server\Realtime\RealtimeSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Wraps the real WebSocket so the scenario steps run from inside the client's blocking loop:
 * every receive() first lets the harness advance, and never waits long enough to starve it.
 */
final class SteppingSocket implements RealtimeSocket
{
    private bool $closed = false;

    public function __construct(private RealtimeSocket $inner, private \Closure $tick)
    {
    }

    public function send(string $text): void
    {
        $this->inner->send($text);
    }

    public function receive(float $timeoutSeconds): string|int|null
    {
        ($this->tick)();
        if ($this->closed) {
            return null;
        }
        return $this->inner->receive(min($timeoutSeconds, 0.05));
    }

    public function close(int $code = 1000): void
    {
        $this->closed = true;
        $this->inner->close($code);
    }
}

/**
 * The realtime client against the shared protocol simulator (a real WebSocket server).
 *
 * Scenarios live in tests/conformance/realtime-sim.json and the simulator in tests/conformance/realtime_sim.py;
 * both are byte-identical copies from FinaticORG/.github `sdk-conformance/` (spec: realtime-protocol.md).
 * A failure here is a behaviour difference from the other SDKs' realtime clients: fix the client, never
 * loosen the scenario.
 */
final class RealtimeSimulatorTest extends TestCase
{
    private const WAIT_SECONDS = 8.0;

    /** @var resource|null */
    private static $process = null;
    /** @var array<int,resource> */
    private static array $pipes = [];
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $script = __DIR__ . '/conformance/realtime_sim.py';
        $process = proc_open(['python3', $script, '--exit-on-stdin-close'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], self::$pipes);
        if (!is_resource($process)) {
            self::fail('could not start python3 ' . $script . ' (the simulator needs python3 3.9+ on PATH)');
        }
        self::$process = $process;
        stream_set_timeout(self::$pipes[1], 10);
        $line = fgets(self::$pipes[1]);
        $decoded = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($decoded) || !is_int($decoded['port'] ?? null)) {
            self::tearDownAfterClass();
            self::fail('the simulator did not print its {"port": N} line');
        }
        self::$port = $decoded['port'];
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$process !== null) {
            fclose(self::$pipes[0]); // the simulator exits when its stdin closes
            fclose(self::$pipes[1]);
            proc_close(self::$process);
            self::$process = null;
        }
    }

    /** @return array<string,array{array<string,mixed>}> */
    public static function scenarios(): array
    {
        $doc = json_decode((string) file_get_contents(__DIR__ . '/conformance/realtime-sim.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($doc['scenarios'] as $scenario) {
            $cases[$scenario['id']] = [$scenario];
        }
        return $cases;
    }

    /** @return array{int,mixed} */
    private static function http(string $method, string $url): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, '');
        }
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$status, is_string($body) && $body !== '' ? json_decode($body, true) : []];
    }

    /** @param list<string> $seen */
    private static function isSubsequence(array $wanted, array $seen): bool
    {
        $at = 0;
        foreach ($seen as $item) {
            if ($at < count($wanted) && $wanted[$at] === $item) {
                $at++;
            }
        }
        return $at === count($wanted);
    }

    /** Key order must not matter, types must. */
    private static function canonical(mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_map([self::class, 'canonical'], $value);
            if (!array_is_list($value)) {
                ksort($value);
            }
        }
        return $value;
    }

    /** @param array<string,mixed> $scenario */
    #[DataProvider('scenarios')]
    public function testScenario(array $scenario): void
    {
        $base = 'http://127.0.0.1:' . self::$port . '/scenarios/' . $scenario['id'];
        $reportCache = [0.0, []];
        $report = function (bool $fresh = false) use ($base, &$reportCache): array {
            if ($fresh || microtime(true) - $reportCache[0] > 0.02) {
                $reportCache = [microtime(true), self::http('GET', $base . '/report')[1]];
            }
            return $reportCache[1];
        };

        $getTicket = static function () use ($base): array {
            [$status, $body] = self::http('POST', $base . '/ticket');
            if ($status !== 200) {
                throw new FinaticApiException("ticket request failed ($status)", $status);
            }
            return ['ticket' => $body['ticket'], 'url' => $body['url']];
        };

        /** @var list<string> $delivered */
        $delivered = [];
        /** @var list<string> $statuses */
        $statuses = [];
        /** @var list<RealtimeError> $errors */
        $errors = [];
        $gaps = [];
        /** @var array<string,RealtimeSubscription> $subs */
        $subs = [];
        $stepIndex = 0;
        $sleepUntil = null;
        $awaitDeadline = null;
        $client = null;

        $tick = function () use (&$client, &$stepIndex, &$sleepUntil, &$awaitDeadline, &$subs, &$delivered, &$statuses, &$errors, &$gaps, $scenario, $report): bool {
            $onEvent = static function (array $message) use (&$delivered): void {
                $delivered[] = $message['subscriptionId'] . ':' . $message['event']['eventId'];
            };
            $steps = $scenario['client']['steps'];
            while ($stepIndex < count($steps)) {
                $step = $steps[$stepIndex];
                $kind = array_key_first($step);
                $arg = $step[$kind];
                switch ($kind) {
                    case 'subscribe':
                        for ($n = 0; $n < ($arg['count'] ?? 1); $n++) {
                            $sub = $client->subscribe($onEvent, $arg['events'] ?? null, $arg['accounts'] ?? null);
                            $subs[$sub->id] = $sub;
                        }
                        break;
                    case 'unsubscribe':
                        $subs[$arg]->unsubscribe();
                        break;
                    case 'sleep_ms':
                        $sleepUntil ??= microtime(true) + $arg / 1000;
                        if (microtime(true) < $sleepUntil) {
                            return false;
                        }
                        $sleepUntil = null;
                        break;
                    case 'await':
                        $what = array_key_first($arg);
                        $value = $arg[$what];
                        $met = match ($what) {
                            'status' => $client->status() === $value,
                            'delivered' => count($delivered) >= $value,
                            'gaps' => count($gaps) >= $value,
                            'errors' => count($errors) >= $value,
                            'sockets_opened' => ($report()['sockets_opened'] ?? 0) >= $value,
                            'sim_done' => ($report()['done'] ?? false) === true,
                            default => self::fail("unknown await $what"),
                        };
                        if (!$met) {
                            $awaitDeadline ??= microtime(true) + self::WAIT_SECONDS;
                            if (microtime(true) > $awaitDeadline) {
                                self::fail(sprintf(
                                    'timed out waiting for %s=%s (statuses %s, delivered %d, report %s)',
                                    $what,
                                    json_encode($value),
                                    json_encode($statuses),
                                    count($delivered),
                                    json_encode($report(true)),
                                ));
                            }
                            return false;
                        }
                        $awaitDeadline = null;
                        break;
                    default:
                        self::fail('unknown client step ' . json_encode($step));
                }
                $stepIndex++;
            }
            return true;
        };

        $inner = RealtimeClient::defaultSocketFactory();
        $client = new RealtimeClient($getTicket, [
            'socket_factory' => static fn (string $url): RealtimeSocket => new SteppingSocket($inner($url), static function () use (&$tick): void {
                $tick();
            }),
        ]);
        $client->onStatusChange(static function (string $status) use (&$statuses): void {
            $statuses[] = $status;
        });
        $client->onError(static function (RealtimeError $error) use (&$errors): void {
            $errors[] = $error;
        });
        $client->onResumeGap(static function (array $gap) use (&$gaps): void {
            $gaps[] = $gap;
        });

        try {
            // run() returns once the client stops by itself (fatal error, server close 1000) or is
            // closed by a step; the steps left over (sleeps, waits on the simulator) finish here.
            $tick();
            $client->run();
            while (!$tick()) {
                usleep(10_000);
            }
            usleep(50_000);
            $sim = $report(true);
            $expect = $scenario['expect'];

            self::assertSame([], $sim['violations'], 'simulator violations');
            self::assertTrue($sim['done'], 'simulator script did not finish: ' . json_encode($sim));
            if (isset($expect['delivered'])) {
                self::assertSame($expect['delivered'], $delivered);
            }
            if (isset($expect['delivered_count'])) {
                self::assertCount($expect['delivered_count'], $delivered);
            }
            if (isset($expect['delivered_last'])) {
                self::assertSame($expect['delivered_last'], array_slice($delivered, -count($expect['delivered_last'])));
            }
            if (isset($expect['final_status'])) {
                self::assertSame($expect['final_status'], $client->status());
            }
            if (isset($expect['error'])) {
                self::assertNotNull($client->error());
                self::assertSame($expect['error']['code'], $client->error()->errorCode);
            }
            if (isset($expect['errors'])) {
                $seen = [];
                foreach ($errors as $i => $e) {
                    $seen[] = array_intersect_key(['code' => $e->errorCode, 'subscriptionId' => $e->subscriptionId], $expect['errors'][$i] ?? []);
                }
                self::assertSame(self::canonical($expect['errors']), self::canonical($seen));
            }
            if (isset($expect['gaps'])) {
                self::assertSame(self::canonical($expect['gaps']), self::canonical($gaps));
            }
            if (isset($expect['statuses_in_order'])) {
                self::assertTrue(self::isSubsequence($expect['statuses_in_order'], $statuses), 'statuses: ' . json_encode($statuses));
            }
            foreach ($expect['max_reconnect_delay_ms'] ?? [] as $i => $ceiling) {
                $delay = $sim['reconnect_delays_ms'][$i] ?? null;
                if ($ceiling !== null && $delay !== null) {
                    self::assertLessThanOrEqual($ceiling, $delay, 'reconnect delays: ' . json_encode($sim['reconnect_delays_ms']));
                }
            }
            foreach ($expect['sim'] ?? [] as $key => $value) {
                self::assertEquals($value, $sim[$key] ?? null, "sim.$key: " . json_encode($sim));
            }
        } finally {
            $client->close();
        }
    }
}
