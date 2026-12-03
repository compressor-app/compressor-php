<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Job;

final class FetchTest extends TestCase
{
    public function testBody(): void
    {
        $client = $this->client([self::json(200, self::resultBody())]);
        $job = $client->fetch('https://www.example.com/image.png', [
            'headers' => ['x-api-token' => 'abc123'],
            'image' => ['compression' => 'ultra', 'output' => ['format' => 'avif']],
        ]);

        $request = $this->request();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test/v1/fetch', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame([
            'url' => 'https://www.example.com/image.png',
            'headers' => ['x-api-token' => 'abc123'],
            'image' => ['compression' => 'ultra', 'output' => ['format' => 'avif']],
        ], json_decode((string) $request->getBody(), true));
        self::assertFalse($request->hasHeader('x-api-token'), 'origin headers go in the body');

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame(56.3, $job->savedPercent);
    }

    public function testMinimalBodyAndEmptyNestedOptions(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), self::json(200, self::resultBody())]);
        $client->fetch('https://www.example.com/document.pdf');
        $client->fetch('https://www.example.com/document.pdf', ['document' => []]);

        self::assertJsonStringEqualsJsonString(
            '{"url":"https://www.example.com/document.pdf"}',
            (string) $this->request(0)->getBody(),
        );
        self::assertStringContainsString('"document":{}', (string) $this->request(1)->getBody());
    }

    public function testEmptyUrlIsAnArgumentError(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        $client->fetch('  ');
    }

    public function testAsyncJobIsReturnedAsIs(): void
    {
        $client = $this->client([self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued'])]);
        $job = $client->fetch('https://www.example.com/video.mp4', ['async' => true]);

        self::assertSame(Job::STATUS_ENQUEUED, $job->status);
        self::assertCount(1, $this->history);
    }

    public function testUnrequested202IsPolledToCompletion(): void
    {
        $client = $this->client([
            self::json(202, ['id' => self::JOB_ID, 'status' => 'enqueued']),
            self::json(200, self::resultBody(true)),
        ]);
        $job = $client->fetch('https://www.example.com/video.mp4');

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertCount(2, $this->history);
    }

    public function testJobTimeoutIsPolled(): void
    {
        $client = $this->client([
            self::error(504, 'job_timeout', ['id' => self::JOB_ID]),
            self::json(200, self::resultBody(true)),
        ]);
        $job = $client->fetch('https://www.example.com/video.mp4');

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame('https://api.test/v1/jobs/' . self::JOB_ID, (string) $this->request(1)->getUri());
    }
}
