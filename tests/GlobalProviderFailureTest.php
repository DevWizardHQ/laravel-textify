<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\NexmoProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioProvider;
use DevWizard\Textify\Routing\FailureReason;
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
