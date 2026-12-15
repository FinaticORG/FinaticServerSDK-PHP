<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server\Realtime;

/** The minimal WebSocket surface RealtimeClient needs. Implement it to bring your own library (or a fake in tests). */
interface RealtimeSocket
{
    public function send(string $text): void;

    /**
     * Wait up to $timeoutSeconds for the next message.
     *
     * @return string|int|null the text frame; null when nothing arrived in time;
     *         an int close code once the connection is closed (1006 when abnormal)
     */
    public function receive(float $timeoutSeconds): string|int|null;

    public function close(int $code = 1000): void;
}
