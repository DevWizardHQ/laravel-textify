<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Tests\Support\FakeProvider;
use DevWizard\Textify\TextifyManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', null);
});

/** @return array<string, FakeProvider> */
function managerFakes(array $replies = []): array
{
    $fakes = [];

    foreach (['a', 'b', 'c'] as $name) {
        $fakes[$name] = new FakeProvider($name, $replies[$name] ?? []);
        app('textify.manager')->extend($name, $fakes[$name]);
    }

    return $fakes;
}

function managerDown(string $code = TextifyResponse::ERROR_CONNECTION_FAILED): TextifyResponse
{
    return TextifyResponse::failed('down', $code);
}

/** @param array<string, FakeProvider> $fakes */
function managerCounts(array $fakes): array
{
    return array_values(array_map(fn (FakeProvider $fake): int => count($fake->sent), $fakes));
}

it('send() falls back without any extra call', function (string $method) {
    config()->set('textify.fallback', 'b');
    $fakes = managerFakes(['a' => [managerDown()]]);

    $response = Textify::manager()->{$method}('01711111111', 'Hi');

    expect($response->isSuccessful())->toBeTrue()
        ->and($response->getProvider())->toBe('b')
        ->and(managerCounts($fakes))->toBe([1, 1, 0]);
})->with(['send', 'sendWithFallback']);

it('balances each recipient of a bulk send', function () {
    config()->set('textify.default', 'a,b');
    $fakes = managerFakes();

    Textify::send(['01711111111', '01722222222'], 'Hi');

    expect(managerCounts($fakes))->toBe([1, 1, 0]);
});

it('keeps one recipient failure from affecting the others in a bulk send', function () {
    $fakes = managerFakes(['a' => [managerDown()]]);

    $responses = Textify::send(['01711111111', '01722222222'], 'Hi');

    expect($responses[0]->isFailed())->toBeTrue()
        ->and($responses[1]->isSuccessful())->toBeTrue()
        ->and(count($fakes['a']->sent))->toBe(2);
});

it('keeps the sender for structured bulk sends', function () {
    config()->set('textify.senders', ['brand' => ['a' => 'A-NAME']]);
    $fakes = managerFakes();
    $row = ['to' => '01711111111', 'message' => 'Hi'];

    Textify::from('X')->send([$row, [...$row, 'from' => 'Y'], [...$row, 'from' => ['a' => 'Z']], [...$row, 'from' => ' ']]);
    Textify::to([$row])->from(['a' => 'W'])->send();
    Textify::send([$row], null, 'brand');

    expect(array_column($fakes['a']->sent, 'from'))->toBe(['X', 'Y', 'Z', 'X', 'W', 'A-NAME']);
});

it('keeps metadata', function () {
    $fakes = managerFakes();

    Textify::send([['to' => '01711111111', 'message' => 'Hi', 'metadata' => ['order' => 7]]]);

    expect($fakes['a']->sent[0]->metadata)->toBe(['order' => 7]);
});

it('treats a blank sender as none and lets send() win over from()', function () {
    $fakes = managerFakes();

    Textify::from('')->send('01711111111', 'Hi');
    Textify::from('  ')->send('01711111111', 'Hi');
    Textify::from('X')->send('01711111111', 'Hi', 'Y');
    Textify::from('X')->send('01711111111', 'Hi', ' ');

    expect(array_column($fakes['a']->sent, 'from'))->toBe([null, null, 'Y', 'X']);
});

it('does not leak fallback or via into the shared instance', function () {
    $fakes = managerFakes(['a' => [managerDown()]]);

    Textify::fallback('b');
    Textify::via('b')->send('01711111111', 'Hi');
    $response = Textify::send('01711111111', 'Hi');

    expect($response->isFailed())->toBeTrue()
        ->and(managerCounts($fakes))->toBe([1, 1, 0]);
});

it('accepts comma lists', function (string|array $fallback, string|array $via) {
    $fakes = managerFakes(['a' => [managerDown()], 'b' => [managerDown()]]);

    expect(Textify::fallback($fallback)->send('01711111111', 'Hi')->getProvider())->toBe('c');

    Textify::via($via)->send('01722222222', 'Hi');
    Textify::driver($via)->send('01733333333', 'Hi');

    expect(managerCounts($fakes))->toBe([2, 2, 1]);
})->with([
    ['b, c,', 'a, b'],
    [['b', ' c', 'b'], ['a', '', 'b', 'a']],
]);

