<?php

declare(strict_types=1);

use DevWizard\Textify\Contracts\ActivityTrackerInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifySent;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Routing\FailureReason;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

function reveProviderReplying(Response|Throwable $reply, array $config = [], string $class = ReveSmsProvider::class): ReveSmsProvider
{
    $provider = new $class(['apikey' => 'key', 'secretkey' => 'secret', 'client_id' => 'client'] + $config);

    (new ReflectionProperty(ReveSmsProvider::class, 'client'))
        ->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler([$reply]))]));

    return $provider;
}

function failureHttpException(string $class, int $status): Throwable
{
    return new $class((string) $status, new Request('POST', 'http://sms.test'), new Response($status));
}

it('decides whether the next provider may be tried', function (FailureReason $reason, bool $default, bool $onTimeout, bool $noServerError) {
    expect($reason->allowsNextProvider(false, true))->toBe($default)
        ->and($reason->allowsNextProvider(true, true))->toBe($onTimeout)
        ->and($reason->allowsNextProvider(false, false))->toBe($noServerError);
})->with([
    [FailureReason::ConnectionFailed, true, true, true],
    [FailureReason::NetworkError, true, true, true],
    [FailureReason::RateLimitExceeded, true, true, true],
    [FailureReason::InsufficientBalance, true, true, true],
    [FailureReason::AuthenticationFailed, true, true, true],
    [FailureReason::SenderRejected, true, true, true],
    [FailureReason::ProviderError, true, true, true],
    [FailureReason::ProviderUnavailable, true, true, true],
    [FailureReason::ServerError, true, true, false],
    [FailureReason::Timeout, false, true, false],
    [FailureReason::Unconfirmed, false, true, false],
    [FailureReason::InvalidPhoneNumber, false, false, false],
    [FailureReason::InvalidMessageContent, false, false, false],
]);

it('knows which failures count against the circuit breaker', function () {
    $counting = [
        FailureReason::ConnectionFailed, FailureReason::NetworkError, FailureReason::RateLimitExceeded,
        FailureReason::ServerError, FailureReason::Timeout, FailureReason::Unconfirmed,
    ];
    $immediate = [FailureReason::InsufficientBalance, FailureReason::AuthenticationFailed];

    foreach (FailureReason::cases() as $reason) {
        expect($reason->countsTowardBreaker())->toBe(in_array($reason, $counting, true))
            ->and($reason->opensBreakerAtOnce())->toBe(in_array($reason, $immediate, true));
    }
});

it('reads the reason from a throwable', function (Closure $exception, FailureReason $expected) {
    expect(FailureReason::fromThrowable($exception()))->toBe($expected);
})->with([
    '503' => [fn () => failureHttpException(ServerException::class, 503), FailureReason::ServerError],
    '504' => [fn () => failureHttpException(ServerException::class, 504), FailureReason::Timeout],
    '401' => [fn () => failureHttpException(ClientException::class, 401), FailureReason::AuthenticationFailed],
    '403' => [fn () => failureHttpException(ClientException::class, 403), FailureReason::AuthenticationFailed],
    '429' => [fn () => failureHttpException(ClientException::class, 429), FailureReason::RateLimitExceeded],
    '400' => [fn () => failureHttpException(ClientException::class, 400), FailureReason::ProviderError],
    'connect error' => [fn () => new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'http://sms.test')), FailureReason::ConnectionFailed],
    'empty reply' => [fn () => new RequestException('cURL error 52: Empty reply from server', new Request('POST', 'http://sms.test')), FailureReason::Timeout],
    'empty reply on Guzzle 7' => [fn () => new ConnectException('cURL error 52: Empty reply from server', new Request('POST', 'http://sms.test')), FailureReason::Timeout],
    'error 520 is not error 52' => [fn () => new ConnectException('cURL error 520: unknown', new Request('POST', 'http://sms.test')), FailureReason::ConnectionFailed],
    'type error' => [fn () => new TypeError('boom'), FailureReason::Unconfirmed],
    'plain exception' => [fn () => new Exception('boom'), FailureReason::Unconfirmed],
    'wrapped connect error' => [fn () => new Exception('failed', 0, new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'http://sms.test'))), FailureReason::ConnectionFailed],
]);

it('keeps the public error code backwards compatible', function () {
    $generic = [
        FailureReason::AuthenticationFailed, FailureReason::RateLimitExceeded,
        FailureReason::Unconfirmed, FailureReason::ProviderUnavailable,
    ];

    foreach (FailureReason::cases() as $reason) {
        expect($reason->errorCode())->toBe(in_array($reason, $generic, true) ? 'PROVIDER_ERROR' : $reason->value);
    }
});

