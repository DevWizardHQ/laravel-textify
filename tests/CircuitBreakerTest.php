<?php

declare(strict_types=1);

use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\FailureReason;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

function breakerUnderTest(int $cooldown = 60, ?string $store = 'array', bool $enabled = true): CircuitBreaker
{
    return new CircuitBreaker($store, $enabled, 3, $cooldown);
}

function failBreaker(CircuitBreaker $breaker, int $times, ?FailureReason $reason = FailureReason::ConnectionFailed): void
{
    for ($i = 0; $i < $times; $i++) {
        $breaker->recordFailure('alpha', $reason);
    }
}

beforeEach(fn () => $this->freezeTime());

it('opens after three counted failures inside the cooldown', function () {
    $breaker = breakerUnderTest();

    failBreaker($breaker, 2);
    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED);

    failBreaker($breaker, 1);
    expect($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN)
        ->and($breaker->acquire('alpha'))->toBeFalse()
        ->and($breaker->state('beta'))->toBe(CircuitBreaker::CLOSED);
});

it('forgets failures older than the cooldown', function () {
    $breaker = breakerUnderTest();

    failBreaker($breaker, 2);
    $this->travel(61)->seconds();
    failBreaker($breaker, 1);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED);
});

it('opens at once when the provider cannot succeed', function (FailureReason $reason) {
    $breaker = breakerUnderTest();

    failBreaker($breaker, 1, $reason);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN);
})->with([FailureReason::InsufficientBalance, FailureReason::AuthenticationFailed]);

it('ignores failures that say nothing about health', function () {
    $breaker = breakerUnderTest();

    failBreaker($breaker, 5, FailureReason::SenderRejected);
    failBreaker($breaker, 5, null);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED);
});

it('clears the count on success', function () {
    $breaker = breakerUnderTest();

    failBreaker($breaker, 2);
    $breaker->recordSuccess('alpha');
    failBreaker($breaker, 2);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED);
});

it('lets one message test a provider after the cooldown', function () {
    $breaker = breakerUnderTest();
    failBreaker($breaker, 3);
    $this->travel(61)->seconds();

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::HALF_OPEN)
        ->and($breaker->acquire('alpha'))->toBeTrue()
        ->and($breaker->acquire('alpha'))->toBeFalse()
        ->and($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN);
});

it('closes after a good test', function () {
    $breaker = breakerUnderTest();
    failBreaker($breaker, 3);
    $this->travel(61)->seconds();
    $breaker->acquire('alpha');

    $breaker->recordSuccess('alpha');

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED)
        ->and($breaker->acquire('alpha'))->toBeTrue()
        ->and($breaker->acquire('alpha'))->toBeTrue();
});

it('reopens after a failed test', function () {
    $breaker = breakerUnderTest();
    failBreaker($breaker, 3);
    $this->travel(61)->seconds();
    $breaker->acquire('alpha');

    failBreaker($breaker, 1);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN);
    $this->travel(59)->seconds();
    expect($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN);
    $this->travel(2)->seconds();
    expect($breaker->state('alpha'))->toBe(CircuitBreaker::HALF_OPEN);
});

it('only releases the test when its failure says nothing about health', function () {
    $breaker = breakerUnderTest();
    failBreaker($breaker, 3);
    $this->travel(61)->seconds();
    $breaker->acquire('alpha');

    failBreaker($breaker, 1, FailureReason::SenderRejected);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::HALF_OPEN)
        ->and($breaker->acquire('alpha'))->toBeTrue();
});

it('allows a new test when the worker testing it died', function () {
    $breaker = breakerUnderTest();
    failBreaker($breaker, 3);
    $this->travel(61)->seconds();
    $breaker->acquire('alpha');

    $this->travel(121)->seconds();

    expect($breaker->acquire('alpha'))->toBeTrue();
});

it('is still half-open after the longest cooldown', function () {
    $breaker = breakerUnderTest(cooldown: 86400);
    failBreaker($breaker, 3);

    $this->travel(86401)->seconds();

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::HALF_OPEN);
});

it('uses the default store and reads string values back', function () {
    config()->set('cache.default', 'array');
    Cache::put('textify:breaker:alpha:open_until', (string) (now()->getTimestamp() + 60), 60);
    Cache::put('textify:breaker:beta:failures', '2', 60);
    $breaker = breakerUnderTest(store: null);

    $breaker->recordFailure('beta', FailureReason::ServerError);

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::OPEN)
        ->and($breaker->state('beta'))->toBe(CircuitBreaker::OPEN);
});

it('logs pausing and restoring once each', function () {
    Log::spy();
    $breaker = breakerUnderTest();

    $breaker->recordSuccess('alpha');
    failBreaker($breaker, 6);
    $breaker->recordSuccess('alpha');
    $breaker->recordSuccess('alpha');

    Log::shouldHaveReceived('log')->with('warning', 'Textify provider paused', ['provider' => 'alpha'])->once();
    Log::shouldHaveReceived('log')->with('info', 'Textify provider restored', ['provider' => 'alpha'])->once();
});

it('keeps sending and warns once per call when the cache is down', function () {
    Log::spy();
    $breaker = breakerUnderTest(store: 'no-such-store');

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED)
        ->and($breaker->acquire('alpha'))->toBeTrue();
    $breaker->recordSuccess('alpha');
    $breaker->recordFailure('alpha', FailureReason::ConnectionFailed);
    $breaker->recordFailure('alpha', null);

    Log::shouldHaveReceived('log')->times(5);
});

it('does nothing when disabled', function () {
    Log::spy();
    $breaker = breakerUnderTest(store: 'no-such-store', enabled: false);

    failBreaker($breaker, 10);
    $breaker->recordSuccess('alpha');

    expect($breaker->state('alpha'))->toBe(CircuitBreaker::CLOSED)
        ->and($breaker->acquire('alpha'))->toBeTrue();
    Log::shouldNotHaveReceived('log');
});
