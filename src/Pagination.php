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
 * FinaticApiException; `has_more` with no usable cursor (missing, empty,
 * repeated or non-advancing) throws PaginationException after the rows
 * already fetched, instead of ending silently with a truncated listing.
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
        /** @var array<string,true> $usedTokens */
        $usedTokens = [];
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
                    throw new PaginationException('The API reported more rows (has_more) but next_offset is missing or does not advance; the listing is incomplete.');
                }
            } else {
                $next = $meta['next_page_token'] ?? null;
                // A missing or reused token would stop early or loop forever.
                if (!is_string($next) || $next === '' || isset($usedTokens[$next])) {
                    throw new PaginationException('The API reported more rows (has_more) but next_page_token is missing, empty or already used; the listing is incomplete.');
                }
                $usedTokens[$next] = true;
            }
            $cursor = $next;
        }
    }
}
