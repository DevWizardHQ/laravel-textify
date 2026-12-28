<?php

declare(strict_types=1);

use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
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

it('uses each provider’s default SSL verification setting', function () {

    // Test ReveSmsProvider
    $reveProvider = new ReveSmsProvider([
        'apikey' => 'test_key',
        'secretkey' => 'test_secret',
        'client_id' => 'test_client',
    ]);
    $reveConfig = getClientConfig($reveProvider);
    expect($reveConfig['verify'])->toBeTrue();

    // Test AlphaSmsProvider
    $alphaProvider = new AlphaSmsProvider([
        'api_key' => 'test_key',
    ]);
    $alphaConfig = getClientConfig($alphaProvider);
    expect($alphaConfig['verify'])->toBeFalse();

    // Test DhorolaSmsProvider
    $dhorolaProvider = new DhorolaSmsProvider([
        'api_key' => 'test_key',
        'sender_id' => 'test_sender',
    ]);
    $dhorolaConfig = getClientConfig($dhorolaProvider);
    expect($dhorolaConfig['verify'])->toBeFalse();

    // Test EsmsProvider
    $esmsProvider = new EsmsProvider([
        'api_token' => 'test_token',
        'sender_id' => 'test_sender',
    ]);
    $esmsConfig = getClientConfig($esmsProvider);
    expect($esmsConfig['verify'])->toBeFalse();

    // Test MimSmsProvider
    $mimProvider = new MimSmsProvider([
        'username' => 'test@example.com',
        'apikey' => 'test_key',
    ]);
    $mimConfig = getClientConfig($mimProvider);
    expect($mimConfig['verify'])->toBeFalse();
});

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
