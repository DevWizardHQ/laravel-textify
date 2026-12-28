<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\EsmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\SasBulkSmsProvider;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Providers\Global\NexmoProvider;
use DevWizard\Textify\Providers\Global\TwilioProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

/**
 * Mock provider for testing connect_timeout functionality
 */
class MockProvider extends BaseProvider
{
    protected function validateConfig(): void
    {
        // Mock validation - no requirements
    }

    protected function getRequiredConfigKeys(): array
    {
        return []; // No required keys for mock
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        return ['status' => 'success', 'message_id' => '12345'];
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        return new TextifyResponse(
            success: true,
            messageId: $response['message_id'] ?? null,
            rawResponse: $response
        );
    }

    public function getName(): string
    {
        return 'mock';
    }

    protected function getSupportedCountries(): array
    {
        return ['BD'];
    }

    public function getDeliveryStatus(string $messageId): string
    {
        return 'delivered';
    }

    public function getBalance(): float
    {
        return 100.0;
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        return true;
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        return $phoneNumber;
    }

    public function getClientConfigForTesting(): array
    {
        return $this->getClientConfig();
    }
}

it('includes connect_timeout in client configuration', function () {
    $config = [
        'timeout' => 25,
        'connect_timeout' => 15,
        'verify_ssl' => true,
    ];

    $provider = new MockProvider($config);
    $clientConfig = $provider->getClientConfigForTesting();

    expect($clientConfig)->toHaveKey('timeout', 25);
    expect($clientConfig)->toHaveKey('connect_timeout', 15);
    expect($clientConfig)->toHaveKey('verify', true);
});

it('uses default connect_timeout when not specified', function () {
    $config = [
        'timeout' => 25,
        'verify_ssl' => true,
    ];

    $provider = new MockProvider($config);
    $clientConfig = $provider->getClientConfigForTesting();

    expect($clientConfig)->toHaveKey('timeout', 25);
    expect($clientConfig)->toHaveKey('connect_timeout', 10); // Default value
    expect($clientConfig)->toHaveKey('verify', true);
});

it('uses default values when no configuration provided', function () {
    $config = [];

    $provider = new MockProvider($config);
    $clientConfig = $provider->getClientConfigForTesting();

    expect($clientConfig)->toHaveKey('timeout', 30); // Default value
    expect($clientConfig)->toHaveKey('connect_timeout', 10); // Default value
    expect($clientConfig)->toHaveKey('verify', true); // Default value
});

function envOptions(object $client, array $replies = []): MockHandler
{
    $mock = new MockHandler($replies ?: [new Response(200, [], '{}')]);
    (new ReflectionProperty(Client::class, 'config'))->getValue($client)['handler']->setHandler($mock);

    return $mock;
}

it('reads a timeout from env as a number', function (mixed $value, int|float $timeout, int|float $connect) {
    $config = (new MockProvider(['timeout' => $value, 'connect_timeout' => $value]))->getClientConfigForTesting();

    expect($config['timeout'])->toBe($timeout)->and($config['connect_timeout'])->toBe($connect);
})->with([
    'integer string' => ['7', 7, 7],
    'decimal string' => ['2.5', 2.5, 2.5],
    'blank' => ['', 30, 10],
    'word' => ['soon', 30, 10],
    'null' => [null, 30, 10],
]);

it('sends with string options from env', function (string $class) {
    $provider = new $class([
        'api_key' => 'k', 'apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'username' => 'u', 'api_token' => 't', 'sender_id' => 'S',
        'timeout' => '7', 'connect_timeout' => '', 'verify_ssl' => '1',
    ]);
    $mock = envOptions((new ReflectionProperty($provider, 'client'))->getValue($provider));

    $provider->send(new TextifyMessage('01712345678', 'Hi'));

    expect($mock->getLastRequest())->not->toBeNull()
        ->and($mock->getLastOptions())->toMatchArray(['timeout' => 7, 'connect_timeout' => 10, 'verify' => true]);
})->with([
    AlphaSmsProvider::class,
    BulkSmsBdProvider::class,
    DhorolaSmsProvider::class,
    EsmsProvider::class,
    MimSmsProvider::class,
    ReveSmsProvider::class,
    SasBulkSmsProvider::class,
]);

it('gives the SDK HTTP client numbers', function (string $class) {
    $provider = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($provider, 'config'))->setValue($provider, ['timeout' => '7', 'connect_timeout' => '']);
    $http = (new ReflectionMethod($class, 'buildHttpClient'))->invoke($provider);
    $mock = envOptions($http);

    $http->get('https://sms.test');

    expect($mock->getLastOptions())->toMatchArray(['timeout' => 7, 'connect_timeout' => 10]);
})->with([
    TwilioProvider::class,
    NexmoProvider::class,
]);

it('rebuilds the HTTP client after setConfig', function () {
    $provider = new MockProvider(['timeout' => 30]);
    $old = (new ReflectionProperty($provider, 'client'))->getValue($provider);

    $provider->setConfig(['timeout' => '5']);
    $client = (new ReflectionProperty($provider, 'client'))->getValue($provider);
    $mock = envOptions($client);
    $client->get('https://sms.test');

    expect($client)->not->toBe($old)->and($mock->getLastOptions()['timeout'])->toBe(5);
});
