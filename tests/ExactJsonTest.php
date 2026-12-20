<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\ExactJson;
use PHPUnit\Framework\TestCase;

final class ExactJsonTest extends TestCase
{
    public function testFractionsExponentsAndLongIntegersStayText(): void
    {
        $v = ExactJson::decode('{"a":0.1,"b":-1.50,"c":1e-18,"d":12345678901234567890,"e":-7,"f":[2.5,3],"g":0}');
        self::assertSame(['a' => '0.1', 'b' => '-1.50', 'c' => '0.000000000000000001', 'd' => '12345678901234567890', 'e' => -7, 'f' => ['2.5', 3], 'g' => 0], $v);
    }

    public function testDecodeObjectKeepsFractionsExactAsObjects(): void
    {
        $v = ExactJson::decodeObject('{"a":{"p":12345678901234567.89},"n":3}');
        self::assertSame('12345678901234567.89', $v->a->p);
        self::assertSame(3, $v->n);
        self::assertNull(ExactJson::decodeObject('{bad'));
    }

    public function testNumbersInsideStringsAreUntouched(): void
    {
        $v = ExactJson::decode('{"s":"a \\" 1.5 \\\\","t":"1.25","u":true,"n":null}');
        self::assertSame(['s' => 'a " 1.5 \\', 't' => '1.25', 'u' => true, 'n' => null], $v);
    }

    public function testInvalidJsonStillThrows(): void
    {
        $this->expectException(\JsonException::class);
        ExactJson::decode('{"a":1.}');
    }
}
