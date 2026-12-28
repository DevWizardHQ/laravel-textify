<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Providers\TextifyProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

function echoingProvider(bool $throws): TextifyProvider
{
    return new class(['throws' => $throws]) extends TextifyProvider
    {
        public function getProviderName(): string
        {
            return 'echo';
        }

        protected function sendSms(TextifyMessage $message): array
        {
            return $this->config['throws']
                ? throw new RuntimeException("rejected: {$message->message}")
                : ['error' => "rejected: {$message->message}"];
        }

        protected function parseApiResponse(array $response): TextifyResponse
        {
            return TextifyResponse::failed($response['error'], 'X');
        }
    };
}

it('removes an echoed SMS text from the error', function (bool $throws) {
    $logged = [];
    Log::listen(function ($log) use (&$logged) {
        $logged[] = json_encode([$log->message, $log->context]);
    });
    Event::fake([TextifyFailed::class]);

    $response = echoingProvider($throws)->send(new TextifyMessage('01711111111', 'Code 481516'));

    expect($response->getErrorMessage())->toBe('rejected: [message]')
        ->and($response->getErrorCode())->not->toBeNull()
        ->and(implode($logged))->not->toContain('481516')->toContain('[message]');
    Event::assertDispatched(TextifyFailed::class, fn (TextifyFailed $event) => $event->response->getErrorMessage() === 'rejected: [message]');
})->with([true, false]);

it('leaves a text under six characters alone', function () {
    expect(echoingProvider(false)->send(new TextifyMessage('01711111111', 'eject'))->getErrorMessage())
        ->toBe('rejected: eject');
});
