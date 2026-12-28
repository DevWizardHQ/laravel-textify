<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Tests\Support\FakeProvider;
use DevWizard\Textify\TextifyManager;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('textify.default', 'a,b');
    config()->set('textify.fallback', null);
    Queue::fake();
});

/** @return array<string, FakeProvider> */
function queueFakes(array $replies = []): array
{
    $fakes = [];

    foreach (['a', 'b', 'c'] as $name) {
        $fakes[$name] = new FakeProvider($name, $replies[$name] ?? []);
        app('textify.manager')->extend($name, $fakes[$name]);
    }

    return $fakes;
}

/** @param array<string, FakeProvider> $fakes */
function queueCounts(array $fakes): array
{
    return array_values(array_map(fn (FakeProvider $fake): int => count($fake->sent), $fakes));
}

function queueDown(string $code = TextifyResponse::ERROR_CONNECTION_FAILED, ?string $reason = null): TextifyResponse
{
    return TextifyResponse::failed('down', $code, failureReason: $reason);
}

function queuedJob(): SendTextifyJob
{
    return Queue::pushed(SendTextifyJob::class)->last()->withFakeQueueInteractions();
}

function runQueued(): SendTextifyJob
{
    $job = queuedJob();
    $job->handle();

    return $job;
}

it('balances queued messages when the job runs', function () {
    $fakes = queueFakes();

    Textify::to(['01711111111', '01722222222'])->message('Hi')->queue();

    foreach (Queue::pushed(SendTextifyJob::class) as $job) {
        expect($job->balanced)->toBeTrue()
            ->and($job->provider)->toBe('a,b')
            ->and($job->fallbacks)->toBeNull();
        $job->handle();
    }

    expect(queueCounts($fakes))->toBe([1, 1, 0]);
});

it('keeps a queued via() on its provider first', function () {
    $fakes = queueFakes();

    Textify::via('b')->to('01711111111')->message('Hi')->queue();
    $job = runQueued();

    expect($job->balanced)->toBeFalse()
        ->and($job->provider)->toBe('b')
        ->and($job->fallbacks)->toBeNull()
        ->and(queueCounts($fakes))->toBe([0, 1, 0]);
});

it('queues the whole via() list', function () {
    queueFakes();

    Textify::via('b,c')->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->provider)->toBe('b,c')
        ->and(queuedJob()->balanced)->toBeFalse();
});

it('keeps an empty fallback() as a pin on the worker', function (string|array $none) {
    config()->set('textify.fallback', 'c');
    $fakes = queueFakes(['a' => [queueDown()]]);

    Textify::via('a')->fallback($none)->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->fallbacks)->toBe([])
        ->and(fn () => runQueued())->toThrow(TextifyException::class)
        ->and(queueCounts($fakes))->toBe([1, 0, 0]);
})->with([[[]], ['']]);

it('carries the sender map and fallbacks', function () {
    config()->set('textify.default', 'a');
    $fakes = queueFakes(['a' => [queueDown()]]);

    Textify::from(['a' => 'X', 'b' => 'Y'])->fallback('b')->to('01711111111')->message('Hi')->queue();
    $job = runQueued();

    expect($job->sender)->toBe(['a' => 'X', 'b' => 'Y'])
        ->and($job->message->from)->toBeNull()
        ->and($job->fallbacks)->toBe(['b'])
        ->and($fakes['a']->sent[0]->from)->toBe('X')
        ->and($fakes['b']->sent[0]->from)->toBe('Y');
});

it('passes the queued metadata to the provider', function () {
    $fakes = queueFakes();

    Textify::to([['to' => '01711111111', 'message' => 'Hi', 'from' => 'X', 'metadata' => ['order' => 7]]])->queue();
    runQueued()->assertNotFailed();

    expect($fakes['a']->sent[0]->metadata)->toBe(['order' => 7])
        ->and($fakes['a']->sent[0]->from)->toBe('X');
});

it('queues the own pool of a manager without live config', function (array $config, string $provider, array $fallbacks) {
    $own = new TextifyManager($config);

    foreach (queueFakes() as $name => $fake) {
        $own->extend($name, $fake);
    }

    $own->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->provider)->toBe($provider)
        ->and(queuedJob()->fallbacks)->toBe($fallbacks)
        ->and(queuedJob()->balanced)->toBeFalse();
})->with([
    'active and reserve' => [['default' => 'b,c', 'fallback' => 'a'], 'b,c', ['a']],
    'no reserve' => [['default' => 'b'], 'b', []],
    'reserve only' => [['fallback' => 'c'], 'c', ['c']],
]);

