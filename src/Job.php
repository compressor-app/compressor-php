<?php

declare(strict_types=1);

namespace Compressor;

use Compressor\Exception\CompressorException;
use Compressor\Exception\ConnectionException;
use Compressor\Internal\Transport;

/**
 * A processing job and, once it has finished, its result.
 *
 * @phpstan-import-type FileInfo from Options
 * @phpstan-import-type JobError from Options
 */
final class Job
{
    public const STATUS_ENQUEUED = 'enqueued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';

    /**
     * Bytes saved: `input.size - output.size`. Null unless the job is completed.
     */
    public readonly ?int $savedBytes;

    /**
     * Share of the input size that was saved, in percent with one decimal.
     * Null unless the job is completed.
     */
    public readonly ?float $savedPercent;

    /**
     * @param string               $id     The job ID.
     * @param string               $status `enqueued`, `processing`, `completed` or `failed`.
     * @param string|null          $url    Where to download the processed file. Set when completed.
     * @param FileInfo|null        $input  The file as it was received. Set when completed.
     * @param FileInfo|null        $output The processed file. Set when completed.
     * @param JobError|null        $error  Why the job failed. Set when failed.
     * @param array<string, mixed> $raw    The job exactly as the API returned it.
     */
    private function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly ?string $url,
        public readonly ?array $input,
        public readonly ?array $output,
        public readonly ?array $error,
        public readonly array $raw,
        private ?Transport $transport,
    ) {
        $inputSize = $input['size'] ?? null;
        $outputSize = $output['size'] ?? null;

        if ($status === self::STATUS_COMPLETED && is_int($inputSize) && is_int($outputSize)) {
            $this->savedBytes = $inputSize - $outputSize;
            $this->savedPercent = $inputSize > 0 ? round(($inputSize - $outputSize) / $inputSize * 100, 1) : 0.0;
        } else {
            $this->savedBytes = null;
            $this->savedPercent = null;
        }
    }

    /**
     * Builds a Job from a decoded API response or webhook payload.
     *
     * @param array<string, mixed> $data
     * @param string|null          $defaultStatus The status to use when the data has none. A
     *                                            synchronous result (HTTP 200) carries no status.
     *
     * @internal
     */
    public static function fromArray(array $data, ?Transport $transport = null, ?string $defaultStatus = null): self
    {
        $id = $data['id'] ?? null;
        $status = $data['status'] ?? $defaultStatus;
        if (!is_string($id) || !is_string($status)) {
            throw new CompressorException('The job data has no "id" or no "status".');
        }

        $url = $data['url'] ?? null;
        $input = $data['input'] ?? null;
        $output = $data['output'] ?? null;
        $error = $data['error'] ?? null;

        /** @var FileInfo|null $input */
        $input = is_array($input) ? $input : null;
        /** @var FileInfo|null $output */
        $output = is_array($output) ? $output : null;
        /** @var JobError|null $error */
        $error = is_array($error) ? $error : null;

        return new self($id, $status, is_string($url) ? $url : null, $input, $output, $error, $data, $transport);
    }

    /**
     * Downloads the processed file to `$path` without loading it into memory.
     *
     * @return string The path that was written.
     *
     * @throws CompressorException When the job is not completed, the download fails or the file cannot be written.
     */
    public function download(string $path): string
    {
        if ($path === '') {
            throw new \InvalidArgumentException('The destination path is empty.');
        }

        $body = $this->transport()->download($this->resultUrl(), true)->getBody();

        $file = @fopen($path, 'wb');
        if ($file === false) {
            throw new CompressorException(sprintf('Could not open "%s" for writing.', $path));
        }

        try {
            while (!$body->eof()) {
                $chunk = $body->read(1024 * 1024);
                if ($chunk !== '' && fwrite($file, $chunk) === false) {
                    throw new CompressorException(sprintf('Could not write to "%s".', $path));
                }
            }
        } catch (\RuntimeException $e) {
            if ($e instanceof CompressorException) {
                throw $e;
            }
            throw new ConnectionException('The download was interrupted: ' . $e->getMessage(), $e);
        } finally {
            fclose($file);
            $body->close();
        }

        return $path;
    }

    /**
     * Downloads the processed file and returns its bytes.
     *
     * @throws CompressorException When the job is not completed or the download fails.
     */
    public function contents(): string
    {
        return (string) $this->transport()->download($this->resultUrl(), false)->getBody();
    }

    private function resultUrl(): string
    {
        if ($this->status !== self::STATUS_COMPLETED || $this->url === null) {
            throw new CompressorException(sprintf(
                'Job %s has no file to download: its status is "%s", not "completed".',
                $this->id,
                $this->status,
            ));
        }

        return $this->url;
    }

    private function transport(): Transport
    {
        return $this->transport ??= Transport::anonymous();
    }
}
