<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Exceptions\TextifyException;

beforeEach(function () {
    ini_set('zend.exception_ignore_args', '0');
});

function failureException(): Throwable
{
    $throw = fn (Closure $argument) => throw new RuntimeException('GET https://gate.test/send?apikey=SECRET failed', 42);

    try {
        $throw(fn () => null);
    } catch (RuntimeException $exception) {
        return $exception;
    }
}

function failureEvent(string $class, ?Throwable $exception): object
{
    $message = new TextifyMessage('01712345678', 'Hi');

    return $class === TextifyFailed::class
        ? new TextifyFailed($message, TextifyResponse::failed('down'), 'mimsms', $exception)
        : new TextifyJobFailed($message, 'mimsms', $exception);
}

it('queues a redacted copy of the exception', function (string $class) {
    $exception = failureException();
    $event = failureEvent($class, $exception);

    $queued = unserialize(serialize($event));

    expect($event->exception)->toBe($exception)
        ->and($queued->exception::class)->toBe(TextifyException::class)
        ->and($queued->exception->getMessage())->toBe('GET https://gate.test/send failed')
        ->and($queued->exception->getCode())->toBe(42)
        ->and($queued->exception->getLine())->toBe($exception->getLine())
        ->and($queued->provider)->toBe('mimsms')
        ->and($queued->message->getTo())->toBe('01712345678');
})->with([TextifyFailed::class, TextifyJobFailed::class]);

it('queues a failure without an exception', function () {
    expect(unserialize(serialize(failureEvent(TextifyFailed::class, null)))->exception)->toBeNull();
});

it('reads a failure queued before the upgrade', function () {
    $properties = [
        'message' => new TextifyMessage('01712345678', 'Hi'),
        'response' => TextifyResponse::failed('down'),
        'provider' => 'mimsms',
        'exception' => null,
    ];
    $body = '';

    foreach ($properties as $name => $value) {
        $body .= serialize($name).serialize($value);
    }

    $event = unserialize(sprintf('O:%d:"%s":4:{%s}', strlen(TextifyFailed::class), TextifyFailed::class, $body));

    expect($event->provider)->toBe('mimsms')->and($event->response->getErrorMessage())->toBe('down');
});
