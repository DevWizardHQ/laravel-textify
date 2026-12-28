<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifySending;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\TextifyProvider;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Support\Facades\Event;

function runtimeMimsms(string $key): array
{
    return ['driver' => 'mimsms', 'username' => 'u', 'apikey' => $key, 'sender_id' => 's'];
}

it('uses a config change made after boot', function () {
    config()->set('textify.providers.mimsms', runtimeMimsms('first'));
    $first = Textify::manager()->getDriver('mimsms');

    expect(Textify::manager()->getDriver('mimsms'))->toBe($first);

    config()->set('textify.providers.mimsms.apikey', 'second');

    expect(Textify::manager()->getDriver('mimsms')->getConfig()['apikey'])->toBe('second');
});

it('does not keep an old account in a manager clone', function () {
    config()->set('textify.providers.mimsms', runtimeMimsms('first'));
    $clone = app('textify.manager')->via('mimsms');
    $clone->getDriver();

    config()->set('textify.providers.mimsms.apikey', 'second');

    expect($clone->getDriver()->getConfig()['apikey'])->toBe('second');
});

it('knows a provider added to the config at runtime', function () {
    config()->set('textify.providers.tenant', ['driver' => 'array']);
    config()->set('textify.default', 'tenant');

    expect(Textify::manager()->hasProvider('tenant'))->toBeTrue()
        ->and(Textify::manager()->getProviders())->toContain('tenant')
        ->and(Textify::send('01711111111', 'Hi')->getProvider())->toBe('tenant');
});

it('keeps a provider registered through extend()', function () {
    app('textify.manager')->extend('mimsms', $fake = new FakeProvider('mimsms'));
    config()->set('textify.providers.mimsms', runtimeMimsms('second'));

    expect(Textify::manager()->getDriver('mimsms'))->toBe($fake)
        ->and(Textify::manager()->getProviders())->toBe(array_values(array_unique(Textify::manager()->getProviders())));
});

it('names a built-in provider after its config key', function (string $driver, string $class) {
    config()->set('textify.providers.second_account', [
        'driver' => $driver, 'username' => 'u', 'apikey' => 'k', 'api_key' => 'k', 'sender_id' => 's',
    ]);
    $provider = Textify::manager()->getDriver('second_account');

    expect($provider)->toBeInstanceOf($class)
        ->and($provider->getName())->toBe('second_account');
})->with([
    ['mimsms', MimSmsProvider::class],
    ['dhorola', DhorolaSmsProvider::class],
    ['bulksmsbd', BulkSmsBdProvider::class],
    ['array', ArrayProvider::class],
]);

it('reports the config key in events', function () {
    config()->set('textify.providers.promo', ['driver' => 'array']);
    Event::fake([TextifySending::class]);

    Textify::via('promo')->send('01711111111', 'Hi');

    Event::assertDispatched(TextifySending::class, fn (TextifySending $event) => $event->provider === 'promo');
});

it('keeps the class for a key equal to the driver', function () {
    config()->set('textify.providers.dhorola', ['driver' => 'dhorola', 'api_key' => 'k', 'sender_id' => 's']);

    expect(Textify::manager()->getDriver('dhorola'))->toBeInstanceOf(DhorolaSmsProvider::class)
        ->and(get_class(Textify::manager()->getDriver('dhorola')))->toBe(DhorolaSmsProvider::class);
});

it('keeps the name a custom provider gives itself', function () {
    $custom = new class extends TextifyProvider
    {
        protected string $name = 'own';

        public function getProviderName(): string
        {
            return $this->name;
        }

        protected function sendSms($message): array
        {
            return [];
        }

        protected function parseApiResponse(array $response): TextifyResponse
        {
            return TextifyResponse::success('1');
        }
    };
    config()->set('textify.providers.custom_account', ['driver' => 'custom', 'class' => $custom::class]);

    expect(Textify::manager()->getDriver('custom_account')->getName())->toBe('own');
});

it('leaves a subclass of a literal-named provider as it is', function () {
    $custom = new class(['api_key' => 'k', 'sender_id' => 's']) extends DhorolaSmsProvider {};
    config()->set('textify.providers.sub', ['driver' => 'dhorola', 'class' => $custom::class, 'api_key' => 'k', 'sender_id' => 's']);

    expect(get_class(Textify::manager()->getDriver('sub')))->toBe($custom::class);
});

it('leaves an app subclass of a built-in provider as it is', function (string $driver, object $custom, string $name) {
    config()->set('textify.providers.app_account', [
        'driver' => $driver, 'class' => $custom::class, 'username' => 'u', 'apikey' => 'k', 'api_key' => 'k', 'sender_id' => 's',
    ]);
    $provider = Textify::manager()->getDriver('app_account');

    expect(get_class($provider))->toBe($custom::class)
        ->and($provider->getName())->toBe($name);
})->with([
    'own name' => ['mimsms', fn () => new class(['username' => 'u', 'apikey' => 'k', 'sender_id' => 's']) extends MimSmsProvider
    {
        protected string $name = 'mine';
    }, 'mine'],
    'readonly name' => ['dhorola', fn () => new class(['api_key' => 'k', 'sender_id' => 's']) extends DhorolaSmsProvider
    {
        public readonly string $name;
    }, 'dhorola'],
]);

it('leaves a provider object passed in the config as it is', function () {
    $passed = new ArrayProvider;
    config()->set('textify.providers.passed', ['class' => $passed]);

    expect(Textify::manager()->getDriver('passed'))->toBe($passed)
        ->and($passed->getName())->toBe('array');
});
