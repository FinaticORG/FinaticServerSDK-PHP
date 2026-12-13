<?php
declare(strict_types=1);

namespace Finatic\Server\Tests;

use Finatic\Server\Model\FDXSyncSummaryData;
use Finatic\Server\WebhookVerificationException as E;
use Finatic\Server\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebhooksTest extends TestCase
{
    /** @return array{secret:string,fixtures:list<array<string,mixed>>} */
    private static function fixtures(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/webhook-signature-fixtures.json'), true);
    }

    private static function at(string $createdAt, int $offset = 0): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($createdAt))->modify(sprintf('%+d seconds', $offset));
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
    public static function senderFixtures(): iterable
    {
        foreach (self::fixtures()['fixtures'] as $fx) {
            yield $fx['name'] => [$fx];
        }
    }

    /** @param array<string,mixed> $fx */
    #[DataProvider('senderFixtures')]
    public function testSenderSignedFixturesVerify(array $fx): void
    {
        $secret = self::fixtures()['secret'];
        $event = Webhooks::verify($fx['body'], $fx['headers'], $secret, 300, self::at($fx['createdAt']));
        self::assertNotSame('', $event->eventId);
        self::assertTrue($event->isKnownEventType());
        self::assertSame($fx['body'], $event->rawBody);
        if (isset(Webhooks::GROUPED_SYNC_EVENT_RESOURCES[$event->eventType])) {
            self::assertInstanceOf(FDXSyncSummaryData::class, $event->syncSummary);
            self::assertNotSame('', $event->syncSummary->getBatchId());
        }
        self::assertTrue(Webhooks::verifySignature($fx['body'], $fx['headers']['Finatic-Signature'], $secret));
    }

    public function testMirroredHeaderAndPsr7ArraysAndCaseInsensitivity(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        $headers = ['x-finatic-signature' => [$fx['headers']['X-Finatic-Signature']]];
        $event = Webhooks::verify($fx['body'], $headers, $f['secret'], 300, self::at($fx['createdAt']));
        self::assertSame($fx['headers']['Finatic-Event-Id'], $event->eventId);
        $upper = ['FINATIC-SIGNATURE' => $fx['headers']['Finatic-Signature']];
        Webhooks::verify($fx['body'], $upper, $f['secret'], 300, self::at($fx['createdAt']));
    }

    public function testRejections(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        $now = self::at($fx['createdAt']);
        $sig = $fx['headers']['Finatic-Signature'];
        self::assertSame(E::SIGNATURE_MISMATCH, self::reason(fn () => Webhooks::verify($fx['body'] . ' ', $fx['headers'], $f['secret'], 300, $now)));
        self::assertSame(E::SIGNATURE_MISMATCH, self::reason(fn () => Webhooks::verify($fx['body'], $fx['headers'], $f['secret'] . 'x', 300, $now)));
        self::assertSame(E::MISSING_SIGNATURE, self::reason(fn () => Webhooks::verify($fx['body'], [], $f['secret'], 300, $now)));
        self::assertSame(E::INVALID_SIGNATURE_FORMAT, self::reason(fn () => Webhooks::verify($fx['body'], ['Finatic-Signature' => substr($sig, 7)], $f['secret'], 300, $now)));
        self::assertSame(E::INVALID_SIGNATURE_FORMAT, self::reason(fn () => Webhooks::verify($fx['body'], ['Finatic-Signature' => 'sha256=abcd'], $f['secret'], 300, $now)));
        self::assertSame(E::TIMESTAMP_OUTSIDE_TOLERANCE, self::reason(fn () => Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 300, self::at($fx['createdAt'], 301))));
        self::assertSame(E::TIMESTAMP_OUTSIDE_TOLERANCE, self::reason(fn () => Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 300, self::at($fx['createdAt'], -301))));
    }

    public function testToleranceWindow(): void
    {
        $f = self::fixtures();
        $fx = $f['fixtures'][0];
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 300, self::at($fx['createdAt'], 299));
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], null);
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 0);
        Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], -5); // non-positive disables, like Node
        self::assertSame(E::TIMESTAMP_OUTSIDE_TOLERANCE, self::reason(fn () => Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 10, self::at($fx['createdAt'], 11))));
        // Default (no clock injected): the fixture is far in the past or future relative to now.
        self::assertSame(E::TIMESTAMP_OUTSIDE_TOLERANCE, self::reason(fn () => Webhooks::verify($fx['body'], $fx['headers'], $f['secret'], 300, new \DateTimeImmutable('2030-01-01T00:00:00Z'))));
    }

    public function testUnknownEventTypeAccepted(): void
    {
        $secret = 'whsec_test';
        $body = '{"companyAccountId":"c","createdAt":"2026-12-12T15:04:05Z","environment":"live","eventId":"evt_1","eventType":"account.future.thing","resource":{"resourceId":"r","resourceType":"x"},"newField":1}';
        $event = Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret, null);
        self::assertFalse($event->isKnownEventType());
        self::assertSame(1, $event->raw['newField']);
    }

    public function testInvalidPayloadAndTimestamp(): void
    {
        $secret = 'whsec_test';
        $now = new \DateTimeImmutable('2026-12-12T15:04:05Z');
        $cases = [
            'not json' => ['not json', E::INVALID_PAYLOAD],
            'array' => ['[1,2]', E::INVALID_PAYLOAD],
            'no createdAt' => ['{"eventId":"e"}', E::MISSING_TIMESTAMP],
            'bad createdAt' => ['{"eventId":"e","createdAt":"yesterday"}', E::MISSING_TIMESTAMP],
            'bad model' => ['{"createdAt":"2026-12-12T15:04:05Z","eventId":"e"}', E::INVALID_PAYLOAD],
        ];
        foreach ($cases as $name => [$body, $want]) {
            self::assertSame($want, self::reason(fn () => Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret, 300, $now)), $name);
        }
        $this->expectException(\InvalidArgumentException::class);
        Webhooks::verify('{}', [], '');
    }

    public function testGroupedSyncCountVariant(): void
    {
        $secret = 'whsec_test';
        $body = '{"companyAccountId":"c","createdAt":"2026-12-12T15:04:05Z","environment":"live","eventId":"evt_1","eventType":"account.orders.updated","resource":{"accountId":"a","grantId":"g","resourceId":"r","resourceType":"orders"},"data":{"batchId":"b","origin":"poll","completedAt":"2026-12-12T15:04:05Z","changeCounts":{"created":1,"updated":0,"deleted":0,"unchanged":0},"result":{"resourceUrl":"/api/v1/accounts/a/orders","cursor":"c"}}}';
        self::assertSame(E::INVALID_PAYLOAD, self::reason(fn () => Webhooks::verify($body, ['Finatic-Signature' => self::sign($secret, $body)], $secret, null)));
        $tx = str_replace(['account.orders.updated', '"resourceType":"orders"'], ['account.transactions.updated', '"resourceType":"transactions"'], $body);
        $event = Webhooks::verify($tx, ['Finatic-Signature' => self::sign($secret, $tx)], $secret, null);
        self::assertSame('b', $event->syncSummary?->getBatchId());
    }

    public function testVerifySignatureRejectsGarbage(): void
    {
        self::assertFalse(Webhooks::verifySignature('{}', null, 's'));
        self::assertFalse(Webhooks::verifySignature('{}', 'sha256=zz', 's'));
        self::assertFalse(Webhooks::verifySignature('{}', self::sign('s', '{}'), ''));
        self::assertTrue(Webhooks::verifySignature('{}', 'sha256=' . strtoupper(hash_hmac('sha256', '{}', 's')), 's'));
    }
}
