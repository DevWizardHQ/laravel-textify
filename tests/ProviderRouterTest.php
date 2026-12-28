<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Routing\ProviderRouter;
use DevWizard\Textify\Routing\RoutingConfig;
use DevWizard\Textify\Routing\SenderResolver;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->freezeTime();
    config()->set('cache.default', 'array');
});

function routerFakes(FakeProvider ...$overrides): array
{
    $providers = [];

    foreach (['a', 'b', 'c', 'd', 'log'] as $name) {
        $providers[$name] = new FakeProvider($name);
    }

    foreach ($overrides as $provider) {
        $providers[$provider->getName()] = $provider;
    }

    return $providers;
}

function router(array $config, array $providers = [], ?Closure $random = null, ?Closure $resolve = null): ProviderRouter
{
    $providers = $providers ?: routerFakes();
    $routing = RoutingConfig::fromArray($config, array_keys($providers));

    return new ProviderRouter(
        $routing,
        routerBreaker($routing->cacheStore),
        new SenderResolver($routing->senders),
        $resolve ?? fn (string $name) => $providers[$name],
        $random,
    );
}

function routerBreaker(?string $store = null): CircuitBreaker
{
    return new CircuitBreaker($store, true, 3, 60);
}

function routerPause(string ...$names): void
{
    foreach ($names as $name) {
        routerBreaker()->recordFailure($name, FailureReason::InsufficientBalance);
    }
}

function routerFail(FailureReason|string $code, ?FailureReason $reason = null): TextifyResponse
{
    return $code instanceof FailureReason
        ? TextifyResponse::failed('no', $code->errorCode(), failureReason: $code->value)
        : TextifyResponse::failed('no', $code, failureReason: $reason?->value);
}

function routerOrder(ProviderRouter $router, ?array $via = null, ?array $fallbacks = null): string
{
    return implode(' ', $router->candidates($via, $fallbacks));
}

it('orders active then reserve', function () {
    $router = router(['default' => 'a', 'fallback' => 'b,c']);

    expect([routerOrder($router), routerOrder($router)])->toBe(['a b c', 'a b c']);
});

it('rotates the active group and shares the counter', function () {
    $config = ['default' => 'a,b,c', 'fallback' => 'd'];
    $first = router($config);

    expect(routerOrder($first))->toBe('a b c d')
        ->and(routerOrder(router($config)))->toBe('b c a d')
        ->and(routerOrder($first))->toBe('c a b d');
});

it('keeps the listed order with failover', function () {
    $router = router(['default' => 'a,b', 'routing' => ['strategy' => 'failover']]);

    expect([routerOrder($router), routerOrder($router)])->toBe(['a b', 'a b']);
});

it('draws the first provider by weight', function () {
    $config = ['default' => 'a,b', 'routing' => ['strategy' => 'weighted', 'weights' => 'a:70,b:30']];

    expect(routerOrder(router($config, random: fn (int $max) => 70)))->toBe('a b')
        ->and(routerOrder(router($config, random: fn (int $max) => 71)))->toBe('b a');
});

it('never draws an unweighted provider first', function () {
    $config = ['default' => 'a,b', 'routing' => ['strategy' => 'weighted', 'weights' => 'b:10']];

    expect(routerOrder(router($config, random: fn (int $max) => 1)))->toBe('b a')
        ->and(routerOrder(router($config, random: fn (int $max) => $max)))->toBe('b a');
});

it('orders a via call', function (bool $strict, array $via, ?array $fallbacks, string $expected) {
    $router = router(['default' => 'a,b', 'fallback' => 'c', 'routing' => ['strategy' => 'failover', 'strict_via' => $strict]]);

    expect(routerOrder($router, $via, $fallbacks))->toBe($expected);
})->with([
    'via first' => [false, ['b'], null, 'b a c'],
    'strict' => [true, ['b'], null, 'b'],
    'strict with fallbacks' => [true, ['b'], ['d'], 'b d'],
    'no fallbacks' => [false, ['b'], [], 'b'],
]);

it('keeps the active group when the reserve is dropped', function () {
    $router = router(['default' => 'a,b', 'fallback' => 'c', 'routing' => ['strategy' => 'failover']]);

    expect(routerOrder($router, fallbacks: []))->toBe('a b');
});

