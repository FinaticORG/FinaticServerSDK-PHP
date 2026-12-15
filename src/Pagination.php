<?php
// Hand-written (not generated).
declare(strict_types=1);

namespace Finatic\Server;

/**
 * Generic lazy pagination over any generated list call.
 *
 *     foreach (Pagination::paginate(fn (?string $token) => $api->listOrders($id, 100, null, null, null, $token)) as $row) { ... }
 *
 * Rows come from `success.data`; paging state from `success.meta`
 * (`has_more`, `next_page_token`, `next_offset`). Errors surface as
 * FinaticApiException.
 */
final class Pagination
{
    public const TOKEN = 'token';
    public const OFFSET = 'offset';

    /**
     * @param callable(string|int|null):object $fetchPage Fetches one page. Token mode receives the
     *        page token (null for the first page); offset mode receives the offset (0 first).
     * @param string $mode self::TOKEN (default) or self::OFFSET
     * @return \Generator<int,mixed>
     */
    public static function paginate(callable $fetchPage, string $mode = self::TOKEN): \Generator
    {
        if ($mode !== self::TOKEN && $mode !== self::OFFSET) {
            throw new \InvalidArgumentException("Unknown pagination mode '$mode'.");
        }
        $cursor = $mode === self::OFFSET ? 0 : null;
        while (true) {
            $page = FinaticServer::call(fn () => $fetchPage($cursor));
            $success = $page->getSuccess();
            foreach ($success?->getData() ?? [] as $row) {
                yield $row;
            }
            $meta = $success?->getMeta() ?? [];
            if (empty($meta['has_more'])) {
                return;
            }
            if ($mode === self::OFFSET) {
                $next = $meta['next_offset'] ?? null;
                if (!is_int($next) || $next <= $cursor) {
                    return;
                }
            } else {
                $next = $meta['next_page_token'] ?? null;
                // A repeated token would loop forever; stop instead.
                if (!is_string($next) || $next === '' || $next === $cursor) {
                    return;
                }
            }
            $cursor = $next;
        }
    }
}
