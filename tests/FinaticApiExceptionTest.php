<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\ApiException;
use Finatic\Server\FinaticApiException;
use PHPUnit\Framework\TestCase;

final class FinaticApiExceptionTest extends TestCase
{
    /** @param array<string,mixed>|string $body */
    private static function from(array|string $body, int $status = 400, array $headers = []): FinaticApiException
    {
        $raw = is_array($body) ? json_encode($body) : $body;
        return FinaticApiException::fromApiException(new ApiException('[' . $status . '] failed', $status, $headers, $raw));
    }

    public function testEnvelopeFields(): void
    {
        $e = self::from([
            'error' => ['type' => 'validation_error', 'code' => 'invalid_request', 'message' => 'bad quantity', 'status' => 400, 'details' => ['field' => 'quantity', 'x' => 1]],
            'trace_id' => 'tr_1',
        ], 400, ['Retry-After' => ['7']]);
        self::assertSame(400, $e->statusCode);
        self::assertSame('invalid_request', $e->errorCode);
        self::assertSame('INTERNAL', $e->category); // unknown category/code, status 400: normalized
        self::assertSame('quantity', $e->field);
        self::assertSame('tr_1', $e->traceId);
        self::assertSame(1, $e->details['details']['x']);
        self::assertSame(7.0, $e->retryAfter);
        self::assertStringContainsString('bad quantity', $e->getMessage());
    }

    public function testFieldPrecedence(): void
    {
        self::assertSame('a', self::from(['error' => ['field' => 'a', 'details' => ['field' => 'b'], 'fields' => [['path' => 'c']]]])->field);
        self::assertSame('b', self::from(['error' => ['details' => ['field' => 'b'], 'fields' => [['path' => 'c']]]])->field);
        self::assertSame('c', self::from(['error' => ['fields' => [['path' => 'c'], ['path' => 'd']]]])->field);
        self::assertNull(self::from(['error' => ['message' => 'm']])->field);
        self::assertSame('CONFLICT', self::from(['error' => ['category' => 'CONFLICT', 'type' => 't']])->category);
    }

    public function testValidationDetailBody(): void
    {
        $e = self::from(['detail' => [['loc' => ['body', 'order', 'symbol'], 'msg' => 'required', 'type' => 'missing']]], 422);
        self::assertSame(422, $e->statusCode);
        self::assertSame('body.order.symbol', $e->field);
        self::assertSame('VALIDATION', $e->errorCode); // code defaults to the category
        self::assertSame('VALIDATION', $e->category);
    }

    public function testNonEnvelopeBodies(): void
    {
        $e = self::from('<html>bad gateway</html>', 502, ['retry-after' => '3']);
        self::assertSame(502, $e->statusCode);
        self::assertNull($e->field);
        self::assertNull($e->traceId);
        self::assertSame(3.0, $e->retryAfter);
        self::assertStringContainsString('(HTTP 502)', $e->getMessage());

        $net = FinaticApiException::fromApiException(new ApiException('[0] connection refused', 0, null, null));
        self::assertSame(0, $net->statusCode);
        self::assertStringContainsString('connection refused', $net->getMessage());
    }

    public function testObjectBodyAndEnvelopeStatus(): void
    {
        $e = FinaticApiException::fromApiException(new ApiException('x', 409, [], (object) ['error' => (object) ['code' => 'conflict', 'message' => 'm']]));
        self::assertSame('conflict', $e->errorCode);
        $e = FinaticApiException::fromEnvelope(['message' => 'm', 'status' => 403, 'code' => 'forbidden'], 't');
        self::assertSame(403, $e->statusCode);
    }

    public function testFieldFromDetailsErrorsLoc(): void
    {
        $body = '{"trace_id":"t1","error":{"type":"VALIDATION","code":"VALIDATION_ERROR","message":"Invalid order payload for broker: assetType: Field required","status":422,'
            . '"details":{"errors":[{"type":"missing","loc":["assetType"],"msg":"Field required"}]}}}';
        $e = self::from($body, 422);
        self::assertSame('assetType', $e->field);
        self::assertSame('t1', $e->traceId);
        self::assertSame(422, $e->statusCode);
    }
}
