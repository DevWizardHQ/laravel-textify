<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\NexmoProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioProvider;
use DevWizard\Textify\Routing\FailureReason;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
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
    $config = (new ReflectionProperty(HttpClient::class, 'config'))->getValue($http);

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

function globalBare(string $provider): BaseProvider
{
    return (new ReflectionClass($provider))->newInstanceWithoutConstructor();
}

function globalParse(string $provider, array $reply): TextifyResponse
{
    return (new ReflectionMethod($provider, 'parseResponse'))->invoke(globalBare($provider), $reply);
}

it('accepts numbers written with separators', function (string $provider, string $number) {
    $instance = globalBare($provider);

    expect($instance->validatePhoneNumber($number))->toBeTrue()
        ->and($instance->formatPhoneNumber($number))->toStartWith('+');
})->with([TwilioProvider::class, NexmoProvider::class, TwilioPlaceholderProvider::class])
    ->with(['+1 (415) 555-2671', '+880 1712-345678', '+880.1712.345678']);

it('still needs a leading plus', function (string $provider, string $number) {
    expect(globalBare($provider)->validatePhoneNumber($number))->toBeFalse();
})->with([TwilioProvider::class, NexmoProvider::class])
    ->with(['01712345678', '880 1712-345678', '+0 171', '+880x1712345678']);

it('gives the install hint for any number without the Twilio SDK', function (string $number) {
    $response = (new TwilioPlaceholderProvider)->send(new TextifyMessage($number, 'Hi'));

    expect($response->getFailureReason())->toBe('PROVIDER_UNAVAILABLE')
        ->and($response->getErrorMessage())->toContain('composer require twilio/sdk');
})->with(['01712345678', '+8801712345678']);

it('reports an accepted SMS as sent', function (string $provider, array $reply) {
    expect(globalParse($provider, $reply)->getStatus())->toBe('sent');
})->with([
    'twilio' => [TwilioProvider::class, ['sid' => 'SM1', 'status' => 'sent']],
    'nexmo' => [NexmoProvider::class, ['message_id' => 'm1', 'status' => 0]],
]);

it('keeps delivered for a delivered Twilio reply', function () {
    expect(globalParse(TwilioProvider::class, ['sid' => 'SM1', 'status' => 'delivered'])->getStatus())->toBe('delivered');
});

it('treats a failed Twilio status as a failure', function (string $status, ?int $code, string $expected) {
    $response = globalParse(TwilioProvider::class, ['sid' => 'SM1', 'status' => $status, 'error_code' => $code]);

    expect($response->isFailed())->toBeTrue()
        ->and($response->getErrorCode())->toBe($expected)
        ->and($response->getFailureReason())->toBeNull();
})->with(['failed', 'undelivered'])->with([[null, 'TWILIO_ERROR'], [30008, '30008']]);

function globalVonageSend(string $text, array $parts): array
{
    $reply = new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'message-count' => (string) count($parts),
        'messages' => array_map(fn (string $price) => [
            'status' => '0', 'message-id' => 'm1', 'to' => '8801712345678',
            'remaining-balance' => '1', 'message-price' => $price, 'network' => '47001',
        ], $parts),
    ]));
    $instance = new NexmoProvider(['api_key' => 'k', 'api_secret' => 's', 'from' => 'x']);
    $mock = new MockHandler([$reply]);
    globalReflect(globalReflect(globalReflect($instance, 'vonageClient'), 'client'), 'config')['handler']->setHandler($mock);

    $response = $instance->send(new TextifyMessage('+8801712345678', $text));

    return [$response, (string) $mock->getLastRequest()->getBody()];
}

it('sends non GSM text to Vonage as unicode', function (string $text, string $type) {
    [$response, $body] = globalVonageSend($text, ['0.03']);

    expect($response->isSuccessful())->toBeTrue()->and(json_decode($body, true)['type'])->toBe($type);
})->with([['আমি বাংলা', 'unicode'], ["Hello {world} €5\n", 'text']])
    ->skip(! class_exists(Client::class), 'vonage/client not installed');

