<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\ApiException;
use Finatic\Server\FinaticApiException;
use Finatic\Server\Pagination;
use Finatic\Server\PaginationException;
use PHPUnit\Framework\TestCase;

final class PaginationTest extends TestCase
{
    /** @param list<mixed> $rows @param array<string,mixed>|null $meta */
    private static function page(array $rows, ?array $meta): object
    {
        $success = new class($rows, $meta) {
            public function __construct(private array $rows, private ?array $meta) {}
            public function getData(): array { return $this->rows; }
            public function getMeta(): ?array { return $this->meta; }
        };
        return new class($success) {
            public function __construct(private object $s) {}
            public function getSuccess(): object { return $this->s; }
        };
    }

    public function testTokenMode(): void
    {
        $seen = [];
        $rows = iterator_to_array(Pagination::paginate(function (?string $t) use (&$seen) {
            $seen[] = $t;
            return $t === null ? self::page([1, 2], ['has_more' => true, 'next_page_token' => 'a'])
                : self::page([3], ['has_more' => false, 'next_page_token' => 'ignored']);
        }), false);
        self::assertSame([1, 2, 3], $rows);
        self::assertSame([null, 'a'], $seen);
    }

    public function testIsLazy(): void
    {
        $calls = 0;
        $gen = Pagination::paginate(function () use (&$calls) {
            $calls++;
            return self::page([1], ['has_more' => true, 'next_page_token' => 'n' . $calls]);
        });
        self::assertSame(0, $calls);
        $gen->current();
        self::assertSame(1, $calls);
    }

    public function testOffsetMode(): void
    {
        $seen = [];
        $rows = iterator_to_array(Pagination::paginate(function (int $o) use (&$seen) {
            $seen[] = $o;
            return $o === 0 ? self::page(['a', 'b'], ['has_more' => true, 'next_offset' => 2])
                : self::page(['c'], ['has_more' => false]);
        }, Pagination::OFFSET), false);
        self::assertSame(['a', 'b', 'c'], $rows);
        self::assertSame([0, 2], $seen);
    }

    /** @return list<mixed> rows yielded before the PaginationException */
    private static function rowsUntilError(\Generator $gen): array
    {
        $got = [];
        try {
            foreach ($gen as $row) {
                $got[] = $row;
            }
        } catch (PaginationException) {
            return $got;
        }
        self::fail('expected a PaginationException');
    }

    public function testThrowsOnRepeatedMissingEmptyOrStuckCursor(): void
    {
        $calls = 0;
        self::assertSame([1, 1], self::rowsUntilError(Pagination::paginate(function (?string $t) use (&$calls) {
            $calls++;
            return self::page([1], ['has_more' => true, 'next_page_token' => 'same']);
        })));
        self::assertSame(2, $calls);
        // A-B-A loop.
        $tokens = ['a', 'b', 'a'];
        $calls = 0;
        self::assertCount(3, self::rowsUntilError(Pagination::paginate(function (?string $t) use (&$calls, $tokens) {
            return self::page([1], ['has_more' => true, 'next_page_token' => $tokens[$calls++]]);
        })));
        self::assertSame([1], self::rowsUntilError(Pagination::paginate(fn () => self::page([1], ['has_more' => true, 'next_page_token' => '']))));
        self::assertSame([1], self::rowsUntilError(Pagination::paginate(fn () => self::page([1], ['has_more' => true]))));
        $calls = 0;
        self::assertCount(2, self::rowsUntilError(Pagination::paginate(function (int $o) use (&$calls) {
            $calls++;
            return self::page([1], ['has_more' => true, 'next_offset' => 5]);
        }, Pagination::OFFSET)));
        self::assertSame(2, $calls);
        self::assertSame([1], self::rowsUntilError(Pagination::paginate(fn () => self::page([1], ['has_more' => true]), Pagination::OFFSET)));
    }

    public function testErrorMidWayAndBadMode(): void
    {
        $gen = Pagination::paginate(function (?string $t) {
            if ($t === null) {
                return self::page([1], ['has_more' => true, 'next_page_token' => 'x']);
            }
            throw new ApiException('boom', 503, [], '{"error":{"code":"unavailable","message":"down"}}');
        });
        $got = [];
        try {
            foreach ($gen as $row) {
                $got[] = $row;
            }
            self::fail('expected an exception');
        } catch (FinaticApiException $e) {
            self::assertSame([1], $got);
            self::assertSame('unavailable', $e->errorCode);
        }
        $this->expectException(\InvalidArgumentException::class);
        Pagination::paginate(fn () => null, 'cursor')->current();
    }
}
