<?php

declare(strict_types=1);

namespace Compressor;

use Compressor\Exception\CompressorException;
use Compressor\Exception\WebhookVerificationException;

/**
 * Verifies webhook deliveries. Needs no client and no API key.
 */
final class Webhook
{
    /** The request header that carries the signature. */
    public const SIGNATURE_HEADER = 'Compressor-Signature';

    /** Default tolerance for the age of a delivery, in seconds. */
    public const DEFAULT_TOLERANCE = 300;

    private function __construct()
    {
    }

    /**
     * Checks the signature of a webhook delivery and returns its job.
     *
     * @param string $payload         The raw request body, exactly as received (`file_get_contents('php://input')`).
     * @param string $signatureHeader The value of the `Compressor-Signature` header: `t=<unix seconds>,v1=<hex>`.
     * @param string $secret          The webhook signing secret of the account.
     * @param int    $tolerance       How many seconds the timestamp may differ from the current time.
     *
     * @throws WebhookVerificationException When the header is malformed, the signature does not match,
     *                                      the timestamp is outside the tolerance or the payload is not a job.
     */
    public static function verify(
        string $payload,
        string $signatureHeader,
        string $secret,
        int $tolerance = self::DEFAULT_TOLERANCE,
    ): Job {
        if ($secret === '') {
            throw new \InvalidArgumentException('The webhook signing secret is empty.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) !== 2) {
                continue;
            }
            if ($pair[0] === 't') {
                $timestamp = $pair[1];
            } elseif ($pair[0] === 'v1') {
                $signatures[] = $pair[1];
            }
        }

        if ($timestamp === null || !ctype_digit($timestamp) || strlen($timestamp) > 12 || $signatures === []) {
            throw new WebhookVerificationException(
                'The Compressor-Signature header is malformed. Expected "t=<unix seconds>,v1=<signature>".',
            );
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        $matches = false;
        foreach ($signatures as $signature) {
            if (hash_equals($expected, strtolower($signature))) {
                $matches = true;
            }
        }
        if (!$matches) {
            throw new WebhookVerificationException(
                'The webhook signature does not match. Check the signing secret and pass the raw request body.',
            );
        }

        if (abs(time() - (int) $timestamp) > $tolerance) {
            throw new WebhookVerificationException(sprintf(
                'The webhook timestamp is outside the tolerance of %d seconds.',
                $tolerance,
            ));
        }

        $data = json_decode($payload, true);
        if (!is_array($data) || array_is_list($data)) {
            throw new WebhookVerificationException('The webhook payload is not a JSON object.');
        }

        try {
            /** @var array<string, mixed> $data */
            return Job::fromArray($data);
        } catch (CompressorException $e) {
            throw new WebhookVerificationException('The webhook payload is not a job: ' . $e->getMessage(), 0, $e);
        }
    }
}