it('adds up the price of every Vonage part', function () {
    [$response] = globalVonageSend('Hi', ['0.03', '0.03', '0.03']);

    expect($response->getCost())->toBe(0.09);
})->skip(! class_exists(Client::class), 'vonage/client not installed');

function globalMissingSdkChain(string $placeholder): MockHandler
{
    $mock = new MockHandler([
        new Response(200, [], '{"statusCode":"200","status":"Success"}'),
        new Response(200, [], '{"statusCode":"200","status":"Success"}'),
    ]);
    $primary = new MimSmsProvider(['username' => 'u', 'apikey' => 'k']);
    (new ReflectionProperty($primary, 'client'))->setValue($primary, new HttpClient(['handler' => HandlerStack::create($mock)]));

    app('textify.manager')->extend('primary', $primary);
    app('textify.manager')->extend('spare', new $placeholder);
    config()->set('textify.default', 'primary');
    config()->set('textify.fallback', 'spare');

    return $mock;
}

dataset('placeholders', [
    'twilio' => [TwilioPlaceholderProvider::class, 'composer require twilio/sdk'],
    'nexmo' => [NexmoPlaceholderProvider::class, 'composer require vonage/client'],
]);

it('finishes a bulk send when the spare SDK is missing', function (string $placeholder, string $hint) {
    $mock = globalMissingSdkChain($placeholder);

    $responses = Textify::send(['01712345678', '0171', '01812345678'], 'Hi');

    expect($responses)->toHaveCount(3)
        ->and($mock->count())->toBe(0)
        ->and([$responses[0]->isSuccessful(), $responses[2]->isSuccessful()])->toBe([true, true])
        ->and($responses[1]->getFailureReason())->toBe('PROVIDER_UNAVAILABLE')
        ->and($responses[1]->getErrorMessage())->toContain($hint);
})->with('placeholders');

it('fails a queued bad number cleanly when the spare SDK is missing', function (string $placeholder) {
    Queue::fake();
    globalMissingSdkChain($placeholder);
    Textify::to('0171')->message('Hi')->queue();
    $job = Queue::pushed(SendTextifyJob::class)->last()->withFakeQueueInteractions();

    $job->handle();

    $job->assertFailed();
})->with('placeholders');

it('answers with the install hint when the placeholder is alone', function (string $placeholder, string $hint) {
    app('textify.manager')->extend('spare', new $placeholder);

    $response = Textify::via('spare')->fallback([])->send('0171', 'Hi');

    expect($response->getFailureReason())->toBe('PROVIDER_UNAVAILABLE')
        ->and($response->getErrorMessage())->toContain($hint);
})->with('placeholders');

function globalVonageReply(string ...$statuses): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'message-count' => (string) count($statuses),
        'messages' => array_map(fn (string $status) => [
            'status' => $status, 'message-id' => 'm1', 'to' => '8801712345678', 'error-text' => 'Throughput Rate Exceeded',
            'remaining-balance' => '1', 'message-price' => '0.1', 'network' => '47001',
        ], $statuses),
    ]));
}

it('fails a throttled Vonage SMS without sending it again', function (array $statuses, string $reason) {
    [$response] = globalMockedSend(NexmoProvider::class, globalVonageReply(...$statuses));

    expect($response->isFailed())->toBeTrue()
        ->and($response->getFailureReason())->toBe($reason)
        ->and($response->getErrorMessage())->toContain('Throughput Rate Exceeded');
})->with([
    'the whole message' => [['1'], 'RATE_LIMIT_EXCEEDED'],
    'a later part' => [['0', '1'], 'UNCONFIRMED'],
])->skip(! class_exists(Client::class), 'vonage/client not installed');

it('leaves other Vonage errors to the SDK', function () {
    [$response] = globalMockedSend(NexmoProvider::class, globalVonageReply('9', '1'));

    expect($response->getFailureReason())->toBe('INSUFFICIENT_BALANCE');
})->skip(! class_exists(Client::class), 'vonage/client not installed');
