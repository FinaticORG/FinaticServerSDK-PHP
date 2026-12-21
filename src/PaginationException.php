<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/**
 * The API said more pages exist (`has_more`) but gave no usable cursor: the
 * next page token or offset is missing, empty, already used, or does not
 * advance. Rows already yielded are valid; the listing is incomplete.
 */
final class PaginationException extends \UnexpectedValueException
{
    /** Error code shared by every Finatic SDK for a stalled cursor. */
    public const CODE = 'PAGINATION_STALLED';

    public readonly string $errorCode;

    public function __construct(string $message = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->errorCode = self::CODE;
    }
}
