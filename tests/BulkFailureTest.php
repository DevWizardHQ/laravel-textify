<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Tests\Support\FakeProvider;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('textify.default', 'a');
    config()->set('textify.fallback', null);
});

function bulkThrowing(array $replies): FakeProvider
{
    app('textify.manager')->extend('a', $fake = new FakeProvider('a', $replies));

    return $fake;
}

function bulkSend(string $shape): array
{
    $numbers = ['01711111111', '01722222222', '01733333333'];

    return $shape === 'simple'
        ? Textify::send($numbers, 'Code 481516')
        : Textify::send(array_map(fn (string $to) => ['to' => $to, 'message' => 'Code 481516'], $numbers));
}

it('reports a later exception as that message failing', function (string $shape) {
    $ok = fn () => TextifyResponse::success('ok');
    $fake = bulkThrowing([$ok, new RuntimeException('boom at https://g.test/send?apikey=SECRET for Code 481516')]);

    $responses = bulkSend($shape);

    expect($fake->sent)->toHaveCount(3)
        ->and($responses)->toHaveCount(3)
        ->and($responses[1]->isFailed())->toBeTrue()
        ->and($responses[1]->getErrorMessage())->toBe('boom at https://g.test/send for [message]')
        ->and($responses[1]->getFailureReason())->not->toBeNull()
        ->and($responses[1]->getProvider())->toBe('a')
        ->and($responses[2]->isSuccessful())->toBeTrue();
})->with(['simple', 'structured']);

it('throws an exception on the first message', function (string $shape) {
    $fake = bulkThrowing([new RuntimeException('boom')]);

    expect(fn () => bulkSend($shape))->toThrow(RuntimeException::class, 'boom')
        ->and($fake->sent)->toHaveCount(1);
})->with(['simple', 'structured']);
