<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\DecimalText;
use Finatic\Server\FinaticServer;
use Finatic\Server\Model\FDXBrokerOrder;
use Finatic\Server\Model\FDXBrokerOrderFill;
use Finatic\Server\Model\FDXBrokerPosition;
use Finatic\Server\ObjectSerializer;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Orders, fills and positions keep their money values whether the API sends a decimal
 * as a JSON string or a JSON number (COV15-01: these fields used to decode to empty objects).
 */
final class ModelDecodeTest extends TestCase
{
    private const POSITION = '{"accountId":"acct_1","connectionId":"conn_1","securityId":"AAPL","securityIdType":"ticker",'
        . '"assetType":"EQUITY","quantity":12.5,"averageBuyPrice":"187.25","currentPrice":190.1,"marketValue":"2376.25",'
        . '"costBasis":2340.625,"unrealizedProfitLoss":-0.000000000000000001,"status":"OPEN"}';
    private const ORDER = '{"orderId":"ord_1","accountId":"acct_1","status":"filled","orderType":"limit","commission":0.35,'
        . '"legs":[{"legIndex":0,"securityId":"AAPL","securityIdType":"ticker","assetType":"equity","side":"buy",'
        . '"quantity":10,"limitPrice":187.25,"filledQuantity":"10"}]}';
    private const FILL = '{"fillId":"fill_1","orderId":"ord_1","securityId":"AAPL","securityIdType":"ticker","assetType":"equity",'
        . '"side":"buy","quantity":"1.5","price":187.25,"commission":"0.01","executedAt":"2026-12-12T15:00:00Z"}';

    private static function decode(string $json, string $class): mixed
    {
        return ObjectSerializer::deserialize(json_decode($json), '\\' . $class);
    }

    public function testPositionMoneyFromStringsAndNumbers(): void
    {
        $p = self::decode(self::POSITION, FDXBrokerPosition::class);
        self::assertSame('12.5', $p->getQuantity());
        self::assertSame('187.25', $p->getAverageBuyPrice());
        self::assertSame('190.1', $p->getCurrentPrice());
        self::assertSame('2376.25', $p->getMarketValue());
        self::assertSame('2340.625', $p->getCostBasis());
        self::assertSame('-0.000000000000000001', $p->getUnrealizedProfitLoss());
        self::assertSame('EQUITY', $p->getAssetType());
        self::assertSame('OPEN', $p->getStatus());
        self::assertStringContainsString('"quantity": "12.5"', (string) $p);
    }

    public function testOrderAndLegMoney(): void
    {
        $o = self::decode(self::ORDER, FDXBrokerOrder::class);
        self::assertSame('filled', $o->getStatus());
        self::assertSame('0.35', $o->getCommission());
        $leg = $o->getLegs()[0];
        self::assertSame('10', $leg->getQuantity());
        self::assertSame('187.25', $leg->getLimitPrice());
        self::assertSame('10', $leg->getFilledQuantity());
    }

    public function testFillMoneyThroughTheListCall(): void
    {
        $envelope = '{"success":{"data":[' . self::FILL . '],"meta":{"has_more":false,"limit":100}},"error":null,"trace_id":"t"}';
        $handler = fn (RequestInterface $r, array $o) => Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], $envelope));
        $c = new FinaticServer('key_123', ['base_url' => 'https://api.test', 'handler' => $handler, 'max_retries' => 0]);
        $fills = iterator_to_array($c->iterateOrderFills('acct_1', 'ord_1'), false);
        self::assertCount(1, $fills);
        self::assertInstanceOf(FDXBrokerOrderFill::class, $fills[0]);
        self::assertSame('1.5', $fills[0]->getQuantity());
        self::assertSame('187.25', $fills[0]->getPrice());
        self::assertSame('0.01', $fills[0]->getCommission());
    }

    public function testDecimalTextIsPlainAndShortest(): void
    {
        self::assertSame('0.1', DecimalText::fromNumber(0.1));
        self::assertSame('0.30000000000000004', DecimalText::fromNumber(0.1 + 0.2));
        self::assertSame('1000000000000000000000', DecimalText::fromNumber(1e21));
        self::assertSame('-12', DecimalText::fromNumber(-12.0));
        self::assertSame('0', DecimalText::fromNumber(-0.0));
        self::assertSame('42', DecimalText::fromNumber(42));
    }
}
