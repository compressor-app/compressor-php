# Compressor PHP SDK

[![Packagist](https://img.shields.io/packagist/v/compressor-app/compressor-php.svg)](https://packagist.org/packages/compressor-app/compressor-php) [![CI](https://github.com/compressor-app/compressor-php/actions/workflows/ci.yml/badge.svg)](https://github.com/compressor-app/compressor-php/actions/workflows/ci.yml) [![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

> **Try Compressor free.** Every account starts with 200 MB of compression and full API access. No credit card needed. [Create a free account](https://app.compressor.app/signup?utm_source=github&utm_medium=readme&utm_campaign=compressor-php)

The official PHP SDK for the [Compressor API](https://compressor.app/docs/api/getting-started).
Compress, convert and resize images, video, audio, documents and other files.

[Overview and recipes](https://compressor.app/integrations/php) · [Documentation](https://compressor.app/docs/api/getting-started) · [SDK guide](https://compressor.app/docs/api/sdks) · [OpenAPI description](https://compressor.app/openapi.yaml) · [API keys](https://app.compressor.app) · [Help](https://compressor.app/help)

## Requirements

- PHP 8.1 or newer, with the `json` extension
- [Guzzle](https://docs.guzzlephp.org) 7 or 8 (installed by Composer)

## Install

```bash
composer require compressor-app/compressor-php
```

## Quick start

```php
<?php

require 'vendor/autoload.php';

$client = new Compressor\Client(apiKey: 'your-api-key');

$job = $client->upload('photo.jpg', ['image' => ['compression' => 'ultra']]);

echo $job->output['size'];   // size of the compressed file in bytes
echo $job->savedPercent;     // for example 56.3

$job->download('photo.min.jpg');
```

The API key can also come from the environment variable `COMPRESSOR_API_KEY`:

```php
$client = new Compressor\Client();
```

## Upload a file

`upload($file, $options = [], $requestOptions = [])` returns a `Compressor\Job`.

`$file` is one of:

| Value | Meaning |
| --- | --- |
| `string` | A path on disk. A string is always read as a path, never as content. |
| stream resource | An open handle, such as `fopen('photo.jpg', 'rb')`. Read from its current position; not closed. |
| `Psr\Http\Message\StreamInterface` | A PSR-7 stream. Read from its current position. |
| `Compressor\FileInput` | `FileInput::fromBytes($bytes, 'photo.jpg')` for content that is already in memory. `fromPath()` and `fromStream()` also exist. |

```php
use Compressor\FileInput;

// Path
$job = $client->upload('/path/to/photo.jpg');

// Stream
$job = $client->upload(fopen('/path/to/video.mp4', 'rb'));

// Bytes in memory
$job = $client->upload(FileInput::fromBytes($bytes, 'photo.jpg'));

// Send a different file name
$job = $client->upload('/tmp/php8xK2a', [], ['filename' => 'photo.jpg']);
```

### Options

Options are plain arrays in the API's own shape, with the API's own names. See the
[API documentation](https://compressor.app/docs/api/getting-started) for every setting.

```php
$job = $client->upload('photo.png', [
    'image' => [
        'compression' => 'high',
        'resize' => ['mode' => 'cover', 'width' => 640, 'height' => 480, 'gravity' => 'top'],
        'output' => ['format' => 'webp'],
    ],
]);

$job = $client->upload('clip.mov', [
    'video' => ['output' => ['format' => 'webm', 'codec' => 'vp9']],
]);

// Write the result to your own storage through a storage connector
$job = $client->upload('report.docx', [
    'document' => ['output' => ['format' => 'pdf']],
    'store' => ['id' => 'Xk29fLq8Zt', 'bucket' => 'my-bucket', 'region' => 'eu-central-1', 'path' => 'reports/report.pdf'],
]);
```

The top-level keys are `image`, `video`, `audio`, `document`, `store`, `webhook` and `async`.
The array shapes are declared in PHPDoc (`Compressor\Options`), so PHPStan, Psalm and IDEs
can check them.

## Fetch a file by URL

`fetch($url, $options = [], $requestOptions = [])` lets Compressor download the file.
It takes the same options as `upload()`, plus `headers`, which are sent to the origin.

```php
$job = $client->fetch('https://www.example.com/image.png', [
    'headers' => ['x-api-token' => 'abc123'],
    'image' => ['output' => ['format' => 'avif']],
]);
```

## The job

| Property | Type | |
| --- | --- | --- |
| `$job->id` | `string` | The job ID. |
| `$job->status` | `string` | `enqueued`, `processing`, `completed` or `failed`. |
| `$job->url` | `?string` | Where the processed file can be downloaded. Works for 2 hours unless `store` was used. |
| `$job->input`, `$job->output` | `?array` | `name`, `type`, `format`, `mime`, `size`, `sha1`. |
| `$job->error` | `?array` | `code` and `message` of a failed job. |
| `$job->savedBytes` | `?int` | `input.size - output.size`. Null unless completed. |
| `$job->savedPercent` | `?float` | Saved share of the input size, one decimal. Null unless completed. |
| `$job->raw` | `array` | The job exactly as the API returned it. |

```php
$job->download('/path/to/output.jpg');  // streams the file to disk, returns the path
$bytes = $job->contents();              // the file in memory
```

Both need a completed job and throw a `CompressorException` otherwise. The download sends no API key.

## Asynchronous jobs and webhooks

`upload()` and `fetch()` return a finished job by default. The API processes a request in the
background when it sets `async`, has a `webhook`, or the file is larger than 32 MB.

- If you set `'async' => true` or a `webhook`, the call returns at once with an `enqueued` job.
- Otherwise the SDK waits for you: when the API answers `202` (large file) or `504 job_timeout`
  (a job that runs longer than 10 minutes), it polls until the job is done and returns the completed job.

```php
$job = $client->upload('movie.mp4', ['async' => true]);
echo $job->status;                       // "enqueued"

$job = $client->jobs->get($job->id);     // the current state; never throws for a failed job
$job = $client->jobs->wait($job->id);    // polls until completed
$job = $client->jobs->wait($job->id, interval: 2, timeout: 120);
```

`jobs->wait()` polls after 1 second at first and backs off to one poll every 5 seconds
(or uses the fixed `interval` you give). After `timeout` seconds (15 minutes by default) it throws
`WaitTimeoutException`; the job keeps running and can be waited for again. A failed job throws
`JobFailedException`.

### Webhooks

```php
$client->fetch('https://www.example.com/movie.mp4', [
    'webhook' => ['url' => 'https://example.com/webhooks/compressor'],
]);
```

Verify each delivery with the webhook signing secret of your account (Webhooks page of the
dashboard). `Webhook::verify()` needs no client and no API key. Pass the raw request body,
exactly as received.

```php
use Compressor\Exception\WebhookVerificationException;
use Compressor\Webhook;

$payload = file_get_contents('php://input');
$signature = $_SERVER['HTTP_COMPRESSOR_SIGNATURE'] ?? '';

try {
    $job = Webhook::verify($payload, $signature, getenv('COMPRESSOR_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400);
    exit;
}

if ($job->status === 'completed') {
    $job->download('/data/' . $job->output['name']);
} else {
    error_log("Job {$job->id} failed: {$job->error['message']}");
}

http_response_code(204);
```

`verify()` rejects a malformed header, a wrong signature and a timestamp that is more than
`$tolerance` seconds (300 by default, the fourth argument) away from the current time. The same
delivery can arrive more than once; use the `Compressor-Delivery` header or the job ID to ignore
duplicates.

## Account

```php
$account = $client->account->get();

$account->account['max_file_size'];   // largest file the plan accepts, in bytes (or null)
$account->key['name'];
$account->quota['remaining'] ?? null; // quota is null for accounts billed by usage
```

## Errors

A call returns a value or throws. Every exception extends `Compressor\Exception\CompressorException`.

```php
use Compressor\Exception\ApiException;
use Compressor\Exception\ConnectionException;
use Compressor\Exception\RateLimitException;
use Compressor\Exception\ValidationException;

try {
    $job = $client->upload('photo.jpg', ['image' => ['resize' => ['mode' => 'cover', 'width' => 640]]]);
} catch (ValidationException $e) {
    foreach ($e->errors as $error) {
        echo "{$error['field']}: {$error['message']}\n";
    }
} catch (RateLimitException $e) {
    echo "Retry in {$e->retryAfter} seconds\n";
} catch (ApiException $e) {
    echo "{$e->status} {$e->errorCode}: {$e->getMessage()} (request {$e->requestId})\n";
} catch (ConnectionException $e) {
    echo "Network problem: {$e->getMessage()}\n";
}
```

`ApiException` has `status` (HTTP status), `errorCode` (the stable `code` of the API, such as
`validation_failed`), `getMessage()`, `requestId` and `body` (the decoded error body). Branch on
`errorCode`, not on the message.

| Exception | When |
| --- | --- |
| `BadRequestException` | 400 |
| `AuthenticationException` | 401 |
| `QuotaExceededException` | 402 |
| `PermissionDeniedException` | 403 |
| `NotFoundException` | 404 |
| `ConflictException` | 409 |
| `FileTooLargeException` | 413 |
| `UnsupportedMediaException` | 415 |
| `UnprocessableEntityException` | 422 |
| `ValidationException` (extends `UnprocessableEntityException`) | 422 with the code `validation_failed`; has `errors` |
| `RateLimitException` | 429; has `retryAfter` (seconds, or null) |
| `InternalServerException` | 500 and above |
| `ApiException` | any other status |
| `ConnectionException` | the API could not be reached |
| `TimeoutException` (extends `ConnectionException`) | the request timed out |
| `JobFailedException` | the job failed; has `job` and `errorCode` |
| `WaitTimeoutException` | `jobs->wait()` gave up; has `jobId` |
| `WebhookVerificationException` | a webhook delivery could not be verified |

Wrong arguments (a file that does not exist, an empty URL) throw PHP's `InvalidArgumentException`.
A missing API key throws `CompressorException` when the client is constructed.

### Naming compared with the other Compressor SDKs

The Node and Python SDKs name their errors `...Error`. PHP convention is `...Exception`, so:

| Other SDKs | PHP |
| --- | --- |
| `CompressorError` | `CompressorException` |
| `APIError` | `ApiException` |
| `BadRequestError`, `AuthenticationError`, `QuotaExceededError`, `PermissionDeniedError`, `NotFoundError`, `ConflictError`, `FileTooLargeError`, `UnsupportedMediaError`, `UnprocessableEntityError`, `ValidationError`, `RateLimitError` | the same names ending in `Exception` |
| `InternalServerError` | `InternalServerException` |
| `ConnectionError` | `ConnectionException` |
| `TimeoutError` | `TimeoutException` |
| `JobFailedError` | `JobFailedException` |
| `WaitTimeoutError` | `WaitTimeoutException` |
| `WebhookVerificationError` | `WebhookVerificationException` |

The hierarchy is the same. One property differs: the API error code is `errorCode`, not `code`,
because every PHP exception already has an integer `getCode()`. For an `ApiException`, `getCode()`
returns the HTTP status.

## Retries, timeouts and idempotency

**Retries.** A request is retried up to `maxRetries` times (2 by default) after a network error,
a timeout, or HTTP 408, 409, 429, 500, 502 or 503. Other 4xx responses are never retried, and
neither is 504 (see above: it is polled). The delay is 0.5 s, 1 s, 2 s and so on, up to 8 s, with
jitter. For 409 and 429 the `Retry-After` header is used when present; when it asks for more than 60 seconds the
exception is thrown at once. An upload from a stream that cannot seek is not retried,
because it cannot be read twice.

**Timeouts.** One HTTP request may take 630 seconds for `upload()` and `fetch()` (the API can hold
a synchronous request for 10 minutes) and 30 seconds for everything else. A `timeout` given to the
client replaces both.

**Idempotency.** Every `upload()` and `fetch()` sends an `Idempotency-Key` header: yours, or a
UUID generated once per call and reused on each retry of that call. A request repeated with the
same key within 24 hours returns the first response and does not run or bill a second job.

All three can be set per call:

```php
$job = $client->fetch('https://www.example.com/image.png', [], [
    'idempotencyKey' => 'order-1234',   // 1 to 255 characters
    'timeout' => 120,                   // seconds
    'maxRetries' => 0,
]);
```

## Configuration

```php
$client = new Compressor\Client(
    apiKey: 'your-api-key',                  // default: the COMPRESSOR_API_KEY environment variable
    baseUrl: 'https://api.compressor.app',   // default
    timeout: 60,                             // seconds; default 630 for upload/fetch, 30 otherwise
    maxRetries: 2,                           // default
    httpClient: new GuzzleHttp\Client(['proxy' => 'http://localhost:8125']),
);
```

`httpClient` takes any `GuzzleHttp\ClientInterface`, for a proxy, custom TLS settings or
middleware. The SDK sets the URL, headers, timeout and body of each request itself.

`clock` (a `Compressor\Clock`) replaces the time source used for retry delays and polling. It is
there for tests, so that they do not really sleep.

## Development

PHP does not have to be installed; Docker is enough.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 install
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpunit
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpstan analyse
docker run --rm -v "$PWD":/app -w /app php:8.3-cli vendor/bin/phpcs
```

The tests run offline against Guzzle's `MockHandler`.

## API documentation

The SDK follows the API one to one, so the API documentation is also the reference for every option:

| Topic | Page |
| --- | --- |
| Uploading a file | [File Upload](https://compressor.app/docs/api/requests/file-upload) |
| Processing a file from a URL | [File Fetch](https://compressor.app/docs/api/requests/file-fetch) |
| Results and errors | [Response Format](https://compressor.app/docs/api/responses/response-format) |
| Background jobs | [Async Processing](https://compressor.app/docs/api/async-workflows/async-processing), [Polling](https://compressor.app/docs/api/async-workflows/polling) |
| Webhooks and signatures | [Webhooks](https://compressor.app/docs/api/async-workflows/webhooks) |
| Images, video, audio, documents | [Images](https://compressor.app/docs/api/processing/images), [Video](https://compressor.app/docs/api/processing/video), [Audio](https://compressor.app/docs/api/processing/audio), [Documents](https://compressor.app/docs/api/processing/documents) |
| Saving results to your own bucket | [External Storage](https://compressor.app/docs/api/storage) |

## Laravel

Laravel applications have a package of their own, built on this SDK: [compressor-laravel](https://github.com/compressor-app/compressor-laravel). It adds a facade, compression of files on filesystem disks, queued jobs, a webhook route with events and a testing fake.

## Other SDKs

- [Node.js / TypeScript](https://github.com/compressor-app/compressor-node)
- [Python](https://github.com/compressor-app/compressor-python)
- [Go](https://github.com/compressor-app/compressor-go)
- [Ruby](https://github.com/compressor-app/compressor-ruby)

Any other language can call the API directly; see the [documentation](https://compressor.app/docs/api/getting-started) or generate a client from the [OpenAPI description](https://compressor.app/openapi.yaml).

## Support

Questions and bug reports are welcome in this repository's issues, or through the [Help Center](https://compressor.app/help). When reporting a failed request, include the request ID from the error.

To report a security problem, see [SECURITY.md](https://github.com/compressor-app/compressor-php/blob/main/SECURITY.md).

## License

MIT. See [LICENSE](LICENSE).
