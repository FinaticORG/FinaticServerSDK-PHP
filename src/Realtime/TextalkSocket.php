<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server\Realtime;

/** RealtimeSocket over the optional textalk/websocket package (1.x API). */
final class TextalkSocket implements RealtimeSocket
{
    public const CLIENT_CLASS = '\\WebSocket\\Client';

    private object $client;

    public function __construct(string $url, string $clientClass = self::CLIENT_CLASS)
    {
        $this->client = new $clientClass($url, ['timeout' => 1, 'return_obj' => false]);
    }

    public function send(string $text): void
    {
        $this->client->send($text);
    }

    public function receive(float $timeoutSeconds): string|int|null
    {
        $this->setTimeout($timeoutSeconds);
        try {
            $message = $this->client->receive();
        } catch (\Throwable $e) {
            if (str_contains(strtolower($e::class), 'timeout')) {
                return null;
            }
            return $this->closeCode() ?? 1006;
        }
        if (!$this->client->isConnected()) {
            return $this->closeCode() ?? 1006;
        }
        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * The library's setTimeout() takes whole seconds, but pacing and fractional heartbeats need
     * shorter waits: set the stream timeout directly when its connection is reachable (floor 50 ms,
     * so a read is not cut off in the middle of a frame), else round up to a whole second.
     */
    private function setTimeout(float $seconds): void
    {
        $seconds = max(0.05, $seconds);
        $connection = $this->connection();
        if ($connection !== null && $this->client->isConnected()) {
            $whole = (int) floor($seconds);
            $connection->setTimeout($whole, (int) round(($seconds - $whole) * 1_000_000));
            return;
        }
        $this->client->setTimeout((int) ceil($seconds));
    }

    private function connection(): ?object
    {
        if (!method_exists($this->client, 'isConnected')) {
            return null;
        }
        try {
            $property = new \ReflectionProperty($this->client, 'connection');
            $connection = $property->getValue($this->client);
        } catch (\Throwable) {
            return null;
        }
        return is_object($connection) && method_exists($connection, 'setTimeout') ? $connection : null;
    }

    public function close(int $code = 1000): void
    {
        try {
            $this->client->close($code);
        } catch (\Throwable) {
            // Already closed.
        }
    }

    private function closeCode(): ?int
    {
        $status = $this->client->getCloseStatus();
        return is_int($status) ? $status : null;
    }
}
