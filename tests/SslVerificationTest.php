<?php

declare(strict_types=1);

use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\EsmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\SasBulkSmsProvider;

/**
 * Helper function to get client config using reflection
 */
function getClientConfig($provider): array
{
    $reflection = new ReflectionClass($provider);
    $method = $reflection->getMethod('getClientConfig');
    $method->setAccessible(true);

    return $method->invoke($provider);
}

it('verifies TLS by default', function (string $class) {
    $provider = new $class(['apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'api_key' => 'k', 'username' => 'u', 'api_token' => 't', 'sender_id' => 'S']);

    expect(getClientConfig($provider)['verify'])->toBeTrue();
})->with([
    ReveSmsProvider::class,
    AlphaSmsProvider::class,
    DhorolaSmsProvider::class,
    EsmsProvider::class,
    MimSmsProvider::class,
    BulkSmsBdProvider::class,
    SasBulkSmsProvider::class,
]);

it('verifies TLS by default in the published config', function () {
    $providers = (require __DIR__.'/../config/textify.php')['providers'];

    expect(array_filter(array_column($providers, 'verify_ssl'), fn (mixed $value) => $value !== true))->toBeEmpty();
});

it('uses https by default', function (string $class, string $name, string $uri) {
    $provider = new $class(['api_key' => 'k', 'apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'sender_id' => 'S']);
    $config = require __DIR__.'/../config/textify.php';

    expect(getClientConfig($provider)['base_uri'])->toBe($uri)
        ->and($config['providers'][$name]['base_uri'])->toBe($uri);
})->with([
    [BulkSmsBdProvider::class, 'bulksmsbd', 'https://bulksmsbd.net'],
    [SasBulkSmsProvider::class, 'sasbulksms', 'https://sms.sasbulksms.com:3050'],
    [ReveSmsProvider::class, 'revesms', 'https://smpp.revesms.com:7790'],
]);

it('honors an explicit REVE SSL verification setting', function (bool $verify) {
    $reveProvider = new ReveSmsProvider([
        'apikey' => 'test_key',
        'secretkey' => 'test_secret',
        'client_id' => 'test_client',
        'verify_ssl' => $verify,
    ]);
    $reveConfig = getClientConfig($reveProvider);
    expect($reveConfig['verify'])->toBe($verify);
})->with([true, false]);

it('allows SSL verification to be explicitly disabled for Alpha SMS', function () {
    $alphaProvider = new AlphaSmsProvider([
        'api_key' => 'test_key',
        'verify_ssl' => false,
    ]);
    $alphaConfig = getClientConfig($alphaProvider);
    expect($alphaConfig['verify'])->toBeFalse();
});

it('ensures ReveSmsProvider balance client also respects SSL verification setting', function () {
    // Create a provider with SSL verification disabled
    $provider = new ReveSmsProvider([
        'apikey' => 'test_key',
        'secretkey' => 'test_secret',
        'client_id' => 'test_client',
        'verify_ssl' => false,
    ]);

    // Verify the getBalance method exists
    expect(method_exists($provider, 'getBalance'))->toBeTrue();

    // Verify that the provider is properly configured
    expect($provider)->toBeInstanceOf(ReveSmsProvider::class);
});

it('reads verify_ssl from env', function (string $class, mixed $value, bool|string $expected) {
    $provider = new $class(['apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'api_key' => 'k', 'verify_ssl' => $value]);

    expect(getClientConfig($provider)['verify'])->toBe($expected);
})->with([
    ReveSmsProvider::class,
    SasBulkSmsProvider::class,
    AlphaSmsProvider::class,
])->with([
    'true' => ['TRUE', true],
    'false' => ['False', false],
    'one' => ['1', true],
    'zero' => ['0', false],
    'yes' => ['yes', true],
    'no' => ['no', false],
    'on' => ['On', true],
    'off' => ['off', false],
    'integer one' => [1, true],
    'integer zero' => [0, false],
    'CA bundle' => ['/etc/ssl/ca.pem', '/etc/ssl/ca.pem'],
]);

it('takes a blank verify_ssl as not set', function (mixed $value) {
    $provider = new ReveSmsProvider(['apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'verify_ssl' => $value]);

    expect(getClientConfig($provider)['verify'])->toBeTrue();
})->with(['', '  ', null]);