it('keeps local providers away from real ones', function () {
    expect(routerOrder(router(['default' => 'log', 'fallback' => 'a'])))->toBe('log')
        ->and(routerOrder(router(['default' => 'a', 'fallback' => 'log,b'])))->toBe('a b');
});

it('moves a paused provider to the end and rotates the rest', function () {
    routerPause('a');
    $router = router(['default' => 'a,b,c']);

    expect([routerOrder($router), routerOrder($router)])->toBe(['b c a', 'c b a']);
});

it('starts at random and warns when the counter cache is down', function () {
    Log::spy();
    $router = router(['default' => 'a,b', 'routing' => ['cache_store' => 'no-such-store', 'circuit_breaker' => ['enabled' => false]]], random: fn (int $max) => $max);

    expect(routerOrder($router))->toBe('b a');
    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => $message === 'Textify round robin cache unavailable');
});

it('rotates on a redis store that serializes values', function () {
    if (! extension_loaded('redis')) {
        $this->markTestSkipped('phpredis is not installed');
    }

    config()->set('database.redis.client', 'phpredis');
    config()->set('database.redis.textify_router_test', [
        'host' => '127.0.0.1',
        'port' => 6379,
        'database' => 0,
        'prefix' => 'textify-test-'.bin2hex(random_bytes(6)).':',
        'serializer' => Redis::SERIALIZER_PHP,
    ]);
    config()->set('database.redis.options', []);
    config()->set('cache.stores.router_redis', ['driver' => 'redis', 'connection' => 'textify_router_test']);

    try {
        Cache::store('router_redis')->get('ping');
    } catch (RedisException) {
        $this->markTestSkipped('no local Redis');
    }

    $router = router(['default' => 'a,b', 'routing' => ['cache_store' => 'router_redis']]);

    try {
        expect([routerOrder($router), routerOrder($router), routerOrder($router)])->toBe(['a b', 'b a', 'a b']);
    } finally {
        (new RateLimiter(Cache::store('router_redis')))->clear('textify:routing:rr:'.md5('a,b'));
    }
});

it('hands over along the whole chain', function () {
    $providers = routerFakes(
        new FakeProvider('a', [routerFail(FailureReason::ConnectionFailed)]),
        new FakeProvider('b', [routerFail('1007', FailureReason::InsufficientBalance)]),
    );

    $response = router(['default' => 'a', 'fallback' => 'b,c'], $providers)->send('01700000000', 'hi', null);

    expect($response->isSuccessful())->toBeTrue()
        ->and($response->getProvider())->toBe('c')
        ->and($response->getAttempts())->toBe([
            ['provider' => 'a', 'error_code' => 'CONNECTION_FAILED', 'failure_reason' => 'CONNECTION_FAILED'],
            ['provider' => 'b', 'error_code' => '1007', 'failure_reason' => 'INSUFFICIENT_BALANCE'],
            ['provider' => 'c', 'error_code' => null, 'failure_reason' => null],
        ])
        ->and(array_map(fn (string $name) => count($providers[$name]->sent), ['a', 'b', 'c']))->toBe([1, 1, 1]);
});

it('stops when the SMS may already be out', function (Closure $reply, bool $onTimeout) {
    $failure = $reply();
    $providers = routerFakes(new FakeProvider('a', [$failure]));
    $router = router(['default' => 'a', 'fallback' => 'b', 'fallback_on_timeout' => $onTimeout], $providers);
    $send = fn () => $router->send('01700000000', 'hi', null);

    if ($onTimeout) {
        expect($send()->getProvider())->toBe('b');
    } elseif ($failure instanceof Throwable) {
        expect($send)->toThrow(TypeError::class);
    } else {
        expect($send()->getProvider())->toBe('a');
    }

    expect($providers['b']->sent)->toHaveCount($onTimeout ? 1 : 0);
})->with([
    'timeout' => fn () => routerFail(FailureReason::Timeout),
    'unconfirmed' => fn () => routerFail(FailureReason::Unconfirmed),
    'thrown' => fn () => new TypeError('boom'),
])->with([false, true]);

