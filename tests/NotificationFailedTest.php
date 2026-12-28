<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification as Notifications;

function failingNotification(TextifyResponse $reply): Notification
{
    app('textify.manager')->extend('a', new FakeProvider('a', [$reply]));

    return new class extends Notification
    {
        public function via(object $notifiable): array
        {
            return ['textify'];
        }

        public function toTextify(object $notifiable): array
        {
            return ['message' => 'Hi', 'driver' => 'a'];
        }
    };
}

it('fires NotificationFailed once for a failed SMS', function () {
    $events = [];
    Event::listen(NotificationFailed::class, function (NotificationFailed $event) use (&$events) {
        $events[] = $event;
    });
    Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$sent) {
        $sent = $event;
    });

    Notifications::route('textify', '01711111111')->notify(failingNotification(TextifyResponse::failed('no', 'X')));

    expect($events)->toHaveCount(1)
        ->and($events[0]->channel)->toBe('textify')
        ->and($events[0]->data['response']->getErrorMessage())->toBe('no')
        ->and($sent->response)->toBe($events[0]->data['response']);
});

it('stays quiet for a sent SMS', function () {
    Event::fake([NotificationFailed::class]);

    Notifications::route('textify', '01711111111')->notify(failingNotification(TextifyResponse::success('1')));

    Event::assertNotDispatched(NotificationFailed::class);
});

it('does not throw when a listener throws', function () {
    Event::listen(NotificationFailed::class, fn () => throw new RuntimeException('listener'));

    Notifications::route('textify', '01711111111')->notify(failingNotification(TextifyResponse::failed('no', 'X')));
})->throwsNoExceptions();
