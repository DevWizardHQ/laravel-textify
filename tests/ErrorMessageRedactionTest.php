<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Support\SafeLog;
use DevWizard\Textify\TextifyManager;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

const REDACTION_URL = 'https://sms.test/smsapi?api_key=FAKEKEY123&number=8801700000000&message=SecretText#frag';

function redactionProvider(string $class, Throwable $exception): object
{
    $provider = new $class(['api_key' => 'FAKEKEY123', 'sender_id' => 'ACME']);
    $property = new ReflectionProperty($provider, 'client');
    $property->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler([$exception]))]));

    return $provider;
}

function redactionLeaks(string $text): bool
{
    return preg_match('/FAKEKEY123|8801700000000|SecretText/', $text) === 1;
}

it('keeps the query string out of failed sends', function (string $class, Closure $exception, string $code) {
    Event::fake([TextifyFailed::class]);
    Log::spy();
    $logged = [];
    Log::shouldReceive('log', 'error', 'info')->andReturnUsing(function (mixed ...$arguments) use (&$logged) {
        $logged[] = json_encode($arguments);
    });

    $response = redactionProvider($class, $exception(new Request('GET', REDACTION_URL)))
        ->send(new TextifyMessage(to: '01700000000', message: 'SecretText'));

    $errors = implode("\n", array_filter($logged, fn (string $entry) => str_contains($entry, 'failed with exception')));

    expect($response->getErrorCode())->toBe($code)
        ->and($response->getErrorMessage())->toContain('cURL error', 'https://sms.test/smsapi')
        ->and(redactionLeaks($response->getErrorMessage()))->toBeFalse()
        ->and($errors)->toContain('cURL error', '"to":"01700000000"')
        ->and(redactionLeaks($errors))->toBeFalse();
    Event::assertDispatched(TextifyFailed::class, fn (TextifyFailed $event) => ! redactionLeaks(json_encode($event->response->toArray())));
})->with([BulkSmsBdProvider::class, DhorolaSmsProvider::class])->with([
    'connect' => [fn ($request) => new ConnectException('cURL error 7: Failed to connect (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.REDACTION_URL, $request), 'CONNECTION_FAILED'],
    'request' => [fn ($request) => new RequestException('cURL error 56: Recv failure for '.REDACTION_URL, $request), 'TIMEOUT'],
]);

it('removes queries and fragments and keeps the rest', function (string $message, string $expected) {
    expect(SafeLog::redact($message))->toBe($expected);
})->with([
    ['cURL error 6 for https://a.test/p?k=1', 'cURL error 6 for https://a.test/p'],
    ['Client error: `GET http://a.test:8080/p?k=it\'s` resulted in a `401`', 'Client error: `GET http://a.test:8080/p` resulted in a `401`'],
    ['see https://a.test/p#x and HTTPS://b.test?k=2 now', 'see https://a.test/p and HTTPS://b.test now'],
    ['nothing to hide?', 'nothing to hide?'],
]);

it('keeps the query string out of balance errors and job failure metadata', function () {
    $exception = new Exception('cURL error 7 for '.REDACTION_URL);
    $manager = new TextifyManager(['default' => 'x']);
    $manager->extend('x', fn () => throw $exception);
    $event = new TextifyJobFailed(new TextifyMessage(to: '01700000000', message: 'hi'), 'x', $exception);

    expect(fn () => $manager->getBalance())->toThrow(fn (Exception $e) => expect(redactionLeaks($e->getMessage()))->toBeFalse())
        ->and(redactionLeaks($event->getErrorMessage().$event->getMetadata()['error_message']))->toBeFalse();
});
