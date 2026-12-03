<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Exception\InternalServerException;
use Compressor\Exception\JobFailedException;
use Compressor\FileInput;
use Compressor\Job;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

final class UploadTest extends TestCase
{
    public function testMultipartShape(): void
    {
        $client = $this->client([self::json(200, self::resultBody())]);
        $client->upload(self::fixture(), ['image' => ['compression' => 'high', 'resize' => ['width' => 640]]]);

        $request = $this->request();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test/v1/upload', (string) $request->getUri());

        $parts = self::multipart($request);
        self::assertSame(['file', 'data'], array_keys($parts));

        self::assertSame('pixel.png', $parts['file']['filename']);
        self::assertSame('application/octet-stream', $parts['file']['headers']['content-type']);
        self::assertSame(file_get_contents(self::fixture()), $parts['file']['body']);

        self::assertNull($parts['data']['filename']);
        self::assertSame('application/json', $parts['data']['headers']['content-type']);
        self::assertSame(
            ['image' => ['compression' => 'high', 'resize' => ['width' => 640]]],
            json_decode($parts['data']['body'], true),
        );
    }

    public function testEmptyOptionsAreAJsonObject(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), self::json(200, self::resultBody())]);
        $client->upload(self::fixture());
        $client->upload(self::fixture(), ['image' => []]);

        self::assertSame('{}', self::multipart($this->request(0))['data']['body']);
        self::assertSame('{"image":{}}', self::multipart($this->request(1))['data']['body']);
    }

    public function testFilenameOverride(): void
    {
        $client = $this->client([self::json(200, self::resultBody())]);
        $client->upload(self::fixture(), [], ['filename' => 'renamed.png']);

        self::assertSame('renamed.png', self::multipart($this->request())['file']['filename']);
    }

    public function testUploadFromResource(): void
    {
        $handle = fopen(self::fixture(), 'rb');
        self::assertIsResource($handle);

        $client = $this->client([self::json(200, self::resultBody())]);
        // Kept in a variable so the recorded request body can still be read below.
        $input = FileInput::fromStream($handle);
        $client->upload($input);

        $part = self::multipart($this->request())['file'];
        self::assertSame('pixel.png', $part['filename']);
        self::assertSame(file_get_contents(self::fixture()), $part['body']);
        unset($input);
        $this->history = [];
        self::assertSame('stream', get_resource_type($handle), 'the caller\'s handle stays open');
        fclose($handle);
    }

    public function testUploadFromPsr7Stream(): void
    {
        $client = $this->client([self::json(200, self::resultBody())]);
        $client->upload(Utils::streamFor('stream-bytes'), [], ['filename' => 'a.bin']);

        $part = self::multipart($this->request())['file'];
        self::assertSame('a.bin', $part['filename']);
        self::assertSame('stream-bytes', $part['body']);
    }

    public function testUploadFromBytes(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), self::json(200, self::resultBody())]);
        $client->upload(FileInput::fromBytes("\x89PNG raw", 'raw.png'));
        $client->upload(FileInput::fromBytes('x'));

        self::assertSame('raw.png', self::multipart($this->request(0))['file']['filename']);
        self::assertSame("\x89PNG raw", self::multipart($this->request(0))['file']['body']);
        self::assertSame('file', self::multipart($this->request(1))['file']['filename']);
    }

    public function testMissingFileIsAnArgumentError(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');
        $client->upload(__DIR__ . '/fixtures/nope.png');
    }

    public function testUnsupportedFileTypeIsAnArgumentError(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        /** @phpstan-ignore argument.type */
        $client->upload(42);
    }

    public function testCompletedResult(): void
    {
        $client = $this->client([self::json(200, self::resultBody())]);
        $job = $client->upload(self::fixture());

        self::assertSame(self::JOB_ID, $job->id);
        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame(self::RESULT_URL, $job->url);
        self::assertNotNull($job->input);
        self::assertNotNull($job->output);
        self::assertSame(588603, $job->input['size']);
        self::assertSame('0fa123704be4c84af340f3f6ede800ba254344c2', $job->output['sha1']);
        self::assertNull($job->error);
        self::assertSame(331561, $job->savedBytes);
        self::assertSame(56.3, $job->savedPercent);
        self::assertSame(self::resultBody(), $job->raw);
        self::assertCount(1, $this->history);
        self::assertSame([], $this->clock->sleeps);
    }

    public function testAsyncJobIsReturnedAsIs(): void
    {
        $client = $this->client([self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued'])]);
        $job = $client->upload(self::fixture(), ['async' => true]);

        self::assertSame(Job::STATUS_ENQUEUED, $job->status);
        self::assertNull($job->url);
        self::assertNull($job->savedBytes);
        self::assertNull($job->savedPercent);
        self::assertCount(1, $this->history);
        self::assertSame('{"async":true}', self::multipart($this->request())['data']['body']);
    }

    public function testWebhookJobIsReturnedAsIs(): void
    {
        $client = $this->client([self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued'])]);
        $job = $client->upload(self::fixture(), ['webhook' => ['url' => 'https://example.com/hook']]);

        self::assertSame(Job::STATUS_ENQUEUED, $job->status);
        self::assertCount(1, $this->history);
    }

    public function testUnrequested202IsPolledToCompletion(): void
    {
        $client = $this->client([
            self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued']),
            self::jobStatus('enqueued'),
            self::jobStatus('processing'),
            self::json(200, self::resultBody(true)),
        ]);
        $job = $client->upload(self::fixture());

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame(331561, $job->savedBytes);
        self::assertCount(4, $this->history);
        self::assertSame('GET', $this->request(1)->getMethod());
        self::assertSame('https://api.test/v1/jobs/' . self::JOB_ID, (string) $this->request(3)->getUri());
        self::assertSame([1.0, 1.5, 2.25], $this->clock->sleeps);
    }

    public function testJobTimeoutIsPolled(): void
    {
        $client = $this->client([
            self::error(504, 'job_timeout', ['id' => self::JOB_ID]),
            self::jobStatus('processing'),
            self::json(200, self::resultBody(true)),
        ]);
        $job = $client->upload(self::fixture());

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertCount(3, $this->history, '504 is polled, not retried');
        self::assertSame('https://api.test/v1/jobs/' . self::JOB_ID, (string) $this->request(1)->getUri());
    }

    public function testOther504IsNotPolledAndNotRetried(): void
    {
        $client = $this->client([new Response(504, [], '<html>Gateway Timeout</html>')]);

        try {
            $client->upload(self::fixture());
            self::fail('Expected an exception.');
        } catch (InternalServerException $e) {
            self::assertSame(504, $e->status);
            self::assertNull($e->errorCode);
            self::assertSame('<html>Gateway Timeout</html>', $e->body);
        }
        self::assertCount(1, $this->history);
    }

    public function testFailedJobThrows(): void
    {
        $client = $this->client([
            self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued']),
            self::failedJob(),
        ]);

        try {
            $client->upload(self::fixture());
            self::fail('Expected an exception.');
        } catch (JobFailedException $e) {
            self::assertSame('processing_failed', $e->errorCode);
            self::assertSame('The file could not be processed.', $e->getMessage());
            self::assertSame(Job::STATUS_FAILED, $e->job->status);
            self::assertSame(self::JOB_ID, $e->job->id);
        }
    }

    public function testSeekableStreamIsRewoundOnRetry(): void
    {
        $stream = Utils::streamFor('header:payload');
        $stream->seek(7);

        $client = $this->client([self::error(503, 'internal_error'), self::json(200, self::resultBody())]);
        $client->upload($stream);

        self::assertCount(2, $this->history);
        self::assertSame('payload', self::multipart($this->request(0))['file']['body']);
        self::assertSame('payload', self::multipart($this->request(1))['file']['body']);
    }

    public function testFileIsReadAgainOnRetry(): void
    {
        $client = $this->client([self::error(503, 'internal_error'), self::json(200, self::resultBody())]);
        $client->upload(self::fixture());

        self::assertSame(file_get_contents(self::fixture()), self::multipart($this->request(1))['file']['body']);
    }

    public function testNonSeekableStreamIsNotRetried(): void
    {
        $client = $this->client([self::error(503, 'internal_error'), self::json(200, self::resultBody())]);

        try {
            $client->upload(new NoSeekStream(Utils::streamFor('once')));
            self::fail('Expected an exception.');
        } catch (InternalServerException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(1, $this->history);
        self::assertSame([], $this->clock->sleeps);
    }
}
