<?php

declare(strict_types=1);

use DevWizard\Textify\Channels\TextifyChannel;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Notifications\TextifyMessage;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Notifications\Notification;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('textify.default', 'a,b');
    config()->set('textify.fallback', null);
    ArrayProvider::clearMessages();
});

/** @return array<string, FakeProvider> */
function notificationFakes(array $replies = []): array
{
    $fakes = [];

    foreach (['a', 'b'] as $name) {
        $fakes[$name] = new FakeProvider($name, $replies[$name] ?? []);
        app('textify.manager')->extend($name, $fakes[$name]);
    }

    return $fakes;
}

function notificationSend(mixed $data, ?object $notifiable = null): mixed
{
    $notification = new class($data) extends Notification
    {
        public function __construct(private mixed $data) {}

        public function toTextify($notifiable): mixed
        {
            return $this->data;
        }
    };

    $notifiable ??= (object) ['phone' => '01712345678'];

    return app(TextifyChannel::class)->send($notifiable, $notification);
}

it('falls over a provider list with a sender per provider', function (mixed $data) {
    $fakes = notificationFakes(['a' => [TextifyResponse::failed('down', TextifyResponse::ERROR_CONNECTION_FAILED)]]);

    $response = notificationSend($data);

    expect($response->getProvider())->toBe('b')
        ->and($fakes['a']->sent[0]->from)->toBe('X')
        ->and($fakes['b']->sent[0]->from)->toBe('Y');
})->with([
    'object' => [fn () => TextifyMessage::create('Hi', ['a' => 'X', 'b' => 'Y'], ['a', 'b'])],
    'fluent' => [fn () => TextifyMessage::create('Hi')->from(['a' => 'X', 'b' => 'Y'])->driver(['a', 'b'])],
    'array' => [['message' => 'Hi', 'driver' => 'a,b', 'from' => ['a' => 'X', 'b' => 'Y']]],
]);

it('passes notification metadata to the provider', function (mixed $data) {
    $fakes = notificationFakes();

    $response = notificationSend($data);

    expect($response)->toBeInstanceOf(TextifyResponse::class)
        ->and($fakes['a']->sent[0]->metadata)->toBe(['order' => 7]);
})->with([
    'object' => [fn () => TextifyMessage::create('Hi', driver: 'a', metadata: ['order' => 7])],
    'array' => [['message' => 'Hi', 'driver' => 'a', 'metadata' => ['order' => 7]]],
]);

it('accepts an integer phone number', function (object $notifiable) {
    $fakes = notificationFakes();

    notificationSend(['message' => 'Hi', 'driver' => 'a'], $notifiable);

    expect($fakes['a']->sent[0]->to)->toBe('8801712345678');
})->with([
    'attribute' => [fn () => (object) ['phone' => 8801712345678]],
    'route method' => [fn () => new class
    {
        public function routeNotificationForTextify($notification): int
        {
            return 8801712345678;
        }
    }],
    'custom method' => [fn () => new class
    {
        public function getTextifyPhoneNumber(): int
        {
            return 8801712345678;
        }
    }],
]);

it('treats a blank driver as no driver', function (string|array $driver) {
    $fakes = notificationFakes();

    notificationSend(['message' => 'Hi', 'driver' => $driver]);

    expect(ArrayProvider::getMessages())->toHaveCount(1)
        ->and($fakes['a']->sent)->toBe([]);
})->with(['', '  ', [[]], [['', ' ']]]);
