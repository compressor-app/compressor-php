<?php

declare(strict_types=1);

namespace Compressor;

/**
 * Array shapes of the options and results of the Compressor API.
 *
 * This class has no behaviour. It only holds the PHPDoc types that the rest of
 * the SDK imports, so that PHPStan, Psalm and IDEs can check option arrays.
 * The shapes mirror the API one to one; see https://compressor.app/docs/api.
 *
 * @phpstan-type CompressionLevel 'medium'|'high'|'ultra'
 *
 * @phpstan-type ImageResize array{
 *     mode?: 'auto'|'cover'|'contain',
 *     width?: int,
 *     height?: int,
 *     gravity?: 'center'|'top-left'|'top'|'top-right'|'right'|'bottom-right'|'bottom'|'bottom-left'|'left',
 *     background?: string,
 * }
 * @phpstan-type ImageOptions array{
 *     compression?: CompressionLevel,
 *     resize?: ImageResize,
 *     output?: array{format?: 'jpeg'|'png'|'webp'|'avif'},
 * }
 *
 * @phpstan-type VideoResize array{
 *     mode?: 'auto'|'cover'|'contain'|'exact',
 *     width?: int,
 *     height?: int,
 *     background?: string,
 *     upscale?: bool,
 * }
 * @phpstan-type VideoOptions array{
 *     compression?: CompressionLevel,
 *     resize?: VideoResize,
 *     output?: array{format?: 'mp4'|'webm', codec?: 'h264'|'av1'|'vp8'|'vp9'},
 * }
 *
 * @phpstan-type AudioOptions array{
 *     compression?: CompressionLevel,
 *     output?: array{format?: 'mp3'|'opus'},
 * }
 *
 * @phpstan-type DocumentOptions array{
 *     compression?: CompressionLevel,
 *     output?: array{format?: 'pdf'},
 * }
 *
 * @phpstan-type StoreOptions array{
 *     id: string,
 *     bucket: string,
 *     path?: string,
 *     region?: string,
 *     acl?: string,
 *     class?: 'standard'|'reduced-redundancy'|'standard-ia'|'onezone-ia'|'intelligent-tiering'|'glacier'|'deep-archive',
 *     headers?: array<string, string>,
 *     metadata?: array<string, string>,
 *     tags?: array<string, string>,
 * }
 *
 * @phpstan-type WebhookOptions array{url: string}
 *
 * @phpstan-type ProcessingOptions array{
 *     image?: ImageOptions,
 *     video?: VideoOptions,
 *     audio?: AudioOptions,
 *     document?: DocumentOptions,
 *     store?: StoreOptions,
 *     webhook?: WebhookOptions,
 *     async?: bool,
 * }
 * @phpstan-type FetchOptions array{
 *     headers?: array<string, string>,
 *     image?: ImageOptions,
 *     video?: VideoOptions,
 *     audio?: AudioOptions,
 *     document?: DocumentOptions,
 *     store?: StoreOptions,
 *     webhook?: WebhookOptions,
 *     async?: bool,
 * }
 *
 * @phpstan-type RequestOptions array{
 *     idempotencyKey?: string,
 *     timeout?: int|float,
 *     maxRetries?: int,
 * }
 * @phpstan-type UploadRequestOptions array{
 *     idempotencyKey?: string,
 *     timeout?: int|float,
 *     maxRetries?: int,
 *     filename?: string,
 * }
 *
 * @phpstan-type FileInfo array{
 *     name: string,
 *     type: string,
 *     format: string,
 *     mime: string|null,
 *     size: int,
 *     sha1: string,
 * }
 * @phpstan-type JobError array{code: string, message: string}
 *
 * @phpstan-type AccountInfo array{id: string, max_file_size: int|null}
 * @phpstan-type KeyInfo array{name: string, prefix: string}
 * @phpstan-type QuotaInfo array{limit: int, used: int, remaining: int, resets_at: int|null}
 */
final class Options
{
    private function __construct()
    {
    }
}
