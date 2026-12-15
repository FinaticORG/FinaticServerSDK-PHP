<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server\Realtime;

/** Returned by RealtimeClient::subscribe(). */
final class RealtimeSubscription
{
    /** @param \Closure():void $onUnsubscribe */
    public function __construct(public readonly string $id, private readonly \Closure $onUnsubscribe)
    {
    }

    /** Stop this subscription; the connection closes with the last one. */
    public function unsubscribe(): void
    {
        ($this->onUnsubscribe)();
    }
}