it('stops on 5xx only when told to', function (bool $onServerError) {
    $providers = routerFakes(new FakeProvider('a', [routerFail(FailureReason::ServerError)]));

    router(['default' => 'a', 'fallback' => 'b', 'fallback_on_server_error' => $onServerError], $providers)->send('01700000000', 'hi', null);

    expect($providers['b']->sent)->toHaveCount($onServerError ? 1 : 0);
})->with([true, false]);

it('stops on an unmapped native code', function () {
    Log::spy();
    $providers = routerFakes(new FakeProvider('a', [routerFail('9999')]));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getErrorCode())->toBe('9999')
        ->and($response->getProvider())->toBe('a')
        ->and($providers['b']->sent)->toBeEmpty();
    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context) => $level === 'warning'
        && str_contains($message, 'error_codes') && $context['error_code'] === '9999');
});

it('passes over a provider that cannot take the number', function () {
    $providers = routerFakes(new FakeProvider('a', accepts: fn () => false));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('b')
        ->and($response->getAttempts())->toHaveCount(1)
        ->and($providers['a']->sent)->toBeEmpty();
});

it('fails when no provider takes the number', function () {
    $providers = routerFakes(new FakeProvider('a', accepts: fn () => false), new FakeProvider('b', accepts: fn () => false));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('x', 'hi', null);

    expect($response->getErrorCode())->toBe('INVALID_PHONE_NUMBER')
        ->and($response->getErrorMessage())->toBe('Invalid phone number format')
        ->and([...$providers['a']->sent, ...$providers['b']->sent])->toBeEmpty();
});

it('uses the masking name of each provider', function () {
    $providers = routerFakes(new FakeProvider('a', [routerFail(FailureReason::ConnectionFailed)]));

    router(['default' => 'a', 'fallback' => 'b'], $providers)
        ->send('01700000000', 'hi', ['a' => 'ACME', 'b' => 'ACME BD'], metadata: ['k' => 1]);

    expect($providers['a']->sent[0]->from)->toBe('ACME')
        ->and($providers['b']->sent[0]->from)->toBe('ACME BD')
        ->and($providers['b']->sent[0]->metadata)->toBe(['k' => 1]);
});

it('falls back to the provider default name with a warning', function () {
    Log::spy();
    $providers = routerFakes();

    router(['default' => 'a'], $providers)->send('01700000000', 'hi', ['b' => 'ACME']);

    expect($providers['a']->sent[0]->from)->toBeNull();
    Log::shouldHaveReceived('log')->withArgs(fn (string $level) => $level === 'warning')->once();
});

it('skips a provider without a sender name when told to', function () {
    $providers = routerFakes();
    $router = router(['default' => 'a', 'fallback' => 'b', 'missing_sender' => 'skip'], $providers);

    expect($router->send('01700000000', 'hi', ['b' => 'ACME'])->getProvider())->toBe('b');

    $response = $router->send('01700000000', 'hi', ['c' => 'ACME']);

    expect($response->getErrorCode())->toBe('SENDER_NOT_CONFIGURED')
        ->and($providers['a']->sent)->toBeEmpty()
        ->and($providers['b']->sent)->toHaveCount(1);
});

it('stays inside the time limit', function (int $seconds, string $provider) {
    $providers = routerFakes(new FakeProvider('a', [function () use ($seconds) {
        $this->travel($seconds)->seconds();

        return routerFail(FailureReason::ConnectionFailed);
    }]));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe($provider);
})->with([[30, 'a'], [20, 'b']]);

it('tries a paused provider last', function () {
    routerPause('a', 'b');
    $providers = routerFakes(new FakeProvider('a', [routerFail(FailureReason::ConnectionFailed)]));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('b')
        ->and($providers['a']->sent)->toHaveCount(1)
        ->and($providers['b']->sent)->toHaveCount(1);
});

it('sends one test message after the cooldown', function () {
    routerPause('a');
    $this->travel(61)->seconds();
    routerBreaker()->acquire('a');
    $providers = routerFakes();

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('b')
        ->and($providers['a']->sent)->toBeEmpty();
});

