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
        $this->client->setTimeout(max(1, (int) ceil($timeoutSeconds)));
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