it('reads the reason from a response', function () {
    expect(FailureReason::fromResponse(TextifyResponse::failed(errorCode: '777', failureReason: 'TIMEOUT')))->toBe(FailureReason::Timeout)
        ->and(FailureReason::fromResponse(TextifyResponse::failed(errorCode: 'SERVER_ERROR')))->toBe(FailureReason::ServerError)
        ->and(FailureReason::fromResponse(TextifyResponse::failed(errorCode: '777')))->toBeNull()
        ->and(FailureReason::fromResponse(TextifyResponse::success('m1')))->toBeNull();
});

it('copies a response with routing details', function () {
    $original = TextifyResponse::failed('boom', '777', ['a' => 1]);
    $attempts = [['provider' => 'reve', 'error_code' => '777', 'failure_reason' => 'TIMEOUT']];
    $copy = $original->withFailureReason('TIMEOUT')->withRouting('reve', $attempts);

    expect($original->getFailureReason())->toBeNull()
        ->and($original->getProvider())->toBeNull()
        ->and($original->getAttempts())->toBe([])
        ->and($copy->getFailureReason())->toBe('TIMEOUT')
        ->and($copy->getProvider())->toBe('reve')
        ->and($copy->getAttempts())->toBe($attempts)
        ->and($copy->toArray())->toMatchArray([
            'errorCode' => '777', 'errorMessage' => 'boom', 'rawResponse' => ['a' => 1],
            'provider' => 'reve', 'failureReason' => 'TIMEOUT', 'attempts' => $attempts,
        ]);
});

it('reports success when a listener fails after the gateway accepted the SMS', function () {
    $failures = 0;
    Event::listen(TextifyFailed::class, function () use (&$failures) {
        $failures++;
    });
    Event::listen(TextifySent::class, fn () => throw new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'http://hook.test')));

    $response = reveProviderReplying(new Response(200, [], '{"Status":"0","Message_ID":"m1"}'))
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->isSuccessful())->toBeTrue()
        ->and($response->getMessageId())->toBe('m1')
        ->and($failures)->toBe(0);
});

it('reports the reason when the request throws', function () {
    $response = reveProviderReplying(failureHttpException(ClientException::class, 401))
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('PROVIDER_ERROR')
        ->and($response->getFailureReason())->toBe('AUTHENTICATION_FAILED');
});

it('lets config map a native code the package does not know', function () {
    $response = reveProviderReplying(new Response(200, [], '{"Status":"777"}'), ['error_codes' => ['777' => 'INSUFFICIENT_BALANCE']])
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('777')->and($response->getFailureReason())->toBe('INSUFFICIENT_BALANCE');
});

it('ignores an unknown reason in error_codes', function () {
    $response = reveProviderReplying(new Response(200, [], '{"Status":"777"}'), ['error_codes' => ['777' => 'NOPE']])
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('777')->and($response->getFailureReason())->toBeNull();
});

it('prefers a valid config mapping over the provider map', function (array $config, string $expected) {
    $class = get_class(new class(['apikey' => 'k', 'secretkey' => 's', 'client_id' => 'c']) extends ReveSmsProvider
    {
        protected function errorReasons(): array
        {
            return ['777' => FailureReason::SenderRejected];
        }
    });

    $response = reveProviderReplying(new Response(200, [], '{"Status":"777"}'), $config, $class)
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getFailureReason())->toBe($expected);
})->with([
    'provider map' => [[], 'SENDER_REJECTED'],
    'invalid config value' => [['error_codes' => ['777' => 'NOPE']], 'SENDER_REJECTED'],
    'non-string config value' => [['error_codes' => ['777' => ['NOPE']]], 'SENDER_REJECTED'],
    'config override' => [['error_codes' => ['777' => 'INSUFFICIENT_BALANCE']], 'INSUFFICIENT_BALANCE'],
]);

it('decodes only JSON arrays and objects', function (string $body, ?array $expected) {
    $decode = fn () => (new ReflectionMethod(ReveSmsProvider::class, 'decodeReply'))
        ->invoke(reveProviderReplying(new Response(200)), $body);

    $expected === null
        ? expect($decode)->toThrow(UnexpectedValueException::class)
        : expect($decode())->toBe($expected);
})->with([
    ['{"a":1}', ['a' => 1]],
    ['[]', []],
    ['<html>secret</html>', null],
    ['', null],
    ['"ok"', null],
    ['null', null],
]);