it('pins to the via() provider when the fallback is empty', function (string|array $none) {
    config()->set('textify.default', 'b');
    config()->set('textify.fallback', 'c');
    $fakes = managerFakes(['a' => [managerDown()]]);

    $response = Textify::via('a')->fallback($none)->send('01711111111', 'Hi');

    expect($response->isFailed())->toBeTrue()
        ->and(managerCounts($fakes))->toBe([1, 0, 0]);
})->with([[[]], ['']]);

it('drops a fallback() with only unknown names and keeps sending', function () {
    Log::spy();
    config()->set('textify.fallback', 'b');
    $fakes = managerFakes(['a' => [managerDown()]]);

    $response = Textify::fallback('typo')->send('01711111111', 'Hi');

    expect($response->getProvider())->toBe('b')
        ->and(managerCounts($fakes))->toBe([1, 1, 0]);
    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message): bool => $level === 'warning' && str_contains($message, 'unknown'));
});

it('throws for an unknown via() provider', function (string|array $driver) {
    managerFakes();

    Textify::via($driver);
})->with(['typo', 'typo,other', [[]]])->throws(TextifyException::class);

it('drops only the unknown names of a via() list', function () {
    $fakes = managerFakes();

    Textify::via('typo,b')->send('01711111111', 'Hi');

    expect(managerCounts($fakes))->toBe([0, 1, 0]);
});

it('never sends a second SMS after a timeout when fallback_on_timeout is mistyped', function (mixed $value) {
    config()->set('textify.fallback', 'b');
    config()->set('textify.fallback_on_timeout', $value);
    $fakes = managerFakes(['a' => [managerDown(TextifyResponse::ERROR_TIMEOUT)]]);

    Textify::sendWithFallback('01711111111', 'Hi');

    $manager = new class(['fallback_on_timeout' => $value]) extends TextifyManager
    {
        public function usesFallback(TextifyResponse $response): bool
        {
            return $this->shouldUseFallback($response);
        }
    };

    expect(managerCounts($fakes))->toBe([1, 0, 0])
        ->and($manager->usesFallback(managerDown(TextifyResponse::ERROR_TIMEOUT)))->toBeFalse();
})->with(['flase', 'off', 'false']);

it('judges an unconfirmed response by its failure reason', function () {
    $manager = new class extends TextifyManager
    {
        public function usesFallback(TextifyResponse $response): bool
        {
            return $this->shouldUseFallback($response);
        }
    };

    expect($manager->usesFallback(TextifyResponse::failed(errorCode: TextifyResponse::ERROR_PROVIDER_ERROR, failureReason: 'UNCONFIRMED')))->toBeFalse();
});

it('reads runtime config', function () {
    $fakes = managerFakes();

    config(['textify.default' => 'b']);
    Textify::send('01711111111', 'Hi');

    expect(managerCounts($fakes))->toBe([0, 1, 0])
        ->and(app('textify.manager')->getDriver())->toBe($fakes['b']);
});

it('keeps the constructor array without live config', function () {
    $manager = new TextifyManager(['default' => 'x']);
    $manager->extend('x', $fake = new FakeProvider('x'));

    $manager->send('01711111111', 'Hi');

    expect($fake->sent)->toHaveCount(1)
        ->and($manager->getDriver())->toBe($fake);
});

it('keeps extend() working after a send', function () {
    managerFakes();
    Textify::send('01711111111', 'Hi');

    app('textify.manager')->extend('a', $replacement = new FakeProvider('a'));
    Textify::send('01722222222', 'Hi');

    expect($replacement->sent)->toHaveCount(1);
});

it('behaves as before with one provider and no fallback', function () {
    managerFakes(['a' => [TextifyResponse::failed('nope', '-59')]]);

    expect(Textify::send('01711111111', 'Hi')->getErrorCode())->toBe('-59');

    app('textify.manager')->extend('a', fn () => throw new RuntimeException('no keys'));

    expect(fn () => Textify::send('01711111111', 'Hi'))->toThrow(RuntimeException::class, 'no keys');
});

