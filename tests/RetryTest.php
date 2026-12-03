<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Exception\ApiException;
use Compressor\Exception\ConnectionException;
use Compressor\Exception\InternalServerException;
use Compressor\Exception\UnprocessableEntityException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;

final class RetryTest extends TestCase
{
    public function testRetriesOn503WithTheSameIdempotencyKey(): void
    {
        $client = $this->client([self::error(503, 'internal_error'), self::json(200, self::resultBody())]);
        $job = $client->upload(self::fixture());

        self::assertSame('completed', $job->status);
        self::assertCount(2, $this->history);

        $first = $this->request(0)->getHeaderLine('Idempotency-Key');
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $first,
        );
        self::assertSame($first, $this->request(1)->getHeaderLine('Idempotency-Key'));

        self::assertCount(1, $this->clock->sleeps);
        self::assertGreaterThanOrEqual(0.375, $this->clock->sleeps[0]);
        self::assertLessThanOrEqual(0.5, $this->clock->sleeps[0]);
    }

    public function testEachCallGetsItsOwnIdempotencyKey(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), self::json(200, self::resultBody())]);
        $client->fetch('https://www.example.com/a.jpg');
        $client->fetch('https://www.example.com/a.jpg');

        self::assertNotSame(
            $this->request(0)->getHeaderLine('Idempotency-Key'),
            $this->request(1)->getHeaderLine('Idempotency-Key'),
        );
    }

    public function testCallerIdempotencyKeyIsUsedOnEveryAttempt(): void
    {
        $client = $this->client([self::error(500, 'internal_error'), self::json(200, self::resultBody())]);
        $client->fetch('https://www.example.com/a.jpg', [], ['idempotencyKey' => 'order-42']);

        self::assertSame('order-42', $this->request(0)->getHeaderLine('Idempotency-Key'));
        self::assertSame('order-42', $this->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testInvalidIdempotencyKeyIsAnArgumentError(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        $client->fetch('https://www.example.com/a.jpg', [], ['idempotencyKey' => str_repeat('k', 256)]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function retryableStatuses(): iterable
    {
        foreach ([408, 409, 429, 500, 502, 503] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('retryableStatuses')]
    public function testRetryableStatuses(int $status): void
    {
        $client = $this->client([self::error($status, 'some_code'), self::json(200, self::resultBody())]);
        $client->fetch('https://www.example.com/a.jpg');

        self::assertCount(2, $this->history);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function finalStatuses(): iterable
    {
        foreach ([400, 401, 402, 403, 404, 413, 415, 422, 504] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('finalStatuses')]
    public function testStatusesThatAreNotRetried(int $status): void
    {
        $client = $this->client([self::error($status, 'some_code'), self::json(200, self::resultBody())]);

        try {
            $client->fetch('https://www.example.com/a.jpg');
            self::fail('Expected an exception.');
        } catch (ApiException $e) {
            self::assertSame($status, $e->status);
        }
        self::assertCount(1, $this->history);
    }

    public function testNoRetryOn422(): void
    {
        $client = $this->client([self::error(422, 'idempotency_key_reused'), self::json(200, self::resultBody())]);

        try {
            $client->fetch('https://www.example.com/a.jpg', [], ['idempotencyKey' => 'k']);
            self::fail('Expected an exception.');
        } catch (UnprocessableEntityException $e) {
            self::assertSame('idempotency_key_reused', $e->errorCode);
        }
        self::assertCount(1, $this->history);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $client = $this->client(array_fill(0, 3, self::error(503, 'internal_error')));

        try {
            $client->account->get();
            self::fail('Expected an exception.');
        } catch (InternalServerException) {
            self::assertCount(3, $this->history, 'one attempt plus two retries');
        }
        self::assertCount(2, $this->clock->sleeps);
        self::assertGreaterThanOrEqual(0.75, $this->clock->sleeps[1]);
        self::assertLessThanOrEqual(1.0, $this->clock->sleeps[1]);
    }

    public function testBackoffIsCappedAtEightSeconds(): void
    {
        $client = $this->client(array_fill(0, 8, self::error(503, 'internal_error')), maxRetries: 7);

        try {
            $client->account->get();
            self::fail('Expected an exception.');
        } catch (InternalServerException) {
            self::assertCount(7, $this->clock->sleeps);
            self::assertLessThanOrEqual(8.0, max([0.0, ...$this->clock->sleeps]));
            self::assertGreaterThanOrEqual(6.0, $this->clock->sleeps[6]);
        }
    }

    public function testRequestMaxRetriesOverridesTheClient(): void
    {
        $client = $this->client([self::error(503, 'internal_error'), self::json(200, self::resultBody())]);

        $this->expectException(InternalServerException::class);
        $client->fetch('https://www.example.com/a.jpg', [], ['maxRetries' => 0]);
    }

    public function testRetriesNetworkErrors(): void
    {
        $failure = new ConnectException('Connection refused', new Request('POST', 'https://api.test'));
        $client = $this->client([$failure, self::json(200, self::resultBody())]);
        $client->fetch('https://www.example.com/a.jpg');

        self::assertCount(2, $this->history);
        self::assertCount(1, $this->clock->sleeps);
    }

    public function testNetworkErrorAfterRetriesIsThrown(): void
    {
        $failure = new ConnectException('Connection refused', new Request('POST', 'https://api.test'));
        $client = $this->client([$failure, $failure, $failure]);

        $this->expectException(ConnectionException::class);
        $client->fetch('https://www.example.com/a.jpg');
    }

    public function testRetryAfterIsUsedFor409(): void
    {
        $client = $this->client([
            self::error(409, 'idempotency_in_progress', [], ['Retry-After' => '5']),
            self::json(200, self::resultBody()),
        ]);
        $job = $client->fetch('https://www.example.com/a.jpg', [], ['idempotencyKey' => 'order-42']);

        self::assertSame('completed', $job->status);
        self::assertCount(2, $this->history);
        self::assertSame([5.0], $this->clock->sleeps);
        self::assertSame('order-42', $this->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testLongRetryAfterOn409IsNotWaitedFor(): void
    {
        $client = $this->client([
            self::error(409, 'idempotency_in_progress', [], ['Retry-After' => '61']),
            self::json(200, self::resultBody()),
        ]);

        try {
            $client->fetch('https://www.example.com/a.jpg');
            self::fail('Expected an exception.');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status);
        }
        self::assertCount(1, $this->history);
        self::assertSame([], $this->clock->sleeps);
    }

    public function testRetryAfterIsUsedFor429(): void
    {
        $client = $this->client([
            self::error(429, 'rate_limit_exceeded', [], ['Retry-After' => '7']),
            self::json(200, self::resultBody()),
        ]);
        $client->fetch('https://www.example.com/a.jpg');

        self::assertSame([7.0], $this->clock->sleeps);
    }
}
