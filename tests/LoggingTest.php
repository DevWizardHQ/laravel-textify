<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Events\TextifySending;
use DevWizard\Textify\Events\TextifySent;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\LogProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;

function loggingSendAll(): array
{
    $replies = [
        new Response(200, [], '{"statusCode":"200","status":"Success"}'),
        new Response(200, [], '{"statusCode":"999"}'),
        new RuntimeException('boom'),
    ];
    $provider = new MimSmsProvider(['username' => 'u', 'apikey' => 'k']);
    (new ReflectionProperty($provider, 'client'))->setValue($provider, new Client(['handler' => HandlerStack::create(new MockHandler($replies))]));

    $responses = array_map(fn () => $provider->send(new TextifyMessage('01712345678', 'Hi')), $replies);

    (new SendTextifyJob(new TextifyMessage('01712345678', 'Hi'), 'mimsms'))->failed(new RuntimeException('job'));

    return array_map(fn ($response) => $response->isSuccessful(), $responses);
}

function loggingThrow(string $text): never
{
    throw new RuntimeException('boom');
}

function loggingChannel(): void
{
    config(['logging.channels.sms' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
}

/** @return list<string> */
function loggingMessages(string $channel): array
{
    return array_map(fn ($record) => $record->message, Log::channel($channel)->getLogger()->getHandlers()[0]->getRecords());
}

beforeEach(function () {
    config(['textify.logging.log_successful' => true]);
});

it('dispatches no events when events are disabled', function (mixed $enabled) {
    config(['textify.events.enabled' => $enabled]);
    Event::fake();

    loggingSendAll();

    Event::assertNotDispatched(TextifySending::class);
    Event::assertNotDispatched(TextifySent::class);
    Event::assertNotDispatched(TextifyFailed::class);
    Event::assertNotDispatched(TextifyJobFailed::class);
})->with([false, '0', 'off']);

it('dispatches events by default', function (array $events) {
    config(['textify.events' => $events]);
    Event::fake();

    loggingSendAll();

    Event::assertDispatchedTimes(TextifySending::class, 3);
    Event::assertDispatchedTimes(TextifySent::class, 1);
    Event::assertDispatchedTimes(TextifyFailed::class, 2);
    Event::assertDispatchedTimes(TextifyJobFailed::class, 1);
})->with(['missing key' => [[]], 'blank' => [['enabled' => '']], 'on' => [['enabled' => true]]]);

it('writes package logs to the configured channel', function () {
    loggingChannel();
    config(['textify.logging.log_channel' => 'sms']);

    loggingSendAll();

    expect(loggingMessages('sms'))->toContain(
        'Textify sending attempt',
        'Textify sent successfully',
        'Textify sending failed',
        'Textify sending failed with exception',
        'Textify Job Failed',
    );
});

it('writes to the default channel when no channel is set', function () {
    loggingChannel();
    config(['logging.default' => 'sms']);

    loggingSendAll();

    expect(config('textify.logging.log_channel'))->toBeNull()
        ->and(loggingMessages('sms'))->toContain('Textify sending attempt', 'Textify Job Failed');
});

it('silences per message logs when logging is disabled', function () {
    loggingChannel();
    config(['textify.logging.enabled' => false, 'textify.logging.log_channel' => 'sms']);

    loggingSendAll();

    expect(loggingMessages('sms'))->toBe(['Textify Job Failed']);
});

it('still logs a result that could not be reported when logging is disabled', function () {
    loggingChannel();
    config(['textify.logging.enabled' => false, 'textify.logging.log_channel' => 'sms']);
    Event::listen(TextifySent::class, fn () => throw new RuntimeException('listener'));

    loggingSendAll();

    expect(loggingMessages('sms'))->toContain('Textify failed after the provider replied');
});

it('sends even when the log channel is unknown', function () {
    config(['textify.logging.log_channel' => 'no-such-channel', 'logging.channels.emergency.path' => sys_get_temp_dir().'/textify-emergency.log']);

    expect(loggingSendAll())->toBe([true, false, false]);
});

it('keeps message text out of logged exception context', function () {
    $previous = ini_set('zend.exception_ignore_args', '0');
    $logged = [];
    Log::shouldReceive('log')->andReturnUsing(function (string $level, string $message, array $context) use (&$logged) {
        $logged[$message] = $context;
    });
    $provider = new class(['username' => 'u', 'apikey' => 'k']) extends MimSmsProvider
    {
        protected function sendRequest(TextifyMessage $message): array
        {
            loggingThrow($message->message);
        }
    };

    try {
        $provider->send(new TextifyMessage('01712345678', 'SecretText'));

        try {
            loggingThrow('SecretText');
        } catch (RuntimeException $exception) {
            (new SendTextifyJob(new TextifyMessage('01712345678', 'SecretText'), 'mimsms'))->failed($exception);
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }

    expect($logged)->toHaveKeys(['Textify sending failed with exception', 'Textify Job Failed'])
        ->and(json_encode($logged))->not->toContain('SecretText');
});

it('logs a blank log provider channel to the default', function () {
    config(['logging.channels.single' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

    (new LogProvider(['channel' => '']))->send(new TextifyMessage('01712345678', 'Hi'));

    expect(loggingMessages('single'))->toContain('SMS would be sent');
});