it('sends a deferred provider at most once', function () {
    routerPause('a');
    $this->travel(61)->seconds();
    $providers = routerFakes(
        new FakeProvider('a', [routerFail(FailureReason::ConnectionFailed)]),
        new FakeProvider('b', [function () {
            return routerFail(FailureReason::ConnectionFailed);
        }]),
    );
    $resolve = function (string $name) use ($providers) {
        if ($name === 'a') {
            routerBreaker()->acquire('a');
        }

        return $providers[$name];
    };

    $response = router(['default' => 'a', 'fallback' => 'b', 'routing' => ['strategy' => 'failover']], $providers, resolve: $resolve)
        ->send('01700000000', 'hi', null);

    expect(array_column($response->getAttempts(), 'provider'))->toBe(['b', 'a'])
        ->and($providers['a']->sent)->toHaveCount(1);
});

it('tells the breaker about every send', function () {
    routerPause('a');
    $this->travel(61)->seconds();
    $providers = routerFakes(new FakeProvider('a', [new TypeError('boom')]));

    expect(fn () => router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null))
        ->toThrow(TypeError::class)
        ->and(routerBreaker()->state('a'))->toBe(CircuitBreaker::OPEN);

    $this->travel(61)->seconds();
    router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect(routerBreaker()->state('a'))->toBe(CircuitBreaker::CLOSED);
});

it('does not log the message of a thrown send', function () {
    Log::spy();
    $providers = routerFakes(new FakeProvider('a', [new RuntimeException('https://x?api_key=secret')]));

    expect(fn () => router(['default' => 'a'], $providers)->send('01700000000', 'hi', null))->toThrow(RuntimeException::class);
    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context) => ! str_contains($message.json_encode($context), 'secret'))->once();
});

it('skips a provider that cannot be created', function () {
    $providers = routerFakes();
    $resolve = fn (string $name) => $name === 'a' ? throw new RuntimeException('no keys') : $providers[$name];

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers, resolve: $resolve)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('b')
        ->and($response->getAttempts()[0])->toBe(['provider' => 'a', 'error_code' => 'PROVIDER_ERROR', 'failure_reason' => 'PROVIDER_UNAVAILABLE']);
});

it('throws the last creation error when no provider can be created', function () {
    $resolve = fn (string $name) => throw new RuntimeException("no {$name}");

    expect(fn () => router(['default' => 'a', 'fallback' => 'b'], resolve: $resolve)->send('01700000000', 'hi', null))
        ->toThrow(RuntimeException::class, 'no b');
});

it('does not throw for an uncreatable reserve once a provider was usable', function (array $config, ?string $from, bool $accepts, string $code) {
    $providers = routerFakes(new FakeProvider('a', accepts: fn () => $accepts));
    $resolve = fn (string $name) => $name === 'b' ? throw new RuntimeException('no keys') : $providers[$name];

    $response = router($config + ['default' => 'a', 'fallback' => 'b'], $providers, resolve: $resolve)
        ->send('12345', 'hi', $from === null ? null : [$from => 'ACME']);

    expect($response->getErrorCode())->toBe($code)
        ->and($response->getProvider())->toBeNull()
        ->and($providers['a']->sent)->toBeEmpty();
})->with([
    'refused number' => [[], null, false, 'INVALID_PHONE_NUMBER'],
    'missing sender' => [['missing_sender' => 'skip'], 'c', true, 'SENDER_NOT_CONFIGURED'],
]);

it('throws when no provider is configured', function () {
    expect(fn () => router([])->send('01700000000', 'hi', null))->toThrow(TextifyException::class, 'No default provider configured');
});

it('logs config problems when sending', function () {
    Log::spy();

    router(['default' => 'a', 'missing_sender' => 'nope'])->send('01700000000', 'hi', null);

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => str_contains($message, 'missing_sender'))->once();
});

it('never touches the breaker for a single provider', function () {
    Log::spy();

    $response = router(['default' => 'a', 'routing' => ['cache_store' => 'no-such-store']])->send('01700000000', 'hi', null);

    expect($response->isSuccessful())->toBeTrue();
    Log::shouldNotHaveReceived('log');
});

