<?php

declare(strict_types=1);

namespace Compressor\Tests;

use Compressor\Client;
use Compressor\Exception\CompressorException;

final class ClientTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('COMPRESSOR_API_KEY');
        unset($_ENV['COMPRESSOR_API_KEY'], $_SERVER['COMPRESSOR_API_KEY']);
    }

    public function testSendsBearerAuthAndUserAgent(): void
    {
        $client = $this->client([self::json(200, $this->accountBody())]);
        $client->account->get();

        $request = $this->request();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://api.test/v1/account', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        self::assertMatchesRegularExpression(
            '#^compressor-php/' . preg_quote(Client::VERSION, '#') . ' \(php/\d+\.\d+\.\d+.*\)$#',
            $request->getHeaderLine('User-Agent'),
        );
        self::assertFalse($request->hasHeader('Idempotency-Key'), 'GET requests carry no idempotency key');
    }

    public function testApiKeyFallsBackToEnvironment(): void
    {
        putenv('COMPRESSOR_API_KEY=env-key');
        $client = $this->client([self::json(200, $this->accountBody())], apiKey: null);
        $client->account->get();

        self::assertSame('Bearer env-key', $this->request()->getHeaderLine('Authorization'));
    }

    public function testExplicitApiKeyWinsOverEnvironment(): void
    {
        putenv('COMPRESSOR_API_KEY=env-key');
        $client = $this->client([self::json(200, $this->accountBody())], apiKey: 'explicit');
        $client->account->get();

        self::assertSame('Bearer explicit', $this->request()->getHeaderLine('Authorization'));
    }

    public function testMissingApiKeyFailsAtConstruction(): void
    {
        putenv('COMPRESSOR_API_KEY');

        $this->expectException(CompressorException::class);
        $this->expectExceptionMessage('COMPRESSOR_API_KEY');
        new Client();
    }

    public function testDefaultBaseUrl(): void
    {
        $this->mock->append(self::json(200, $this->accountBody()));
        $client = new Client(apiKey: 'k', httpClient: $this->httpClient());
        $client->account->get();

        self::assertSame('https://api.compressor.app/v1/account', (string) $this->request()->getUri());
    }

    public function testAccount(): void
    {
        $client = $this->client([self::json(200, $this->accountBody())]);
        $account = $client->account->get();

        self::assertSame('5b0f6a57-1c07-4d43-9d5c-0a3f6a1f8f0e', $account->id);
        self::assertSame('h1XcZFhCJT', $account->account['id']);
        self::assertSame(128000000, $account->account['max_file_size']);
        self::assertSame('Production', $account->key['name']);
        self::assertSame('ME59Z5a6', $account->key['prefix']);
        self::assertNotNull($account->quota);
        self::assertSame(48126798558, $account->quota['remaining']);
        self::assertSame(1767225600, $account->quota['resets_at']);
        self::assertSame($this->accountBody(), $account->raw);
    }

    public function testAccountWithoutQuota(): void
    {
        $client = $this->client([self::json(200, ['quota' => null] + $this->accountBody())]);

        self::assertNull($client->account->get()->quota);
    }

    public function testDefaultTimeouts(): void
    {
        $client = $this->client([
            self::json(200, $this->accountBody()),
            self::json(200, self::resultBody()),
            self::json(200, self::resultBody()),
        ]);
        $client->account->get();
        $client->fetch('https://example.com/a.jpg');
        $client->upload(self::fixture());

        self::assertSame(30.0, $this->sentOptions(0)['timeout']);
        self::assertSame(630.0, $this->sentOptions(1)['timeout']);
        self::assertSame(630.0, $this->sentOptions(2)['timeout']);
    }

    public function testClientTimeoutOverridesBothDefaultsAndRequestTimeoutOverridesThat(): void
    {
        $client = $this->client([
            self::json(200, $this->accountBody()),
            self::json(200, self::resultBody()),
            self::json(200, self::resultBody()),
        ], timeout: 12);
        $client->account->get();
        $client->fetch('https://example.com/a.jpg');
        $client->fetch('https://example.com/a.jpg', [], ['timeout' => 3.5]);

        self::assertSame(12.0, $this->sentOptions(0)['timeout']);
        self::assertSame(12.0, $this->sentOptions(1)['timeout']);
        self::assertSame(3.5, $this->sentOptions(2)['timeout']);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountBody(): array
    {
        return [
            'id' => '5b0f6a57-1c07-4d43-9d5c-0a3f6a1f8f0e',
            'account' => ['id' => 'h1XcZFhCJT', 'max_file_size' => 128000000],
            'key' => ['name' => 'Production', 'prefix' => 'ME59Z5a6'],
            'quota' => ['limit' => 50000000000, 'used' => 1873201442, 'remaining' => 48126798558, 'resets_at' => 1767225600],
        ];
    }
}
