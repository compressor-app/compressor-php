<?php

declare(strict_types=1);

namespace Compressor;

use Compressor\Exception\CompressorException;

/**
 * The account and API key a request was authenticated with, and its quota.
 *
 * Field names inside the arrays are the API's own (`max_file_size`, `resets_at`).
 *
 * @phpstan-import-type AccountInfo from Options
 * @phpstan-import-type KeyInfo from Options
 * @phpstan-import-type QuotaInfo from Options
 */
final class Account
{
    /**
     * @param string               $id      The ID of the request that returned this account.
     * @param AccountInfo          $account The account ID and the largest file the plan accepts, in bytes.
     * @param KeyInfo              $key     The name and prefix of the API key.
     * @param QuotaInfo|null       $quota   This month's quota in bytes, or null for accounts billed by usage.
     * @param array<string, mixed> $raw     The response exactly as the API returned it.
     */
    private function __construct(
        public readonly string $id,
        public readonly array $account,
        public readonly array $key,
        public readonly ?array $quota,
        public readonly array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @internal
     */
    public static function fromArray(array $data): self
    {
        $id = $data['id'] ?? null;
        $account = $data['account'] ?? null;
        $key = $data['key'] ?? null;
        $quota = $data['quota'] ?? null;

        if (!is_string($id) || !is_array($account) || !is_array($key)) {
            throw new CompressorException('The account data is incomplete.');
        }

        /** @var AccountInfo $account */
        /** @var KeyInfo $key */
        /** @var QuotaInfo|null $quota */
        $quota = is_array($quota) ? $quota : null;

        return new self($id, $account, $key, $quota, $data);
    }
}
