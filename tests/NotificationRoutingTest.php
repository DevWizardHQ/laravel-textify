<?php

declare(strict_types=1);

use DevWizard\Textify\Channels\TextifyChannel;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Notifications\TextifyMessage;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Fluent;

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

it('sends nothing when a route method returns no number', function (object $notifiable) {
    $fakes = notificationFakes();

    $response = notificationSend(['message' => 'Hi', 'driver' => 'a'], $notifiable);

    expect($response)->toBeNull()->and($fakes['a']->sent)->toBe([]);
})->with([
    'route method null' => [fn () => new class
    {
        public string $phone_number = '01712345678';

        public function routeNotificationForTextify($notification): ?string
        {
            return null;
        }
    }],
    'route method empty, custom method has a number' => [fn () => new class
    {
        public function routeNotificationForTextify($notification): string
        {
            return '';
        }

        public function getTextifyPhoneNumber(): string
        {
            return '01712345678';
        }
    }],
    'custom method null' => [fn () => new class
    {
        public string $phone = '01712345678';

        public function getTextifyPhoneNumber(): ?string
        {
            return null;
        }
    }],
]);

it('sends an on-demand notification', function () {
    $fakes = notificationFakes();
    $notification = new class extends Notification
    {
        public function via($notifiable): array
        {
            return ['textify'];
        }

        public function toTextify($notifiable): array
        {
            return ['message' => 'Hi', 'driver' => 'a'];
        }
    };

    Illuminate\Support\Facades\Notification::route('textify', '01712345678')->notify($notification);

    expect($fakes['a']->sent)->toHaveCount(1)
        ->and($fakes['a']->sent[0]->to)->toBe('01712345678');
});

it('reads metadata only where it is reachable', function (object $data, array $expected) {
    config()->set('textify.default', 'a');
    $fakes = notificationFakes();

    notificationSend($data);

    expect($fakes['a']->sent[0]->metadata)->toBe($expected);
})->with([
    'protected method and public property' => [fn () => new class
    {
        public string $message = 'Hi';

        public string $driver = 'a';

        public array $metadata = ['order' => 7];

        protected function getMetadata(): array
        {
            return ['hidden' => true];
        }
    }, ['order' => 7]],
    'protected method only' => [fn () => new class
    {
        public string $message = 'Hi';

        public string $driver = 'a';

        protected function getMetadata(): array
        {
            return ['hidden' => true];
        }
    }, []],
    'value that is not an array' => [fn () => new class
    {
        public string $message = 'Hi';

        public string $driver = 'a';

        public string $metadata = 'order 7';
    }, []],
]);

it('sends the message "0"', function (mixed $data) {
    config()->set('textify.default', 'a');
    $fakes = notificationFakes();

    $response = notificationSend($data);

    $sent = [...array_column(ArrayProvider::getMessages(), 'message'), ...array_column($fakes['a']->sent, 'message')];

    expect($response->isSuccessful())->toBeTrue()->and($sent)->toBe(['0']);
})->with([
    'string' => ['0'],
    'array' => [['message' => '0', 'driver' => 'a']],
    'with metadata' => [['message' => '0', 'driver' => 'a', 'metadata' => ['order' => 7]]],
    'object' => [fn () => TextifyMessage::create('0', driver: 'a')],
]);

it('sends from an object with magic methods', function (object $data, array $metadata) {
    config()->set('textify.default', 'a');
    $fakes = notificationFakes();

    notificationSend($data);

    expect($fakes['a']->sent)->toHaveCount(1)
        ->and($fakes['a']->sent[0]->message)->toBe('Hi')
        ->and($fakes['a']->sent[0]->metadata)->toBe($metadata);
})->with([
    'model' => [fn () => (new class extends Model
    {
        protected $guarded = [];
    })->fill(['message' => 'Hi', 'driver' => 'a']), []],
    'model with a protected getMetadata' => [fn () => (new class extends Model
    {
        protected $guarded = [];

        protected function getMetadata(): array
        {
            return ['hidden' => true];
        }
    })->fill(['message' => 'Hi', 'driver' => 'a']), []],
    'fluent' => [fn () => new Fluent(['message' => 'Hi', 'driver' => 'a', 'metadata' => ['order' => 7]]), ['order' => 7]],
]);

it('treats a null or empty on-demand route as no SMS', function (?string $route) {
    $fakes = notificationFakes();

    $response = notificationSend(['message' => 'Hi', 'driver' => 'a'], (new AnonymousNotifiable)->route('textify', $route));

    expect($response)->toBeNull()->and($fakes['a']->sent)->toBe([]);
})->with([null, '']);

it('throws for an on-demand notification without a textify route', function () {
    notificationSend(['message' => 'Hi', 'driver' => 'a'], (new AnonymousNotifiable)->route('mail', 'a@b.test'));
})->throws(TextifyException::class, 'Unable to determine phone number');
