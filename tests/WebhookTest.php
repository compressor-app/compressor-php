<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Exception\WebhookVerificationException;
use Compressor\Job;
use Compressor\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';

    public function testValidSignatureReturnsTheJob(): void
    {
        $payload = self::payload();
        $job = Webhook::verify($payload, self::sign($payload, time()), self::SECRET);

        self::assertSame(self::JOB_ID, $job->id);
        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame(self::RESULT_URL, $job->url);
        self::assertSame(331561, $job->savedBytes);
    }

    public function testFailedJobPayload(): void
    {
        $payload = '{"id":"' . self::JOB_ID . '","status":"failed","error":{"code":"processing_failed","message":"Nope"}}';
        $job = Webhook::verify($payload, self::sign($payload, time()), self::SECRET);

        self::assertSame(Job::STATUS_FAILED, $job->status);
        self::assertSame('processing_failed', $job->error['code'] ?? null);
    }

    public function testKnownVector(): void
    {
        // Independent of the SDK: HMAC-SHA256("secret", "1765712100.{}") computed with openssl.
        $header = 't=1765712100,v1=' . hash_hmac('sha256', '1765712100.{"id":"a","status":"enqueued"}', 'secret');
        $job = Webhook::verify('{"id":"a","status":"enqueued"}', $header, 'secret', PHP_INT_MAX);

        self::assertSame('a', $job->id);
    }

    public function testBadSignature(): void
    {
        $payload = self::payload();

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('does not match');
        Webhook::verify($payload, self::sign($payload, time(), 'another-secret'), self::SECRET);
    }

    public function testTamperedPayload(): void
    {
        $payload = self::payload();
        $header = self::sign($payload, time());

        $this->expectException(WebhookVerificationException::class);
        Webhook::verify($payload . ' ', $header, self::SECRET);
    }

    public function testStaleTimestamp(): void
    {
        $payload = self::payload();

        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('tolerance');
        Webhook::verify($payload, self::sign($payload, time() - 301), self::SECRET);
    }

    public function testFutureTimestamp(): void
    {
        $payload = self::payload();

        $this->expectException(WebhookVerificationException::class);
        Webhook::verify($payload, self::sign($payload, time() + 400), self::SECRET);
    }

    public function testCustomTolerance(): void
    {
        $payload = self::payload();
        $job = Webhook::verify($payload, self::sign($payload, time() - 500), self::SECRET, 600);

        self::assertSame(self::JOB_ID, $job->id);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedHeaders(): iterable
    {
        yield 'empty' => [''];
        yield 'garbage' => ['garbage'];
        yield 'no signature' => ['t=1765712100'];
        yield 'no timestamp' => ['v1=' . str_repeat('a', 64)];
        yield 'timestamp not a number' => ['t=yesterday,v1=' . str_repeat('a', 64)];
    }

    #[DataProvider('malformedHeaders')]
    public function testMalformedHeader(string $header): void
    {
        $this->expectException(WebhookVerificationException::class);
        $this->expectExceptionMessage('malformed');
        Webhook::verify(self::payload(), $header, self::SECRET);
    }

    public function testPayloadThatIsNotAJob(): void
    {
        $this->expectException(WebhookVerificationException::class);
        Webhook::verify('[1,2]', self::sign('[1,2]', time()), self::SECRET);
    }

    private static function payload(): string
    {
        return json_encode(self::resultBody(true), JSON_THROW_ON_ERROR);
    }

    private static function sign(string $payload, int $timestamp, string $secret = self::SECRET): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $payload, $secret));
    }
}
