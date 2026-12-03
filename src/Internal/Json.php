<?php

declare(strict_types=1);

namespace Compressor\Internal;

use Compressor\Exception\ApiException;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
final class Json
{
    /**
     * Encodes an options array as a JSON object.
     *
     * Every array in the options of the API is an object, so empty arrays are
     * written as `{}` and never as `[]`, at any depth.
     *
     * @param array<array-key, mixed> $options
     */
    public static function encodeObject(array $options): string
    {
        try {
            return json_encode(self::toObject($options), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('The options cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Decodes the JSON object of a successful response.
     *
     * @return array<string, mixed>
     */
    public static function decodeResponse(ResponseInterface $response): array
    {
        $raw = (string) $response->getBody();
        $data = json_decode($raw, true);

        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $requestId = $response->getHeaderLine('X-Request-Id');

            throw new ApiException(
                'The Compressor API answered with a body that is not a JSON object.',
                $response->getStatusCode(),
                null,
                $requestId === '' ? null : $requestId,
                $raw,
            );
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * Converts an array, and every array inside it, to an object.
     *
     * @param array<array-key, mixed> $value
     */
    public static function toObject(array $value): \stdClass
    {
        $object = new \stdClass();
        foreach ($value as $key => $item) {
            $object->{(string) $key} = is_array($item) ? self::toObject($item) : $item;
        }

        return $object;
    }
}