it('keeps the gateway rejection when a failure listener throws', function () {
    $calls = 0;
    Event::listen(TextifyFailed::class, function () use (&$calls) {
        $calls++;

        throw new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'http://hook.test'));
    });

    $response = reveProviderReplying(new Response(200, [], '{"Status":"1"}'))
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('1')
        ->and($response->getFailureReason())->toBe('PROVIDER_ERROR')
        ->and($calls)->toBe(1);
});

it('returns the timeout when a failure listener throws', function () {
    Event::listen(TextifyFailed::class, fn () => throw new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'http://hook.test')));

    $response = reveProviderReplying(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('POST', 'http://sms.test')))
        ->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('TIMEOUT')->and($response->getFailureReason())->toBe('TIMEOUT');
});

it('still dispatches TextifyFailed when the tracker cannot record a failure', function () {
    $calls = 0;
    Event::listen(TextifyFailed::class, function () use (&$calls) {
        $calls++;
    });
    $tracker = Mockery::mock(ActivityTrackerInterface::class)->shouldIgnoreMissing();
    $tracker->shouldReceive('trackFailed')->andThrow(new RuntimeException('tracker down'));
    $provider = reveProviderReplying(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('POST', 'http://sms.test')));
    (new ReflectionProperty($provider, 'activityTracker'))->setValue($provider, $tracker);

    $response = $provider->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->getErrorCode())->toBe('TIMEOUT')->and($calls)->toBe(1);
});

it('returns success when the tracker fails after the gateway accepted the SMS', function () {
    $tracker = Mockery::mock(ActivityTrackerInterface::class)->shouldIgnoreMissing();
    $tracker->shouldReceive('trackSent')->once()->andThrow(new RuntimeException('tracker down'));
    $provider = reveProviderReplying(new Response(200, [], '{"Status":"0","Message_ID":"m1"}'));
    (new ReflectionProperty($provider, 'activityTracker'))->setValue($provider, $tracker);

    $response = $provider->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->isSuccessful())->toBeTrue()->and($response->getMessageId())->toBe('m1');
});

function failingErrorLog(): void
{
    Log::getLogger()->pushHandler(new class(Level::Error) extends AbstractProcessingHandler
    {
        protected function write(LogRecord $record): void
        {
            throw new RuntimeException('log channel down');
        }
    });
}

it('keeps the send result when the log channel throws', function (Closure $reply, ?string $listenTo, bool $successful, ?string $code) {
    failingErrorLog();

    if ($listenTo !== null) {
        Event::listen($listenTo, fn () => throw new RuntimeException('listener down'));
    }

    $response = reveProviderReplying($reply())->send(new TextifyMessage('01712345678', 'Hello'));

    expect($response->isSuccessful())->toBe($successful)
        ->and($response->getErrorCode())->toBe($code)
        ->and($response->getFailureReason())->toBe($code);
})->with([
    'timeout' => [fn () => new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('POST', 'http://sms.test')), null, false, 'TIMEOUT'],
    'accepted SMS, TextifySent listener throws' => [fn () => new Response(200, [], '{"Status":"0","Message_ID":"m1"}'), TextifySent::class, true, null],
    'timeout, TextifyFailed listener throws' => [fn () => new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('POST', 'http://sms.test')), TextifyFailed::class, false, 'TIMEOUT'],
]);

it('fails over when the certificate is rejected', function (int $errno, FailureReason $expected) {
    $exception = new RequestException("cURL error {$errno}: SSL certificate problem", new Request('POST', 'https://sms.test'));

    expect(FailureReason::fromThrowable($exception))->toBe($expected)
        ->and(FailureReason::fromThrowable(new Exception('wrapped', 0, $exception)))->toBe($expected);
})->with([
    [51, FailureReason::ConnectionFailed],
    [60, FailureReason::ConnectionFailed],
    [83, FailureReason::ConnectionFailed],
    [90, FailureReason::ConnectionFailed],
    [91, FailureReason::ConnectionFailed],
    [600, FailureReason::Timeout],
]);

it('keeps an answered request out of the certificate rule', function () {
    $request = new Request('POST', 'https://sms.test');
    $class = class_exists('GuzzleHttp\\Exception\\ResponseException') ? 'GuzzleHttp\\Exception\\ResponseException' : RequestException::class;
    $exception = new $class('cURL error 60: late failure', $request, new Response(200));

    expect(FailureReason::fromThrowable($exception))->toBe(FailureReason::Timeout);
});
