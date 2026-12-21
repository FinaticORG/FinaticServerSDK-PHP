<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\WebhookVerificationException as E;
use Finatic\Server\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function fixtures(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/webhook-signature-fixtures.json'), true);
    }

    private static function clock(int $unix): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $unix);
    }

    private static function sign(string $secret, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $body, $secret);
    }

    private static function reason(callable $fn): string
    {
        try {
            $fn();
        } catch (E $e) {
            return $e->reason;
        }
        return 'none';
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function sharedCases(): iterable
    {
        foreach (self::fixtures()['cases'] as $case) {
            yield $case['name'] . ' -> ' . $case['expect'] => [$case];
        }
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('sharedCases')]
    public function testSharedFixtureCase(array $case): void
    {
        $fx = null;
        foreach (self::fixtures()['fixtures'] as $candidate) {
            if ($candidate['name'] === $case['fixture']) {
                $fx = $candidate;
            }
        }
        $headers = $fx['headers'];
        foreach ($case['removeHeaders'] ?? [] as $name) {
            unset($headers[$name]);
        }
        foreach ($case['setHeaders'] ?? [] as $name => $value) {
            $headers[$name] = $value;
        }
        $nameCase = $case['headerNameCase'] ?? null;
        if ($nameCase !== null) {
            $mapped = [];
            foreach ($headers as $name => $value) {
                $mapped[$nameCase === 'lower' ? strtolower($name) : strtoupper($name)] = $value;
            }
            $headers = $mapped;
        }
        $body = $fx['body'] . ($case['bodySuffix'] ?? '');
        $secret = count($case['secrets']) === 1 ? $case['secrets'][0] : $case['secrets'];
        $got = self::reason(function () use ($body, $headers, $secret, $case) {
            $event = Webhooks::verify($body, $headers, $secret, $case['tolerance'], self::clock($case['now']));
            self::assertNotSame('', $event->eventId);
        });
        self::assertSame($case['expect'] === 'ok' ? 'none' : $case['expect'], $got);
    }

    public function testLateDeliveryOfAWeekOldEventVerifiesWithDefaultTolerance(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        $event = Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 300, self::clock($fx['sentAt']));
        self::assertTrue($event->isKnownEventType());
        self::assertSame($fx['body'], $event->rawBody);
        self::assertTrue(Webhooks::verifySignature($fx['body'], $fx['headers']['Finatic-Signature'], $f['secret']));
    }

    public function testPsr7StyleHeaderLists(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        $headers = [];
        foreach (['X-Finatic-Signature', 'X-Finatic-Signature-Timestamp', 'X-Finatic-Signature-V2'] as $name) {
            $headers[strtolower($name)] = [$fx['headers'][$name]];
        }
        $event = Webhooks::verify($fx['body'], $headers, $f['secret'], 300, self::clock($fx['sentAt']));
        self::assertSame($fx['headers']['Finatic-Event-Id'], $event->eventId);
    }

    public function testNegativeToleranceDisablesWindow(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], -5, self::clock($fx['sentAt'] + 999999));
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], null, self::clock($fx['sentAt'] + 999999));
        self::assertTrue(true);
    }

    public function testUnknownEventTypeAccepted(): void
    {
        $secret = 'whsec_test';
        $body = '{"companyAccountId":"c","createdAt":"2026-12-12T15:04:05Z","environment":"live","eventId":"evt_1","eventType":"account.future.thing","resource":{"resourceId":"r","resourceType":"x"},"newField":1}';
        $event = Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret, null);
        self::assertFalse($event->isKnownEventType());
        self::assertSame(1, $event->raw['newField']);
    }

    public function testFractionalNumbersStayExactText(): void
    {
        $secret = 'whsec_test';
        $body = '{"companyAccountId":"c","createdAt":"2026-12-12T15:04:05Z","environment":"live","eventId":"evt_1","eventType":"account.future.thing","resource":{"resourceId":"r","resourceType":"x"},"qty":0.1234567890123456789012,"n":2}';
        $event = Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret, null);
        self::assertSame('0.1234567890123456789012', $event->raw['qty']);
        self::assertSame(2, $event->raw['n']);
    }

    public function testInvalidPayloadAndTimestamp(): void
    {
        $secret = 'whsec_test';
        $cases = [
            'not json' => 'not json',
            'array' => '[1,2]',
            'no createdAt' => '{"eventId":"e"}',
            'bad createdAt' => '{"eventId":"e","createdAt":"yesterday"}',
            'bad model' => '{"createdAt":"2026-12-12T15:04:05Z","eventId":"e"}',
        ];
        foreach ($cases as $name => $body) {
            self::assertSame(E::INVALID_PAYLOAD, self::reason(fn () => Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret)), $name);
        }
        $this->expectException(\InvalidArgumentException::class);
        Webhooks::verify('{}', [], '');
    }

    public function testEmptySecretListRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Webhooks::verify('{}', [], []);
    }

    public function testVerifySignatureRejectsGarbage(): void
    {
        self::assertFalse(Webhooks::verifySignature('{}', null, 's'));
        self::assertFalse(Webhooks::verifySignature('{}', 'sha256=zz', 's'));
        self::assertFalse(Webhooks::verifySignature('{}', self::sign('s', '{}'), ''));
        self::assertTrue(Webhooks::verifySignature('{}', 'sha256=' . strtoupper(hash_hmac('sha256', '{}', 's')), 's'));
        self::assertTrue(Webhooks::verifySignature('{}', self::sign('s', '{}'), ['x', 's']));
    }
}
