<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Exception\ApiException;
use Compressor\Exception\AuthenticationException;
use Compressor\Exception\BadRequestException;
use Compressor\Exception\CompressorException;
use Compressor\Exception\ConflictException;
use Compressor\Exception\ConnectionException;
use Compressor\Exception\FileTooLargeException;
use Compressor\Exception\InternalServerException;
use Compressor\Exception\NotFoundException;
use Compressor\Exception\PermissionDeniedException;
use Compressor\Exception\QuotaExceededException;
use Compressor\Exception\RateLimitException;
use Compressor\Exception\TimeoutException;
use Compressor\Exception\UnprocessableEntityException;
use Compressor\Exception\UnsupportedMediaException;
use Compressor\Exception\ValidationException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

final class ErrorsTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string, class-string<ApiException>}>
     */
    public static function statuses(): iterable
    {
        yield '400' => [400, 'invalid_json', BadRequestException::class];
        yield '401' => [401, 'invalid_api_key', AuthenticationException::class];
        yield '402' => [402, 'quota_exceeded', QuotaExceededException::class];
        yield '403' => [403, 'api_access_not_included', PermissionDeniedException::class];
        yield '404' => [404, 'job_not_found', NotFoundException::class];
        yield '409' => [409, 'idempotency_in_progress', ConflictException::class];
        yield '413' => [413, 'file_too_large', FileTooLargeException::class];
        yield '415' => [415, 'unsupported_format', UnsupportedMediaException::class];
        yield '422' => [422, 'processing_failed', UnprocessableEntityException::class];
        yield '422 validation' => [422, 'validation_failed', ValidationException::class];
        yield '429' => [429, 'rate_limit_exceeded', RateLimitException::class];
        yield '500' => [500, 'internal_error', InternalServerException::class];
        yield '503' => [503, 'internal_error', InternalServerException::class];
        yield '418 (unknown)' => [418, 'bad_request', ApiException::class];
    }

    /**
     * @param class-string<ApiException> $class
     */
    #[DataProvider('statuses')]
    public function testStatusMapping(int $status, string $code, string $class): void
    {
        $client = $this->client([self::error($status, $code)], maxRetries: 0);

        try {
            $client->fetch('https://www.example.com/a.jpg');
            self::fail('Expected an exception.');
        } catch (ApiException $e) {
            self::assertSame($class, $e::class);
            self::assertInstanceOf(CompressorException::class, $e);
            self::assertSame($status, $e->status);
            self::assertSame($status, $e->getCode());
            self::assertSame($code, $e->errorCode);
            self::assertSame('Message for ' . $code, $e->getMessage());
            self::assertSame('0c3a7bf4-9986-4f4a-bb72-155e9111c5de', $e->requestId);
            self::assertIsArray($e->body);
            self::assertFalse($e->body['success']);
        }
    }

    public function testValidationErrors(): void
    {
        $client = $this->client([self::error(422, 'validation_failed', ['errors' => [
            ['field' => 'image.resize', 'message' => 'Both width and height are required'],
            ['field' => 'image.quality', 'message' => 'Unknown parameter'],
        ]])]);

        try {
            $client->upload(self::fixture(), ['image' => ['resize' => ['mode' => 'cover']]]);
            self::fail('Expected an exception.');
        } catch (ValidationException $e) {
            self::assertInstanceOf(UnprocessableEntityException::class, $e);
            self::assertSame([
                ['field' => 'image.resize', 'message' => 'Both width and height are required'],
                ['field' => 'image.quality', 'message' => 'Unknown parameter'],
            ], $e->errors);
        }
        self::assertCount(1, $this->history, '422 is not retried');
        self::assertSame([], $this->clock->sleeps);
    }

    public function testRateLimitRetryAfter(): void
    {
        $client = $this->client([self::error(429, 'rate_limit_exceeded', [], ['Retry-After' => '778'])]);

        try {
            $client->account->get();
            self::fail('Expected an exception.');
        } catch (RateLimitException $e) {
            self::assertSame(778, $e->retryAfter);
        }
        self::assertCount(1, $this->history, 'a Retry-After above 60 seconds is not waited for');
        self::assertSame([], $this->clock->sleeps);
    }

    public function testRequestIdFallsBackToHeaderAndBodyMayBeText(): void
    {
        $client = $this->client([new Response(502, ['X-Request-Id' => 'req-1'], 'Bad Gateway')], maxRetries: 0);

        try {
            $client->account->get();
            self::fail('Expected an exception.');
        } catch (InternalServerException $e) {
            self::assertSame('req-1', $e->requestId);
            self::assertNull($e->errorCode);
            self::assertSame('Bad Gateway', $e->body);
            self::assertStringContainsString('502', $e->getMessage());
        }
    }

    public function testNetworkFailure(): void
    {
        $failure = new ConnectException('cURL error 6: Could not resolve host', new Request('GET', 'https://api.test'));
        $client = $this->client([$failure], maxRetries: 0);

        try {
            $client->account->get();
            self::fail('Expected an exception.');
        } catch (ConnectionException $e) {
            self::assertNotInstanceOf(TimeoutException::class, $e);
            self::assertSame($failure, $e->getPrevious());
        }
    }

    public function testTimeout(): void
    {
        $failure = new ConnectException(
            'cURL error 28: Operation timed out after 30001 milliseconds',
            new Request('GET', 'https://api.test'),
        );
        $client = $this->client([$failure], maxRetries: 0);

        $this->expectException(TimeoutException::class);
        $client->account->get();
    }

    /**
     * Guzzle 7 reports a timeout through the cURL error number, Guzzle 8
     * through the class of the exception. Neither needs the message.
     */
    public function testTimeoutIsRecognisedWithoutItsMessage(): void
    {
        $request = new Request('GET', 'https://api.test');

        if (class_exists(\GuzzleHttp\Exception\NetworkTimeoutException::class)) {
            $failure = new \GuzzleHttp\Exception\NetworkTimeoutException('The transfer stalled', $request);
        } else {
            // The fourth argument is the handler context of Guzzle 7.
            $failure = new ConnectException('The transfer stalled', $request, null, ['errno' => 28]);
        }

        $client = $this->client([$failure], maxRetries: 0);

        $this->expectException(TimeoutException::class);
        $client->account->get();
    }

    public function testInvalidJsonInASuccessfulResponse(): void
    {
        $client = $this->client([new Response(200, [], 'not json')]);

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('not a JSON object');
        $client->account->get();
    }
}
