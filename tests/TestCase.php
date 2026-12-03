<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Client;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends BaseTestCase
{
    protected const JOB_ID = '38a8bb5e-7b50-4a22-a0a6-b9602fccb225';
    protected const RESULT_URL = 'https://api.compressor.app/d/1765712100/38a8bb5e-7b50-4a22-a0a6-b9602fccb225/image.jpeg';

    /** @var array<array-key, mixed> Filled by Guzzle's history middleware. */
    protected array $history = [];

    protected MockHandler $mock;

    protected FakeClock $clock;

    protected function setUp(): void
    {
        $this->history = [];
        $this->mock = new MockHandler();
        $this->clock = new FakeClock();
    }

    /**
     * @param list<mixed> $queue Responses or exceptions the mock handler returns, in order.
     */
    protected function client(array $queue = [], ?string $apiKey = 'test-key', int|float|null $timeout = null, int $maxRetries = 2): Client
    {
        $this->mock->append(...$queue);

        return new Client(
            apiKey: $apiKey,
            baseUrl: 'https://api.test/',
            timeout: $timeout,
            maxRetries: $maxRetries,
            httpClient: $this->httpClient(),
            clock: $this->clock,
        );
    }

    protected function httpClient(): GuzzleClient
    {
        $stack = HandlerStack::create($this->mock);
        /** @phpstan-ignore assign.propertyType (the middleware only ever appends arrays) */
        $stack->push(Middleware::history($this->history));

        return new GuzzleClient(['handler' => $stack]);
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    protected static function json(int $status, array $body, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed>  $extra
     * @param array<string, string> $headers
     */
    protected static function error(int $status, string $code, array $extra = [], array $headers = []): Response
    {
        return self::json($status, $extra + [
            'success' => false,
            'status' => $status,
            'code' => $code,
            'id' => '0c3a7bf4-9986-4f4a-bb72-155e9111c5de',
            'message' => 'Message for ' . $code,
        ], $headers + ['X-Request-Id' => '0c3a7bf4-9986-4f4a-bb72-155e9111c5de']);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function resultBody(bool $withStatus = false): array
    {
        $result = [
            'id' => self::JOB_ID,
            'url' => self::RESULT_URL,
            'input' => [
                'name' => 'image.jpg',
                'type' => 'image',
                'format' => 'jpeg',
                'mime' => 'image/jpeg',
                'size' => 588603,
                'sha1' => 'aad2a74bc3c322b2a1db120ed0d8804c1b23e9bb',
            ],
            'output' => [
                'name' => 'image.jpeg',
                'type' => 'image',
                'format' => 'jpeg',
                'mime' => 'image/jpeg',
                'size' => 257042,
                'sha1' => '0fa123704be4c84af340f3f6ede800ba254344c2',
            ],
        ];

        return $withStatus ? ['id' => self::JOB_ID, 'status' => 'completed'] + $result : $result;
    }

    protected static function failedJob(): Response
    {
        return self::json(200, [
            'id' => self::JOB_ID,
            'status' => 'failed',
            'error' => ['code' => 'processing_failed', 'message' => 'The file could not be processed.'],
        ]);
    }

    protected static function jobStatus(string $status): Response
    {
        return self::json(200, ['id' => self::JOB_ID, 'status' => $status]);
    }

    protected function request(int $index = 0): RequestInterface
    {
        self::assertArrayHasKey($index, $this->history, sprintf('Request #%d was never sent.', $index));
        $entry = $this->history[$index];
        self::assertIsArray($entry);
        $request = $entry['request'] ?? null;
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    /**
     * The Guzzle request options of a recorded request.
     *
     * @return array<string, mixed>
     */
    protected function sentOptions(int $index = 0): array
    {
        $entry = $this->history[$index] ?? null;
        self::assertIsArray($entry);
        $options = $entry['options'] ?? null;
        self::assertIsArray($options);

        /** @var array<string, mixed> $options */
        return $options;
    }

    /**
     * Splits a multipart/form-data request into its parts, keyed by field name.
     *
     * @return array<string, array{headers: array<string, string>, body: string, filename: string|null}>
     */
    protected static function multipart(RequestInterface $request): array
    {
        self::assertMatchesRegularExpression('#^multipart/form-data; boundary=#', $request->getHeaderLine('Content-Type'));
        $boundary = substr($request->getHeaderLine('Content-Type'), strlen('multipart/form-data; boundary='));

        $parts = [];
        foreach (explode('--' . $boundary, (string) $request->getBody()) as $chunk) {
            if (trim($chunk) === '' || trim($chunk) === '--') {
                continue;
            }
            [$rawHeaders, $body] = explode("\r\n\r\n", ltrim($chunk, "\r\n"), 2);
            $headers = [];
            foreach (explode("\r\n", $rawHeaders) as $line) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
            $disposition = $headers['content-disposition'] ?? '';
            if (preg_match('/ name="([^"]+)"/', $disposition, $name) !== 1) {
                self::fail('A multipart part has no name.');
            }
            $parts[$name[1]] = [
                'headers' => $headers,
                'body' => substr($body, 0, -2),
                'filename' => preg_match('/filename="([^"]*)"/', $disposition, $filename) === 1 ? $filename[1] : null,
            ];
        }

        return $parts;
    }

    protected static function fixture(): string
    {
        return __DIR__ . '/fixtures/pixel.png';
    }
}
