<?php

declare(strict_types=1);

namespace Compressor;

use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * A file to upload.
 *
 * `Client::upload()` takes a path, a stream resource or a PSR-7 stream
 * directly. A plain string is always read as a path, so use
 * `FileInput::fromBytes()` to upload content that is already in memory:
 *
 *     $client->upload(FileInput::fromBytes($bytes, 'photo.jpg'));
 */
final class FileInput
{
    private const DEFAULT_FILENAME = 'file';

    private ?StreamInterface $stream = null;
    private int $offset = 0;
    private bool $replayable = true;
    private bool $wrapsResource = false;
    private bool $consumed = false;

    private function __construct(
        private readonly ?string $path,
        private readonly ?string $bytes,
        private readonly string $filename,
    ) {
    }

    /**
     * A file on disk.
     *
     * @param string|null $filename The name sent to the API. Defaults to the base name of the path.
     *
     * @throws \InvalidArgumentException When the file does not exist or cannot be read.
     */
    public static function fromPath(string $path, ?string $filename = null): self
    {
        if ($path === '') {
            throw new \InvalidArgumentException('The file path is empty.');
        }
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException(sprintf(
                'File "%s" does not exist or is not readable. To upload content that is already in memory use %s::fromBytes().',
                strlen($path) > 200 ? substr($path, 0, 200) . '...' : $path,
                self::class,
            ));
        }

        return new self($path, null, self::name($filename, basename($path)));
    }

    /**
     * The content of a file, held in memory.
     *
     * @param string|null $filename The name sent to the API. Defaults to "file".
     */
    public static function fromBytes(string $bytes, ?string $filename = null): self
    {
        return new self(null, $bytes, self::name($filename, null));
    }

    /**
     * An open stream: a PHP stream resource (`fopen()`) or a PSR-7 stream.
     *
     * The stream is read from its current position and is not closed. A stream
     * that cannot seek can be sent only once, so such an upload is not retried.
     *
     * @param resource|StreamInterface $stream
     * @param string|null              $filename The name sent to the API. Defaults to the base name
     *                                           of the file behind the stream, or "file".
     *
     * @throws \InvalidArgumentException When the argument is not a readable stream.
     */
    public static function fromStream(mixed $stream, ?string $filename = null): self
    {
        $wrapsResource = false;
        if (is_resource($stream)) {
            if (get_resource_type($stream) !== 'stream') {
                throw new \InvalidArgumentException('The resource is not a stream.');
            }
            $stream = Utils::streamFor($stream);
            $wrapsResource = true;
        }
        if (!$stream instanceof StreamInterface) {
            throw new \InvalidArgumentException('Expected a stream resource or a PSR-7 stream.');
        }
        if (!$stream->isReadable()) {
            throw new \InvalidArgumentException('The stream is not readable.');
        }

        $uri = $stream->getMetadata('uri');
        $fallback = is_string($uri) && $uri !== '' && !str_starts_with($uri, 'php://') && !str_starts_with($uri, 'data:')
            ? basename($uri)
            : null;

        $input = new self(null, null, self::name($filename, $fallback));
        $input->stream = $stream;
        $input->wrapsResource = $wrapsResource;
        $input->replayable = $stream->isSeekable();
        if ($input->replayable) {
            try {
                $input->offset = $stream->tell();
            } catch (\RuntimeException) {
                $input->replayable = false;
            }
        }

        return $input;
    }

    /**
     * Turns any value `Client::upload()` accepts into a FileInput.
     *
     * @param string|resource|StreamInterface|self $file
     *
     * @throws \InvalidArgumentException
     */
    public static function from(mixed $file): self
    {
        if ($file instanceof self) {
            return $file;
        }
        if (is_string($file)) {
            return self::fromPath($file);
        }
        if (is_resource($file) || $file instanceof StreamInterface) {
            return self::fromStream($file);
        }

        throw new \InvalidArgumentException(sprintf(
            'Expected a file path, a stream resource, a PSR-7 stream or a %s, got %s.',
            self::class,
            get_debug_type($file),
        ));
    }

    public function __destruct()
    {
        // Give the caller's resource back instead of letting the PSR-7 wrapper close it.
        if ($this->wrapsResource && $this->stream !== null) {
            $this->stream->detach();
        }
    }

    /**
     * The file name sent to the API.
     */
    public function filename(): string
    {
        return $this->filename;
    }

    /**
     * Whether the content can be read again, which is what a retry needs.
     *
     * @internal
     */
    public function isReplayable(): bool
    {
        return $this->replayable;
    }

    /**
     * Returns a stream positioned at the start of the content. Called once per attempt.
     *
     * @internal
     */
    public function open(): StreamInterface
    {
        if ($this->path !== null) {
            return Utils::streamFor(Utils::tryFopen($this->path, 'rb'));
        }
        if ($this->bytes !== null) {
            return Utils::streamFor($this->bytes);
        }

        $stream = $this->stream;
        assert($stream !== null);
        if (!$this->replayable) {
            if ($this->consumed) {
                throw new \LogicException('The stream cannot be read a second time.');
            }
            $this->consumed = true;

            return $stream;
        }

        // Guzzle rewinds seekable bodies to position 0. The LimitStream makes
        // "0" the position the stream was at when it was handed to the SDK.
        $stream->seek($this->offset);

        return $this->offset > 0 ? new LimitStream($stream, -1, $this->offset) : $stream;
    }

    private static function name(?string $filename, ?string $fallback): string
    {
        if ($filename !== null && $filename !== '') {
            return $filename;
        }

        return $fallback !== null && $fallback !== '' ? $fallback : self::DEFAULT_FILENAME;
    }
}
