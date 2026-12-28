<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\NexmoProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioProvider;
use DevWizard\Textify\Routing\FailureReason;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Twilio\Exceptions\RestException;
use Vonage\Client;

function globalFailureReason(string $provider, Throwable $exception): FailureReason
{
    $instance = (new ReflectionClass($provider))->newInstanceWithoutConstructor();

    return (new ReflectionMethod($provider, 'failureReasonFor'))->invoke($instance, $exception);
}

it('marks a missing SDK as unavailable', function (BaseProvider $provider) {
    $response = $provider->send(new TextifyMessage('+8801712345678', 'Hi'));

    expect($response->isSuccessful())->toBeFalse()
        ->and($response->getFailureReason())->toBe('PROVIDER_UNAVAILABLE')
        ->and($response->getErrorCode())->toBe('PROVIDER_ERROR');
})->with([
    'twilio' => fn () => new TwilioPlaceholderProvider,
    'nexmo' => fn () => new NexmoPlaceholderProvider,
]);

it('classifies Twilio REST errors', function (int $status, FailureReason $reason) {
    $exception = new RestException('nope', 20000, $status);

    expect(globalFailureReason(TwilioProvider::class, $exception))->toBe($reason)
        ->and(globalFailureReason(TwilioProvider::class, new RuntimeException('wrapped', 0, $exception)))->toBe($reason);
})->with([
    [401, FailureReason::AuthenticationFailed],
    [429, FailureReason::RateLimitExceeded],
    [500, FailureReason::ServerError],
    [504, FailureReason::Timeout],
    [400, FailureReason::ProviderError],
])->skip(! class_exists(Twilio\Rest\Client::class), 'twilio/sdk not installed');

it('classifies Vonage errors', function (string $class, int $code, FailureReason $reason) {
    $class = class_exists("Vonage\\Client\\Exception\\{$class}Exception") ? "{$class}Exception" : $class;
    $class = "Vonage\\Client\\Exception\\{$class}";
    $exception = new $class('nope', $code);

    expect(globalFailureReason(NexmoProvider::class, $exception))->toBe($reason)
        ->and(globalFailureReason(NexmoProvider::class, new RuntimeException('wrapped', 0, $exception)))->toBe($reason);
})->with([
    ['Request', 4, FailureReason::AuthenticationFailed],
    ['Request', 9, FailureReason::InsufficientBalance],
    ['Request', 15, FailureReason::SenderRejected],
    ['Server', 5, FailureReason::ServerError],
    ['ThrottleException', 1, FailureReason::RateLimitExceeded],
    ['Request', 6, FailureReason::ProviderError],
    ['Request', 0, FailureReason::Unconfirmed],
])->skip(! class_exists(Client::class), 'vonage/client not installed');

function globalVonageError(string $name, int $code, mixed $entity): Throwable
{
    $class = class_exists("Vonage\\Client\\Exception\\{$name}Exception") ? "{$name}Exception" : $name;
    $class = "Vonage\\Client\\Exception\\{$class}";
    $exception = new $class('nope', $code);
    $exception->setEntity($entity);

    return $exception;
}

it('treats a partly accepted Vonage message as unconfirmed', function (string $name, int|string $accepted) {
    $exception = globalVonageError($name, 9, ['messages' => [['status' => $accepted], ['status' => '9']]]);

    expect(globalFailureReason(NexmoProvider::class, new RuntimeException('wrapped', 0, $exception)))
        ->toBe(FailureReason::Unconfirmed);
})->with(['Request', 'Server'])->with(['0', 0])
    ->skip(! class_exists(Client::class), 'vonage/client not installed');

it('keeps the Vonage code when no part was accepted', function (mixed $entity) {
    expect(globalFailureReason(NexmoProvider::class, globalVonageError('Request', 9, $entity)))
        ->toBe(FailureReason::InsufficientBalance);
})->with([
    'single part' => [['messages' => [['status' => '9']]]],
    'no entity' => [null],
    'text entity' => ['nope'],
    'text messages' => [['messages' => 'nope']],
    'text part' => [['messages' => ['nope']]],
])->skip(! class_exists(Client::class), 'vonage/client not installed');

it('leaves TLS verification on for Vonage', function () {
    $provider = new NexmoProvider(['api_key' => 'k', 'api_secret' => 's', 'from' => 'x', 'verify_ssl' => false]);
    $vonage = (new ReflectionProperty(NexmoProvider::class, 'vonageClient'))->getValue($provider);
    $http = (new ReflectionProperty(Client::class, 'client'))->getValue($vonage);
    $config = (new ReflectionProperty(GuzzleHttp\Client::class, 'config'))->getValue($http);

    expect($config['verify'])->not->toBeFalse();
})->skip(! class_exists(Client::class), 'vonage/client not installed');

function globalReflect(object $object, string $property): mixed
{
    return (new ReflectionProperty($object, $property))->getValue($object);
}

function globalMockedSend(string $provider, mixed $reply): array
{
    $instance = new $provider([
        'account_sid' => 'AC'.str_repeat('0', 32),
        'auth_token' => 'token',
        'api_key' => 'key',
        'api_secret' => 'secret',
        'from' => '+15005550006',
        'timeout' => 7,
        'connect_timeout' => 3,
    ]);

    $http = $provider === TwilioProvider::class
        ? globalReflect(globalReflect($instance, 'twilioClient'), 'httpClient')
        : globalReflect($instance, 'vonageClient');

    $mock = new MockHandler([$reply]);
    globalReflect(globalReflect($http, 'client'), 'config')['handler']->setHandler($mock);

    return [$instance->send(new TextifyMessage('+8801712345678', 'Hi')), $mock->getLastOptions()];
}

function globalExpectSend(string $provider, int|string $reply, string $reason): void
{
    $reply = is_int($reply)
        ? new Response($reply, [], '<html></html>')
        : new ConnectException($reply, new Request('POST', 'https://gateway.test'));

    [$response, $options] = globalMockedSend($provider, $reply);

    expect($response->isSuccessful())->toBeFalse()
        ->and($response->getFailureReason())->toBe($reason)
        ->and($options['timeout'])->toBe(7)
        ->and($options['connect_timeout'])->toBe(3)
        ->and($options['verify'] ?? true)->not->toBeFalse();
}

it('classifies a failed Vonage send', function (int|string $reply, string $reason) {
    globalExpectSend(NexmoProvider::class, $reply, $reason);
})->with([
    [503, 'SERVER_ERROR'],
    [504, 'TIMEOUT'],
    [401, 'AUTHENTICATION_FAILED'],
    [429, 'RATE_LIMIT_EXCEEDED'],
    ['cURL error 7: Failed to connect', 'CONNECTION_FAILED'],
])->skip(! class_exists(Client::class), 'vonage/client not installed');

it('keeps an unreadable 2xx Vonage reply unconfirmed', function () {
    globalExpectSend(NexmoProvider::class, 200, 'UNCONFIRMED');
})->skip(! class_exists(Client::class), 'vonage/client not installed');

it('classifies a failed Twilio send', function (int|string $reply, string $reason) {
    globalExpectSend(TwilioProvider::class, $reply, $reason);
})->with([
    [503, 'SERVER_ERROR'],
    [504, 'TIMEOUT'],
    ['cURL error 7: Failed to connect', 'CONNECTION_FAILED'],
])->skip(! class_exists(Twilio\Rest\Client::class), 'twilio/sdk not installed');
