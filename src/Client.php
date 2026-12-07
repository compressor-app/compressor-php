<?php

declare(strict_types=1);

namespace Compressor;

use Compressor\Exception\ApiException;
use Compressor\Exception\CompressorException;
use Compressor\Exception\JobFailedException;
use Compressor\Exception\WaitTimeoutException;
use Compressor\Internal\Json;
use Compressor\Internal\SystemClock;
use Compressor\Internal\Transport;
use Compressor\Service\AccountService;
use Compressor\Service\JobsService;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Client for the Compressor API.
 *
 *     $client = new Compressor\Client(apiKey: 'your-api-key');
 *     $job = $client->upload('photo.jpg', ['image' => ['compression' => 'ultra']]);
 *     $job->download('photo.min.jpg');
 *
 * @phpstan-import-type ProcessingOptions from Options
 * @phpstan-import-type FetchOptions from Options
 * @phpstan-import-type RequestOptions from Options
 * @phpstan-import-type UploadRequestOptions from Options
 */
final class Client
{
    public const VERSION = '0.1.0'; // x-release-please-version
    public const DEFAULT_BASE_URL = 'https://api.compressor.app';
    public const DEFAULT_MAX_RETRIES = 2;

    /** Read and wait for jobs: `$client->jobs->get($id)`, `$client->jobs->wait($id)`. */
    public readonly JobsService $jobs;

    /** The account behind the API key: `$client->account->get()`. */
    public readonly AccountService $account;

    private readonly Transport $transport;

    /**
     * @param string|null          $apiKey     The API key. Defaults to the environment variable `COMPRESSOR_API_KEY`.
     * @param string|null          $baseUrl    The base URL of the API. Defaults to `https://api.compressor.app`.
     * @param int|float|null       $timeout    Timeout of a single HTTP request in seconds. By default 630 seconds
     *                                         for `upload()` and `fetch()` and 30 seconds for everything else;
     *                                         a value given here replaces both.
     * @param int                  $maxRetries How many times a failed request is retried. 2 by default.
     * @param ClientInterface|null $httpClient A Guzzle client to send requests with, for example to set a proxy.
     * @param Clock|null           $clock      Time source for retry delays and polling. Meant for tests.
     *
     * @throws CompressorException       When no API key is given and `COMPRESSOR_API_KEY` is not set.
     * @throws \InvalidArgumentException When an argument is out of range.
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        int|float|null $timeout = null,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        ?ClientInterface $httpClient = null,
        ?Clock $clock = null,
    ) {
        if ($apiKey === null || $apiKey === '') {
            $env = getenv('COMPRESSOR_API_KEY');
            if (!is_string($env) || $env === '') {
                $env = $_ENV['COMPRESSOR_API_KEY'] ?? $_SERVER['COMPRESSOR_API_KEY'] ?? null;
            }
            $apiKey = is_string($env) ? $env : null;
        }
        if ($apiKey === null || $apiKey === '') {
            throw new CompressorException(
                'No API key. Pass one with new Compressor\Client(apiKey: \'...\') '
                . 'or set the COMPRESSOR_API_KEY environment variable.',
            );
        }
        if ($timeout !== null && $timeout <= 0) {
            throw new \InvalidArgumentException('The timeout must be a positive number of seconds.');
        }
        if ($maxRetries < 0) {
            throw new \InvalidArgumentException('maxRetries must be 0 or more.');
        }

        $baseUrl = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');
        if ($baseUrl === '') {
            throw new \InvalidArgumentException('The base URL is empty.');
        }

        $this->transport = new Transport(
            $apiKey,
            $baseUrl,
            $timeout === null ? null : (float) $timeout,
            $maxRetries,
            $httpClient ?? new GuzzleClient(),
            $clock ?? new SystemClock(),
        );
        $this->jobs = new JobsService($this->transport);
        $this->account = new AccountService($this->transport);
    }

    /**
     * Uploads a file and processes it.
     *
     * Returns the completed job, unless `$options` sets `async` or a
     * `webhook`: then the `enqueued` job is returned at once. When the API
     * turns a request asynchronous by itself (files over 32 MB, or a job that
     * runs longer than 10 minutes), the client polls until the job is done.
     *
     * A string is always read as a path. To upload bytes that are already in
     * memory, pass `FileInput::fromBytes($bytes, 'name.jpg')`.
     *
     * @param string|resource|StreamInterface|FileInput $file           A path, a stream resource, a PSR-7 stream
     *                                                                  or a FileInput.
     * @param ProcessingOptions                         $options        The processing options, in the API's own shape.
     * @param UploadRequestOptions                      $requestOptions `filename` overrides the file name sent;
     *                                                                  `idempotencyKey`, `timeout` and `maxRetries`
     *                                                                  apply to this call only.
     *
     * @throws \InvalidArgumentException When the file does not exist or an argument is invalid.
     * @throws JobFailedException        When the job failed.
     * @throws WaitTimeoutException      When the job did not finish while the client was polling.
     * @throws CompressorException
     */
    public function upload(mixed $file, array $options = [], array $requestOptions = []): Job
    {
        $input = FileInput::from($file);

        $filename = $requestOptions['filename'] ?? null;
        if ($filename !== null && (!is_string($filename) || $filename === '')) {
            throw new \InvalidArgumentException('The "filename" request option must be a non-empty string.');
        }
        $filename ??= $input->filename();

        $data = Json::encodeObject($options);

        $body = static fn (): array => [
            'multipart' => [
                [
                    'name' => 'file',
                    'contents' => $input->open(),
                    'filename' => $filename,
                    'headers' => ['Content-Type' => 'application/octet-stream'],
                ],
                [
                    'name' => 'data',
                    'contents' => $data,
                    'headers' => ['Content-Type' => 'application/json'],
                ],
            ],
        ];

        return $this->submit('/v1/upload', $body, $options, $requestOptions, $input->isReplayable());
    }

