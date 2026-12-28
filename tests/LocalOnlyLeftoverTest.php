<?php

declare(strict_types=1);

use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Tests\Support\FakeProvider;
use DevWizard\Textify\TextifyManager;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    ArrayProvider::clearMessages();
    config()->set('cache.default', 'array');
    config()->set('textify.fallback', null);
});

it('does not send through a local provider left beside a mistyped one', function (string $default) {
    config()->set('textify.default', $default);

    expect(fn () => Textify::send('01711111111', 'Hi'))->toThrow(Exception::class, 'typo')
        ->and(ArrayProvider::getMessages())->toBe([]);
})->with(['typo,array', 'typo,array,log']);

it('uses the real reserve for that setting', function () {
    app('textify.manager')->extend('real', $real = new FakeProvider('real'));
    config()->set('textify.default', 'typo,array');
    config()->set('textify.fallback', 'real');

    expect(Textify::send('01711111111', 'Hi')->getProvider())->toBe('real')
        ->and(ArrayProvider::getMessages())->toBe([]);
});

it('throws when the reserve of that setting is local', function () {
    config()->set('textify.default', 'typo,array');
    config()->set('textify.fallback', 'log');

    expect(fn () => Textify::send('01711111111', 'Hi'))->toThrow(TextifyException::class, 'typo')
        ->and(fn () => Textify::to('01711111111')->message('Hi')->queue())->toThrow(TextifyException::class, 'typo')
        ->and(ArrayProvider::getMessages())->toBe([]);
});

it('queues nothing that a job would send locally', function () {
    Queue::fake();
    $config = ['default' => 'typo,array', 'providers' => ['array' => ['driver' => 'array']]];
    $manager = new TextifyManager($config);
    $manager->extend('array', new ArrayProvider);

    $manager->to('01711111111')->message('Hi')->queue();

    Queue::assertPushed(SendTextifyJob::class, fn (SendTextifyJob $job) => $job->provider === 'typo');
});

it('reports the setting in textify:routing', function () {
    config()->set('textify.default', 'typo,array');

    $this->artisan('textify:routing')->assertFailed();
});

it('still allows local providers on their own', function (string $default) {
    config()->set('textify.default', $default);

    expect(Textify::send('01711111111', 'Hi')->isSuccessful())->toBeTrue();
})->with(['array', 'array,log', 'log']);