it('queues default for a manager with no provider at all', function () {
    (new TextifyManager([]))->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->provider)->toBe('default')
        ->and(queuedJob()->fallbacks)->toBeNull();
});

it('retries when the primary was unreachable and the backup refused', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    $fakes = queueFakes(['a' => [queueDown()], 'b' => [queueDown('1006', 'INSUFFICIENT_BALANCE')]]);

    Textify::to('01711111111')->message('Hi')->queue();
    $job = queuedJob();

    expect(fn () => $job->handle())->toThrow(TextifyException::class, '01711111111 failed (1006)')
        ->and(queueCounts($fakes))->toBe([1, 1, 0]);
    $job->assertNotFailed();
});

it('does not retry when the last attempt may have been sent', function (TextifyResponse $last) {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    config()->set('textify.queue.retry.provider_errors', true);
    queueFakes(['a' => [queueDown()], 'b' => [$last]]);

    Textify::to('01711111111')->message('Hi')->queue();

    runQueued()->assertFailed();
})->with([
    'timeout' => [fn () => queueDown(TextifyResponse::ERROR_TIMEOUT)],
    'unconfirmed' => [fn () => queueDown(TextifyResponse::ERROR_PROVIDER_ERROR, 'UNCONFIRMED')],
    'mapped timeout' => [fn () => queueDown('99', 'TIMEOUT')],
]);

it('follows the timeouts switch for an unconfirmed result', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.queue.retry.timeouts', true);
    queueFakes(['a' => [queueDown(TextifyResponse::ERROR_PROVIDER_ERROR, 'UNCONFIRMED')]]);

    Textify::to('01711111111')->message('Hi')->queue();

    expect(fn () => runQueued())->toThrow(TextifyException::class);
});

it('does not retry an earlier possibly sent attempt through provider_errors', function (string $code) {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    config()->set('textify.fallback_on_timeout', true);
    config()->set('textify.queue.retry.provider_errors', true);
    queueFakes([
        'a' => [queueDown($code, $code === TextifyResponse::ERROR_TIMEOUT ? null : 'UNCONFIRMED')],
        'b' => [queueDown()],
    ]);

    Textify::to('01711111111')->message('Hi')->queue();

    runQueued()->assertFailed();
})->with([TextifyResponse::ERROR_TIMEOUT, TextifyResponse::ERROR_PROVIDER_ERROR]);

function queueLegacyPayload(string $provider): SendTextifyJob
{
    $job = new SendTextifyJob(TextifyMessage::create('01711111111', 'Hi'), $provider);
    $job->sender = ['a' => 'X'];
    $job->fallbacks = [];
    $job->balanced = true;

    $payload = preg_replace(
        '/s:6:"sender";a:1:\{s:1:"a";s:1:"X";\}|s:9:"fallbacks";a:0:\{\}|s:8:"balanced";b:1;/',
        '',
        serialize($job),
        -1,
        $removed
    );
    $payload = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', fn (array $m): string => $m[1].($m[2] - $removed), $payload);

    expect($removed)->toBe(3);

    return unserialize($payload)->withFakeQueueInteractions();
}

it('runs a job queued before the upgrade', function (string $provider, array $counts) {
    config()->set('textify.default', 'a');
    $fakes = queueFakes();

    $job = queueLegacyPayload($provider);
    $job->handle();

    expect($job->sender)->toBeNull()
        ->and($job->fallbacks)->toBeNull()
        ->and($job->balanced)->toBeFalse()
        ->and(queueCounts($fakes))->toBe($counts);
})->with([
    'named' => ['b', [0, 1, 0]],
    'default' => ['default', [1, 0, 0]],
]);

it('never sends an old job through another provider when its own is gone', function () {
    $fakes = queueFakes();
    $job = queueLegacyPayload('removed');

    expect(fn () => $job->handle())->toThrow(TextifyException::class, 'removed')
        ->and(queueCounts($fakes))->toBe([0, 0, 0]);
});

it('names the last provider tried when several are active', function () {
    Event::fake();
    queueFakes(['a' => [queueDown()], 'b' => [queueDown(TextifyResponse::ERROR_TIMEOUT)]]);

    Textify::to('01711111111')->message('Hi')->queue();
    $job = runQueued();
    $job->assertFailed();

    $exception = new TextifyException('failed', 0, null, 'b');
    $job->failed($exception);
    $job->failed(new RuntimeException('killed'));

    Event::assertDispatched(TextifyJobFailed::class, fn (TextifyJobFailed $event): bool => $event->getProvider() === 'b');
    Event::assertDispatched(TextifyJobFailed::class, fn (TextifyJobFailed $event): bool => $event->getProvider() === 'a,b');
});