    /**
     * Processes a file that Compressor downloads from a public URL.
     *
     * Waits for the result in the same way as `upload()`.
     *
     * @param string         $url            The public http or https URL of the file.
     * @param FetchOptions   $options        The processing options, in the API's own shape. `headers` are
     *                                       sent to the origin when the file is downloaded.
     * @param RequestOptions $requestOptions `idempotencyKey`, `timeout` and `maxRetries` for this call only.
     *
     * @throws \InvalidArgumentException When the URL is empty or an argument is invalid.
     * @throws JobFailedException        When the job failed.
     * @throws WaitTimeoutException      When the job did not finish while the client was polling.
     * @throws CompressorException
     */
    public function fetch(string $url, array $options = [], array $requestOptions = []): Job
    {
        if (trim($url) === '') {
            throw new \InvalidArgumentException('The URL is empty.');
        }

        // Guzzle encodes the object and sets Content-Type: application/json.
        $payload = Json::toObject(['url' => $url] + $options);

        $body = static fn (): array => ['json' => $payload];

        return $this->submit('/v1/fetch', $body, $options, $requestOptions, true);
    }

    /**
     * @param callable(): array<string, mixed> $body
     * @param array<string, mixed>             $options
     * @param array{timeout?: int|float, maxRetries?: int, idempotencyKey?: string, ...} $requestOptions
     */
    private function submit(string $path, callable $body, array $options, array $requestOptions, bool $replayable): Job
    {
        $async = ($options['async'] ?? false) === true || isset($options['webhook']);

        try {
            $response = $this->transport->api('POST', $path, $body, $requestOptions, true, $replayable);
        } catch (ApiException $e) {
            // The synchronous wait ran out, but the job is still running: the error's id is the job id.
            if (!$async && $e->status === 504 && $e->errorCode === 'job_timeout' && $e->requestId !== null) {
                return $this->jobs->wait($e->requestId);
            }

            throw $e;
        }

        $job = Job::fromArray(
            Json::decodeResponse($response),
            $this->transport,
            $response->getStatusCode() === 202 ? Job::STATUS_ENQUEUED : Job::STATUS_COMPLETED,
        );

        if (!$async && ($job->status === Job::STATUS_ENQUEUED || $job->status === Job::STATUS_PROCESSING)) {
            return $this->jobs->wait($job->id);
        }

        return $job;
    }
}
