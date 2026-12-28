<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Factories\TextifyLoggerFactory;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Providers\TextifyProvider;

it('reads a NAN retry switch as its default', function (string $switch, string $code, bool $default) {
    config()->set("textify.queue.retry.{$switch}", NAN);
    $job = new SendTextifyJob(TextifyMessage::create('01711111111', 'Hi'));

    expect((new ReflectionMethod($job, 'shouldRetry'))->invoke($job, $code))->toBe($default);
})->with([
    ['connection_errors', TextifyResponse::ERROR_CONNECTION_FAILED, true],
    ['server_errors', TextifyResponse::ERROR_SERVER_ERROR, true],
    ['timeouts', TextifyResponse::ERROR_TIMEOUT, false],
    ['provider_errors', TextifyResponse::ERROR_PROVIDER_ERROR, false],
]);

it('sends with NAN in the boolean settings', function (string $key) {
    config()->set($key, NAN);

    expect((new ArrayProvider)->send(new TextifyMessage('01711111111', 'Hello'))->isSuccessful())->toBeTrue();
})->with([
    'textify.activity_tracking.enabled',
    'textify.validation.message.required',
    'textify.logging.log_successful',
]);

it('reports a failure with NAN as log_failed', function () {
    config()->set('textify.logging.log_failed', NAN);
    $provider = new class extends TextifyProvider
    {
        public function getProviderName(): string
        {
            return 'x';
        }

        protected function sendSms(TextifyMessage $message): array
        {
            return [];
        }

        protected function parseApiResponse(array $response): TextifyResponse
        {
            return TextifyResponse::failed('no', 'X');
        }
    };

    expect($provider->send(new TextifyMessage('01711111111', 'Hello'))->getErrorMessage())->toBe('no');
});

it('builds a logger with NAN as logging.enabled', function () {
    config()->set('textify.logging.enabled', NAN);

    expect(TextifyLoggerFactory::createFromConfig())->not->toBeNull();
});