it('gives the job exception the last provider tried', function () {
    queueFakes(['a' => [queueDown()], 'b' => [queueDown()]]);

    Textify::to('01711111111')->message('Hi')->queue();

    expect(fn () => runQueued())->toThrow(fn (TextifyException $e) => expect($e->getProvider())->toBe('b'));
});

it('applies the retry rule to a provider that throws', function (Throwable $thrown, bool $retried) {
    config()->set('textify.default', 'a');
    queueFakes(['a' => [$thrown]]);

    Textify::to('01711111111')->message('Hi')->queue();
    $job = queuedJob();

    if ($retried) {
        expect(fn () => $job->handle())->toThrow($thrown::class, $thrown->getMessage());
        $job->assertNotFailed();
    } else {
        $job->handle();
        $job->assertFailedWith($thrown);
    }
})->with([
    'type error' => [fn () => new TypeError('bad reply'), false],
    'read timeout' => [fn () => new ConnectException('cURL error 28: Operation timed out after 30000 ms with 0 bytes received', new Request('POST', 'x')), false],
    'connect phase' => [fn () => new ConnectException('cURL error 7: Failed to connect', new Request('POST', 'x')), true],
]);

it('gives a direct caller the original exception', function () {
    config()->set('textify.default', 'a');
    queueFakes(['a' => [$thrown = new TypeError('bad reply')]]);

    expect(fn () => Textify::send('01711111111', 'Hi'))->toThrow(TypeError::class, 'bad reply');
});

it('rethrows a provider factory error', function () {
    config()->set('textify.default', 'a');
    app('textify.manager')->extend('a', fn () => throw new RuntimeException('no keys'));

    Textify::to('01711111111')->message('Hi')->queue();
    $job = queuedJob();

    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'no keys');
    $job->assertNotFailed();
});

it('ignores earlier attempts after an unmapped final code', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    queueFakes(['a' => [queueDown()], 'b' => [queueDown('208')]]);

    Textify::to('01711111111')->message('Hi')->queue();

    runQueued()->assertFailed();
});

it('keeps a reserve that is not registered on the manager', function (array $config, array $fallbacks) {
    (new TextifyManager($config))->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->fallbacks)->toBe($fallbacks);
})->with([
    'unregistered' => [['default' => 'b', 'fallback' => 'c, d'], ['c', 'd']],
    'local dropped' => [['default' => 'b', 'fallback' => ['log', 'c', 'array']], ['c']],
    'local active' => [['default' => 'log', 'fallback' => 'array'], []],
    'wrong type' => [['default' => 'b', 'fallback' => 5], []],
]);

it('queues a reserve standing in for an unregistered manager', function () {
    (new TextifyManager(['fallback' => 'log,c']))->to('01711111111')->message('Hi')->queue();

    expect(queuedJob()->provider)->toBe('c')
        ->and(queuedJob()->fallbacks)->toBe(['c']);
});

it('refuses to queue when only a local reserve is left', function () {
    config()->set('textify.default', 'typo');
    config()->set('textify.fallback', 'log');

    expect(fn () => Textify::to('01711111111')->message('Hi')->queue())
        ->toThrow(TextifyException::class, 'No usable SMS provider.');
    Queue::assertNothingPushed();
});

it('names the last provider tried by a balanced job', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    Event::fake();
    queueFakes();

    Textify::to('01711111111')->message('Hi')->queue();
    queuedJob()->failed(new TextifyException('failed', 0, null, 'b'));

    Event::assertDispatched(TextifyJobFailed::class, fn (TextifyJobFailed $event): bool => $event->getProvider() === 'b');
});

it('names the provider whose own exception failed the job', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    Event::fake();
    queueFakes(['a' => [queueDown()], 'b' => [$thrown = new TypeError('bad reply')]]);

    Textify::to('01711111111')->message('Hi')->queue();
    runQueued()->assertFailed()->failed($thrown);

    Event::assertDispatched(TextifyJobFailed::class, fn (TextifyJobFailed $event): bool => $event->getProvider() === 'b');
});

it('fails a bad number without a retry when the reserve cannot be created', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    app('textify.manager')->extend('a', new FakeProvider('a', accepts: fn () => false));
    app('textify.manager')->extend('b', fn () => throw new RuntimeException('no keys'));

    Textify::to('12345')->message('Hi')->queue();

    runQueued()->assertFailed();
});