it('passes over a provider whose number check throws', function () {
    $providers = routerFakes();
    $providers['a'] = new FakeProvider('a', accepts: fn () => throw new RuntimeException('no sdk'));

    $response = router(['default' => 'a', 'fallback' => 'b'], $providers)->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('b')
        ->and($response->getAttempts()[0])->toBe(['provider' => 'a', 'error_code' => 'PROVIDER_ERROR', 'failure_reason' => 'PROVIDER_UNAVAILABLE']);
});

it('keeps a response subclass from breaking a send', function (bool $success) {
    $reply = new class($success) extends TextifyResponse
    {
        public string $extra = 'x';

        public function __construct(bool $success)
        {
            parent::__construct($success, messageId: 'm-1', errorCode: $success ? null : 'INVALID_MESSAGE_CONTENT');
        }
    };

    $response = router(['default' => 'a', 'fallback' => 'b'], routerFakes(new FakeProvider('a', [$reply])))->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('a')
        ->and($response->getMessageId())->toBe('m-1')
        ->and($response->getAttempts())->toHaveCount(1)
        ->and($reply->withFailureReason('TIMEOUT')->getFailureReason())->toBe('TIMEOUT');
})->with([true, false]);

it('never reports success through log for a mistyped provider', function () {
    $providers = routerFakes();
    $router = router(['default' => 'typo', 'fallback' => 'log'], $providers);

    expect(fn () => $router->send('01700000000', 'hi', null))
        ->toThrow(TextifyException::class, "No usable SMS provider. default names the unknown provider 'typo'")
        ->and(fn () => $router->send('01700000000', 'hi', null))->toThrow(TextifyException::class, 'log and array providers in the reserve are not used')
        ->and($providers['log']->sent)->toBeEmpty();
});

it('uses a local provider named in via', function () {
    expect(routerOrder(router(['default' => 'a']), ['log']))->toBe('log');
});

it('warns about a missing sender name once per provider it sends to', function () {
    Log::spy();
    routerPause('a');
    $this->travel(61)->seconds();
    $providers = routerFakes(new FakeProvider('b', [routerFail(FailureReason::ConnectionFailed)]), new FakeProvider('c', config: ['timeout' => 90]));
    $resolve = function (string $name) use ($providers) {
        if ($name === 'a') {
            routerBreaker()->acquire('a');
        }

        return $providers[$name];
    };

    router(['default' => 'a', 'fallback' => 'b,c', 'routing' => ['strategy' => 'failover']], $providers, resolve: $resolve)
        ->send('01700000000', 'hi', ['d' => 'ACME']);

    Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message) => str_contains($message, 'no sender name'))->twice();
});

it('creates and reports an unknown name in via', function () {
    $providers = routerFakes();
    $resolve = fn (string $name) => $providers[$name] ?? throw new RuntimeException("unknown {$name}");

    $response = router(['default' => 'a'], $providers, resolve: $resolve)->send('01700000000', 'hi', null, ['zzz']);

    expect($response->getProvider())->toBe('a')
        ->and($response->getAttempts()[0]['provider'])->toBe('zzz');
});

it('lists a name in both via and fallbacks once', function () {
    expect(routerOrder(router(['default' => 'a']), ['b'], ['b', 'c']))->toBe('b c');
});

it('drops log when mixed with a real provider', function (array $config, ?array $via, string $expected) {
    Log::spy();

    expect(routerOrder(router($config + ['routing' => ['strategy' => 'failover']]), $via))->toBe($expected);
    Log::shouldHaveReceived('log')->once();
})->with([
    'via' => [['default' => 'a'], ['log', 'b'], 'b a'],
    'default' => [['default' => 'log,a'], null, 'a'],
]);

it('still sends and fails over with the cache store down', function () {
    Log::spy();
    $providers = routerFakes(
        new FakeProvider('a', [routerFail(FailureReason::ConnectionFailed)]),
        new FakeProvider('b', [routerFail(FailureReason::ConnectionFailed)]),
    );

    $response = router(['default' => 'a,b', 'fallback' => 'c', 'routing' => ['cache_store' => 'no-such-store']], $providers, fn (int $max) => 1)
        ->send('01700000000', 'hi', null);

    expect($response->getProvider())->toBe('c')
        ->and($response->getAttempts())->toHaveCount(3);
});
