<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/** SDK identity. The release workflow refuses a tag that does not match VERSION. */
final class Version
{
    public const VERSION = '0.10.0';
    public const SDK_NAME = 'finatic/server-sdk';
    /** Sent on every request as "<SDK_NAME>/<VERSION>"; carries no user data. */
    public const HEADER_NAME = 'X-Finatic-SDK';
    public const HEADER_VALUE = self::SDK_NAME . '/' . self::VERSION;
}
