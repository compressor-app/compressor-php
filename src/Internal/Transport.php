<?php

declare(strict_types=1);

namespace Compressor\Internal;

use Compressor\Client;
use Compressor\Clock;
use Compressor\Exception\ApiException;
use Compressor\Exception\CompressorException;
use Compressor\Exception\ConnectionException;
use Compressor\Exception\TimeoutException;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends requests: headers, timeouts, retries and error mapping.
 *
 * @internal
 */
final class Transport
{
    /** Default timeout of `upload` and `fetch`, and of result downloads, in seconds. */
    public const LONG_TIMEOUT = 630.0;

    /** Default timeout of every other call, in seconds. */
    public const SHORT_TIMEOUT = 30.0;

    private const RETRY_STATUSES = [408, 409, 429, 500, 502, 503];
    private const BASE_DELAY = 0.5;
    private const MAX_DELAY = 8.0;
    private const MAX_RETRY_AFTER = 60;

    public function __construct(
        private readonly ?string $apiKey,
        private readonly string $baseUrl,
        private readonly ?float $timeout,
        private readonly int $maxRetries,
        private readonly ClientInterface $http,
        private readonly Clock $clock,
    ) {
    }

    /**
     * A transport without an API key, for downloading results of jobs that
     * did not come from a client (webhook payloads).
     */
    public static function anonymous(): self
    {
        return new self(null, Client::DEFAULT_BASE_URL, null, Client::DEFAULT_MAX_RETRIES, new GuzzleClient(), new SystemClock());
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    /**
     * Sends a request to the API and returns the 2xx response.
     *
     * @param (callable(): array<string, mixed>)|null $body Returns the Guzzle body options
     *                                                      (`json`, `multipart`, ...). Called once per attempt.
     * @param array{timeout?: int|float, maxRetries?: int, idempotencyKey?: string, ...} $requestOptions
     *
     * @throws CompressorException
     */
    public function api(
        string $method,
        string $path,
        ?callable $body = null,
        array $requestOptions = [],
        bool $long = false,
        bool $replayable = true,
    ): ResponseInterface {
        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => self::userAgent(),
        ];
        if ($method === 'POST') {
            $headers['Idempotency-Key'] = self::idempotencyKey($requestOptions['idempotencyKey'] ?? null);
        }

        return $this->send(
            $method,
            $this->baseUrl . $path,
            $headers,
            $body,
            $this->resolveTimeout($requestOptions['timeout'] ?? null, $long),
            $replayable ? $this->resolveMaxRetries($requestOptions['maxRetries'] ?? null) : 0,
            false,
        );
    }

    /**
     * Downloads a result file. No API key is sent: result URLs are signed
     * storage links, or point at the caller's own storage.
     *
     * @throws CompressorException
     */
    public function download(string $url, bool $stream): ResponseInterface
    {
        return $this->send(
            'GET',
            $url,
            ['User-Agent' => self::userAgent()],
            null,
            $this->resolveTimeout(null, true),
            $this->maxRetries,
            $stream,
        );
    }

    public static function userAgent(): string
    {
        return sprintf('compressor-php/%s (php/%s)', Client::VERSION, PHP_VERSION);
    }

    /**
     * @param array<string, string>                   $headers
     * @param (callable(): array<string, mixed>)|null $body
     */
    private function send(
        string $method,
        string $url,
        array $headers,
        ?callable $body,
        float $timeout,
        int $maxRetries,
        bool $stream,
    ): ResponseInterface {
        $attempt = 0;

        while (true) {
            $options = $body !== null ? $body() : [];
            $options['headers'] = $headers;
            $options['timeout'] = $timeout;
            $options['http_errors'] = false;
            if ($stream) {
                $options['stream'] = true;
            }

            try {
                $response = $this->http->request($method, $url, $options);
            } catch (GuzzleException $e) {
                // With http_errors off Guzzle throws only when there is no usable
                // response. Guzzle 7 and 8 name these exceptions differently.
                $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
                if (!$response instanceof ResponseInterface) {
                    $error = self::connectionError($e, $timeout);
                    if ($attempt >= $maxRetries) {
                        throw $error;
                    }
                    $this->clock->sleep(self::backoff($attempt));
                    $attempt++;
                    continue;
                }
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $response;
            }

            $error = ApiException::fromResponse(
                $status,
                self::readBody($response),
                self::header($response, 'X-Request-Id'),
                self::header($response, 'Retry-After'),
            );

            if ($attempt >= $maxRetries || !in_array($status, self::RETRY_STATUSES, true)) {
                throw $error;
            }

            $delay = self::backoff($attempt);
            if ($status === 409 || $status === 429) {
                $retryAfter = trim($response->getHeaderLine('Retry-After'));
                if (ctype_digit($retryAfter)) {
                    if ((int) $retryAfter > self::MAX_RETRY_AFTER) {
                        throw $error;
                    }
                    $delay = (float) $retryAfter;
                }
            }

            $this->clock->sleep($delay);
            $attempt++;
        }
    }

    private function resolveTimeout(mixed $perRequest, bool $long): float
    {
        if ($perRequest !== null) {
            if ((!is_int($perRequest) && !is_float($perRequest)) || $perRequest <= 0) {
                throw new \InvalidArgumentException('The "timeout" request option must be a positive number of seconds.');
            }

            return (float) $perRequest;
        }

        return $this->timeout ?? ($long ? self::LONG_TIMEOUT : self::SHORT_TIMEOUT);
    }

    private function resolveMaxRetries(mixed $perRequest): int
    {
        if ($perRequest === null) {
            return $this->maxRetries;
        }
        if (!is_int($perRequest) || $perRequest < 0) {
            throw new \InvalidArgumentException('The "maxRetries" request option must be an integer of 0 or more.');
        }

        return $perRequest;
    }

    private static function idempotencyKey(mixed $key): string
    {
        if ($key === null) {
            return self::uuid4();
        }
        if (!is_string($key) || $key === '' || strlen($key) > 255) {
            throw new \InvalidArgumentException('The "idempotencyKey" request option must be a string of 1 to 255 characters.');
        }

        return $key;
    }

    private static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * 0.5 s, 1 s, 2 s, ... capped at 8 s, shortened by up to 25% of jitter.
     */
    private static function backoff(int $attempt): float
    {
        $delay = min(self::MAX_DELAY, self::BASE_DELAY * (2 ** $attempt));

        return $delay * (1 - 0.25 * (mt_rand() / mt_getrandmax()));
    }

    private static function connectionError(GuzzleException $e, float $timeout): ConnectionException
    {
        // Guzzle 7 carries the cURL error number; 28 is CURLE_OPERATION_TIMEDOUT.
        $context = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : null;
        $errno = is_array($context) ? ($context['errno'] ?? null) : null;

        // Guzzle 8 has exception classes for timeouts instead.
        $timedOut = $errno === 28
            || str_ends_with($e::class, 'TimeoutException')
            || stripos($e->getMessage(), 'timed out') !== false;

        if ($timedOut) {
            return new TimeoutException(sprintf('The request timed out after %s seconds.', $timeout + 0), $e);
        }

        return new ConnectionException('Could not reach the Compressor API: ' . $e->getMessage(), $e);
    }

    private static function readBody(ResponseInterface $response): string
    {
        try {
            return (string) $response->getBody();
        } catch (\RuntimeException) {
            return '';
        }
    }

    private static function header(ResponseInterface $response, string $name): ?string
    {
        $value = $response->getHeaderLine($name);

        return $value === '' ? null : $value;
    }
}