it('delivers a queued send', function () {
    config()->set('queue.default', 'sync');
    config()->set('textify.default', 'a,b');
    $fakes = managerFakes();

    Textify::to(['01711111111', '01722222222'])->message('Hi')->from('X')->queue();

    expect(managerCounts($fakes))->toBe([1, 1, 0])
        ->and($fakes['a']->sent[0]->from)->toBe('X');
});

it('queues the provider list and the sender', function (Closure $prepare, string $provider, string|array|null $sender) {
    Queue::fake();
    config()->set('textify.senders', ['brand' => ['b' => 'B-BRAND']]);
    managerFakes();

    $prepare(Textify::to('01711111111')->message('Hi'))->queue();

    Queue::assertPushed(SendTextifyJob::class, fn (SendTextifyJob $job): bool => $job->provider === $provider && ($job->sender ?? $job->message->from) === $sender);
})->with([
    'no via' => [fn ($textify) => $textify, 'a', null],
    'several via' => [fn ($textify) => $textify->via('b,c'), 'b,c', null],
    'sender key' => [fn ($textify) => $textify->from('brand'), 'a', 'brand'],
    'sender array' => [fn ($textify) => $textify->from(['a' => 'A-NAME', 'b' => 'B-NAME']), 'a', ['a' => 'A-NAME', 'b' => 'B-NAME']],
    'sender array with via' => [fn ($textify) => $textify->via('b')->from(['a' => 'A-NAME', 'b' => 'B-NAME']), 'b', ['a' => 'A-NAME', 'b' => 'B-NAME']],
    'blank sender' => [fn ($textify) => $textify->from(' '), 'a', null],
]);

it('queues the own providers of a manager without live config', function (Closure $prepare) {
    config()->set('queue.default', 'sync');
    $fakes = managerFakes();
    $own = new TextifyManager(['default' => 'b,c']);

    $prepare($own->to('01711111111')->message('Hi'))->queue();

    expect(managerCounts($fakes))->toBe([0, 1, 0]);

    Queue::fake();
    $prepare($own->to('01711111111')->message('Hi'))->queue();

    Queue::assertPushed(SendTextifyJob::class, fn (SendTextifyJob $job): bool => $job->provider === 'b,c');
})->with([
    'no sender' => [fn ($textify) => $textify],
    'plain sender' => [fn ($textify) => $textify->from('X')],
    'sender array' => [fn ($textify) => $textify->from(['b' => 'B-NAME'])],
]);

it('leaves the provider to the worker with live config', function () {
    Queue::fake();
    $fakes = managerFakes();

    Textify::to('01711111111')->message('Hi')->queue();

    $job = Queue::pushed(SendTextifyJob::class)->first();
    config()->set('textify.default', 'b');
    $job->handle();

    expect($job->provider)->toBe('a')
        ->and($job->balanced)->toBeTrue()
        ->and(managerCounts($fakes))->toBe([0, 1, 0]);
});

it('reports config problems once per send and still rotates every recipient', function (Closure $send) {
    Log::spy();
    config()->set('textify.default', 'a,b');
    config()->set('textify.fallback', 'typo');
    $fakes = managerFakes();

    $send(['01711111111', '01722222222', '01733333333']);

    expect(managerCounts($fakes))->toBe([2, 1, 0]);
    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message): bool => str_contains($message, 'typo'))->once();
})->with([
    'simple bulk' => [fn (array $numbers) => Textify::send($numbers, 'Hi')],
    'structured bulk' => [fn (array $numbers) => Textify::send(array_map(fn (string $to): array => ['to' => $to, 'message' => 'Hi'], $numbers))],
]);

it('finishes a bulk send past a bad number when the reserve cannot be created', function () {
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', 'b');
    $primary = new FakeProvider('a', accepts: fn (string $to) => $to !== '12345');
    app('textify.manager')->extend('a', $primary);
    app('textify.manager')->extend('b', fn () => throw new RuntimeException('no keys'));

    $responses = Textify::send(['01712345678', '12345', '01812345678'], 'Hi');

    expect($responses)->toHaveCount(3)
        ->and($responses[1]->getErrorCode())->toBe('INVALID_PHONE_NUMBER')
        ->and($primary->sent)->toHaveCount(2);
});
