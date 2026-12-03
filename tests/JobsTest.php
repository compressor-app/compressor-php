<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Exception\CompressorException;
use Compressor\Exception\JobFailedException;
use Compressor\Exception\NotFoundException;
use Compressor\Exception\WaitTimeoutException;
use Compressor\Job;
use GuzzleHttp\Psr7\Response;

final class JobsTest extends TestCase
{
    public function testGet(): void
    {
        $client = $this->client([self::jobStatus('processing')]);
        $job = $client->jobs->get(self::JOB_ID);

        self::assertSame('https://api.test/v1/jobs/' . self::JOB_ID, (string) $this->request()->getUri());
        self::assertSame(Job::STATUS_PROCESSING, $job->status);
        self::assertNull($job->url);
        self::assertNull($job->savedBytes);
    }

    public function testGetDoesNotThrowForAFailedJob(): void
    {
        $client = $this->client([self::failedJob()]);
        $job = $client->jobs->get(self::JOB_ID);

        self::assertSame(Job::STATUS_FAILED, $job->status);
        self::assertSame(['code' => 'processing_failed', 'message' => 'The file could not be processed.'], $job->error);
        self::assertNull($job->savedPercent);
    }

    public function testGetUnknownJob(): void
    {
        $client = $this->client([self::error(404, 'job_not_found')]);

        $this->expectException(NotFoundException::class);
        $client->jobs->get(self::JOB_ID);
    }

    public function testWaitBacksOffToFiveSeconds(): void
    {
        $client = $this->client([
            ...array_fill(0, 6, self::jobStatus('processing')),
            self::json(200, self::resultBody(true)),
        ]);
        $job = $client->jobs->wait(self::JOB_ID);

        self::assertSame(Job::STATUS_COMPLETED, $job->status);
        self::assertSame([1.0, 1.5, 2.25, 3.375, 5.0, 5.0, 5.0], $this->clock->sleeps);
    }

    public function testWaitWithFixedInterval(): void
    {
        $client = $this->client([self::jobStatus('enqueued'), self::jobStatus('processing'), self::json(200, self::resultBody(true))]);
        $client->jobs->wait(self::JOB_ID, interval: 0.2);

        self::assertSame([0.2, 0.2, 0.2], $this->clock->sleeps);
    }

    public function testWaitThrowsForAFailedJob(): void
    {
        $client = $this->client([self::jobStatus('processing'), self::failedJob()]);

        $this->expectException(JobFailedException::class);
        $client->jobs->wait(self::JOB_ID);
    }

    public function testWaitTimeout(): void
    {
        $client = $this->client(array_fill(0, 10, self::jobStatus('processing')));

        try {
            $client->jobs->wait(self::JOB_ID, interval: 2, timeout: 5);
            self::fail('Expected an exception.');
        } catch (WaitTimeoutException $e) {
            self::assertSame(self::JOB_ID, $e->jobId);
            self::assertStringContainsString('5 seconds', $e->getMessage());
        }
        self::assertSame([2.0, 2.0, 1.0], $this->clock->sleeps);
        self::assertCount(3, $this->history);
    }

    public function testDefaultWaitTimeoutIsFifteenMinutes(): void
    {
        $client = $this->client(array_fill(0, 200, self::jobStatus('processing')));

        try {
            $client->jobs->wait(self::JOB_ID);
            self::fail('Expected an exception.');
        } catch (WaitTimeoutException) {
            self::assertEqualsWithDelta(900.0, array_sum($this->clock->sleeps), 0.001);
        }
    }

    public function testDownload(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), new Response(200, [], 'compressed-bytes')]);
        $job = $client->fetch('https://www.example.com/image.jpg');

        $path = tempnam(sys_get_temp_dir(), 'compressor-test-');
        self::assertIsString($path);

        try {
            self::assertSame($path, $job->download($path));
            self::assertSame('compressed-bytes', file_get_contents($path));
        } finally {
            unlink($path);
        }

        $request = $this->request(1);
        self::assertSame('GET', $request->getMethod());
        self::assertSame(self::RESULT_URL, (string) $request->getUri());
        self::assertFalse($request->hasHeader('Authorization'), 'the result URL is signed; no API key is sent');
    }

    public function testContents(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), new Response(200, [], 'compressed-bytes')]);
        $job = $client->fetch('https://www.example.com/image.jpg');

        self::assertSame('compressed-bytes', $job->contents());
        self::assertFalse($this->request(1)->hasHeader('Authorization'));
    }

    public function testDownloadOfAnExpiredUrlThrows(): void
    {
        $client = $this->client([self::json(200, self::resultBody()), new Response(404, [], 'gone')]);
        $job = $client->fetch('https://www.example.com/image.jpg');

        $this->expectException(NotFoundException::class);
        $job->contents();
    }

    public function testDownloadOfAnUnfinishedJobThrows(): void
    {
        $client = $this->client([self::jobStatus('processing')]);
        $job = $client->jobs->get(self::JOB_ID);

        $this->expectException(CompressorException::class);
        $this->expectExceptionMessage('not "completed"');
        $job->download(sys_get_temp_dir() . '/never-written');
    }
}
