<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\EsmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\SasBulkSmsProvider;
use DevWizard\Textify\Providers\BaseProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

function bdConfig(): array
{
    return ['api_key' => 'k', 'apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c', 'username' => 'u', 'api_token' => 't', 'sender_id' => 'S'];
}

function bdProvider(string $class, array $config, Response $reply): BaseProvider
{
    $provider = new $class([...bdConfig(), ...$config]);

    (new ReflectionProperty($provider, 'client'))
        ->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler([$reply]))]));

    return $provider;
}

function bdClasses(): array
{
    return [
        AlphaSmsProvider::class,
        BulkSmsBdProvider::class,
        DhorolaSmsProvider::class,
        EsmsProvider::class,
        MimSmsProvider::class,
        ReveSmsProvider::class,
        SasBulkSmsProvider::class,
    ];
}

function bdCodeRows(): array
{
    $table = [
        [[ReveSmsProvider::class, SasBulkSmsProvider::class], '{"Status":"%s"}', [
            'AUTHENTICATION_FAILED' => ['108', '109', '-42', '-1', '-59'],
            'SERVER_ERROR' => ['101'],
            'INVALID_MESSAGE_CONTENT' => ['114'],
        ]],
        [[BulkSmsBdProvider::class], '%s error', [
            'SENDER_REJECTED' => ['1002'],
            'SERVER_ERROR' => ['1005'],
            'INSUFFICIENT_BALANCE' => ['1006', '1007'],
            'AUTHENTICATION_FAILED' => ['1011'],
        ]],
        [[DhorolaSmsProvider::class], '{"response":[{"status":%s}]}', [
            'INVALID_MESSAGE_CONTENT' => ['101'],
            'SENDER_REJECTED' => ['102'],
            'AUTHENTICATION_FAILED' => ['103', '104', '106', '107', '108', '109'],
            'INVALID_PHONE_NUMBER' => ['105'],
            'INSUFFICIENT_BALANCE' => ['1000'],
            'PROVIDER_ERROR' => ['2000', '2300', '3000', '4000'],
            'SERVER_ERROR' => ['3300'],
        ]],
    ];

    $rows = [];

    foreach ($table as [$classes, $body, $reasons]) {
        foreach ($classes as $class) {
            foreach ($reasons as $reason => $codes) {
                foreach ($codes as $code) {
                    $rows[class_basename($class).' '.$code] = [$class, sprintf($body, $code), $code, $reason];
                }
            }
        }
    }

    return $rows;
}

function bdUnreadableRows(): array
{
    $rows = [];

    foreach (bdClasses() as $class) {
        $rows[class_basename($class).' empty'] = [$class, ''];
        $rows[class_basename($class).' html'] = [$class, '<html>2026</html>'];
    }

    return $rows;
}

it('maps native codes', function (string $class, string $body, string $code, string $reason) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe($code)->and($response->getFailureReason())->toBe($reason);
})->with(bdCodeRows());

it('leaves an unknown native code without a reason', function (string $class, string $body, string $code) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->getErrorCode())->toBe($code)->and($response->getFailureReason())->toBeNull();
})->with([
    'reve' => [ReveSmsProvider::class, '{"Status":"1"}', '1'],
    'mimsms' => [MimSmsProvider::class, '{"statusCode":"999"}', '999'],
]);

it('treats an unreadable reply as unconfirmed', function (string $class, string $body) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isFailed())->toBeTrue()->and($response->getFailureReason())->toBe('UNCONFIRMED');
})->with(bdUnreadableRows());

it('accepts integer success codes', function (string $class, string $body) {
    $response = bdProvider($class, [], new Response(200, [], $body))->send(new TextifyMessage('01712345678', 'Hi'));

    expect($response->isSuccessful())->toBeTrue();
})->with([
    'reve' => [ReveSmsProvider::class, '{"Status":0}'],
    'mimsms' => [MimSmsProvider::class, '{"statusCode":200,"status":"Success"}'],
    'dhorola' => [DhorolaSmsProvider::class, '{"response":[{"status":"0","id":1}]}'],
    'bulksmsbd' => [BulkSmsBdProvider::class, '202'],
]);

it('honours connect_timeout', function (string $class) {
    $connectTimeout = fn (array $config) => (new ReflectionMethod($class, 'getClientConfig'))
        ->invoke(new $class([...bdConfig(), ...$config]))['connect_timeout'] ?? null;

    expect($connectTimeout(['connect_timeout' => 4]))->toBe(4)
        ->and($connectTimeout([]))->toBe(10);
})->with(bdClasses());
