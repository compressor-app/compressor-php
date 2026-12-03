<?php

declare(strict_types=1);

namespace Compressor\Service;

use Compressor\Account;
use Compressor\Exception\CompressorException;
use Compressor\Internal\Json;
use Compressor\Internal\Transport;
use Compressor\Options;

/**
 * `$client->account`
 *
 * @phpstan-import-type RequestOptions from Options
 */
final class AccountService
{
    /**
     * @internal
     */
    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * Confirms that the API key works and returns the plan limits and what is left of the quota.
     *
     * @param RequestOptions $requestOptions
     *
     * @throws CompressorException
     */
    public function get(array $requestOptions = []): Account
    {
        $response = $this->transport->api('GET', '/v1/account', null, $requestOptions);

        return Account::fromArray(Json::decodeResponse($response));
    }
}
