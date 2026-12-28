<?php

declare(strict_types=1);

use DevWizard\Textify\Routing\RoutingConfig;
use DevWizard\Textify\Routing\RoutingStrategy;
use DevWizard\Textify\Routing\SenderResolver;

function routingConfigFrom(array $config): RoutingConfig
{
    return RoutingConfig::fromArray($config, ['mimsms', 'revesms', 'bulksmsbd', 'log', 'array', 'sandbox']);
}

it('parses provider lists from env strings and arrays', function (string|array|null $input, array $expected) {
    expect(RoutingConfig::names($input))->toBe($expected);
})->with([
    ['mimsms', ['mimsms']],
    [' mimsms , revesms, ', ['mimsms', 'revesms']],
    [['mimsms', 'revesms', 'mimsms'], ['mimsms', 'revesms']],
    [['mimsms', null, ['revesms'], true], ['mimsms']],
    ['default', []], ['', []], [null, []],
]);

it('works with a config published before routing existed', function () {
    $config = RoutingConfig::fromArray(['default' => 'mimsms'], ['mimsms']);

    expect($config->active)->toBe(['mimsms'])->and($config->reserve)->toBe([])
        ->and($config->strategy)->toBe(RoutingStrategy::RoundRobin)
        ->and($config->weights)->toBe([])->and($config->senders)->toBe([])->and($config->cacheStore)->toBeNull()
        ->and($config->maxSeconds)->toBe(55)->and($config->breakerEnabled)->toBeTrue()
        ->and($config->breakerThreshold)->toBe(3)->and($config->breakerCooldown)->toBe(60)
        ->and($config->fallbackOnTimeout)->toBeFalse()->and($config->fallbackOnServerError)->toBeTrue()
        ->and($config->strictVia)->toBeFalse()->and($config->skipMissingSender)->toBeFalse()
        ->and($config->problems)->toBe([]);
});

it('reads the shipped config file without problems', function () {
    $config = routingConfigFrom(require __DIR__.'/../config/textify.php');

    expect($config->active)->toBe(['log'])->and($config->strategy)->toBe(RoutingStrategy::RoundRobin)
        ->and($config->problems)->toBe([]);
});

it('passes a mistyped env value through the config file to the parser', function () {
    $typos = [
        'TEXTIFY_FALLBACK_ON_TIMEOUT' => 'flase',
        'TEXTIFY_FALLBACK_ON_SERVER_ERROR' => 'flase',
        'TEXTIFY_STRICT_VIA' => 'flase',
        'TEXTIFY_ROUTING_MAX_SECONDS' => 'soon',
        'TEXTIFY_CIRCUIT_BREAKER' => 'flase',
        'TEXTIFY_CIRCUIT_BREAKER_THRESHOLD' => 'few',
        'TEXTIFY_CIRCUIT_BREAKER_COOLDOWN' => 'long',
    ];

    foreach ($typos as $key => $value) {
        $_SERVER[$key] = $value;
    }

    try {
        $config = routingConfigFrom(require __DIR__.'/../config/textify.php');
    } finally {
        foreach (array_keys($typos) as $key) {
            unset($_SERVER[$key]);
        }
    }

    expect($config->fallbackOnTimeout)->toBeFalse()->and($config->fallbackOnServerError)->toBeTrue()
        ->and($config->strictVia)->toBeFalse()->and($config->maxSeconds)->toBe(55)
        ->and($config->breakerEnabled)->toBeTrue()->and($config->breakerThreshold)->toBe(3)
        ->and($config->breakerCooldown)->toBe(60)->and($config->problems)->toHaveCount(7)
        ->and(implode(' ', $config->problems))->toContain('flase', 'soon', 'few', 'long', 'true or false');
});

it('reads strings as they come from env', function () {
    $config = routingConfigFrom([
        'default' => 'mimsms',
        'fallback_on_timeout' => 'true',
        'fallback_on_server_error' => '0',
        'missing_sender' => 'skip',
        'routing' => [
            'strategy' => 'failover',
            'strict_via' => 'false',
            'max_seconds' => '30',
            'cache_store' => 'redis',
            'circuit_breaker' => ['enabled' => 'false', 'threshold' => '5', 'cooldown' => '90'],
        ],
    ]);

    expect($config->fallbackOnTimeout)->toBeTrue()->and($config->fallbackOnServerError)->toBeFalse()
        ->and($config->skipMissingSender)->toBeTrue()->and($config->strategy)->toBe(RoutingStrategy::Failover)
        ->and($config->strictVia)->toBeFalse()->and($config->maxSeconds)->toBe(30)->and($config->cacheStore)->toBe('redis')
        ->and($config->breakerEnabled)->toBeFalse()->and($config->breakerThreshold)->toBe(5)
        ->and($config->breakerCooldown)->toBe(90)->and($config->problems)->toBe([]);
});

it('parses weights from a string or an array', function (string|array $weights) {
    $config = routingConfigFrom(['default' => 'mimsms,revesms', 'routing' => ['weights' => $weights]]);

    expect($config->weights)->toBe(['mimsms' => 70, 'revesms' => 30])->and($config->problems)->toBe([]);
})->with(['mimsms:70, revesms:30', [['mimsms' => 70, 'revesms' => '30']]]);

it('drops unusable weights with a problem', function (mixed $weights, string $named) {
    $config = routingConfigFrom(['default' => 'mimsms', 'routing' => ['weights' => $weights]]);

    expect($config->weights)->toBe([])->and($config->problems)->toHaveCount(1)
        ->and($config->problems[0])->toContain($named);
})->with([
    ['mimsms:abc', 'abc'],
    ['mimsms:0', '0'],
    [['mimsms' => 0], '0'],
    ['mimsms', "'mimsms'"],
    [['revesms' => 10], 'revesms'],
    [70, '70'],
]);

it('reports a bad value once and uses the default', function (array $overrides, array $named) {
    $config = routingConfigFrom($overrides + ['default' => 'mimsms']);

    expect($config->problems)->toHaveCount(1)->and($config->problems[0])->toContain(...$named)
        ->and($config->strategy)->toBe(RoutingStrategy::RoundRobin)
        ->and($config->skipMissingSender)->toBeFalse()->and($config->maxSeconds)->toBe(55)
        ->and($config->fallbackOnTimeout)->toBeFalse()->and($config->breakerEnabled)->toBeTrue();
})->with([
    'strategy' => [['routing' => ['strategy' => 'fastest']], ['routing.strategy', 'fastest', 'round_robin']],
    'strategy type' => [['routing' => ['strategy' => ['weighted']]], ['routing.strategy', 'array']],
    'missing_sender' => [['missing_sender' => 'maybe'], ['maybe', 'skip']],
    'unknown default' => [['default' => 'mimsms,nope'], ['default', 'nope', 'mimsms']],
    'default type' => [['default' => 5], ['default', '5']],
    'unknown fallback' => [['fallback' => 'nope'], ['fallback', 'nope']],
    'unknown sender provider' => [['senders' => ['acme' => ['nope' => 'X']]], ['senders.acme', 'nope']],
    'sender entry' => [['senders' => ['acme' => 'ACME']], ['senders.acme', 'ACME']],
    'senders' => [['senders' => 'ACME'], ['senders', 'ACME']],
    'error code' => [
        ['providers' => ['mimsms' => ['apikey' => 'secret', 'error_codes' => ['208' => 'NOPE']]]],
        ['providers.mimsms.error_codes', '208', 'NOPE', 'INSUFFICIENT_BALANCE'],
    ],
    'error codes type' => [['providers' => ['mimsms' => ['error_codes' => '208']]], ['providers.mimsms.error_codes']],
    'max_seconds zero' => [['routing' => ['max_seconds' => 0]], ['max_seconds', '0']],
    'max_seconds text' => [['routing' => ['max_seconds' => 'soon']], ['max_seconds', 'soon']],
    'timeout flag typo' => [['fallback_on_timeout' => 'flase'], ['fallback_on_timeout', 'flase', 'true or false']],
    'breaker flag typo' => [['routing' => ['circuit_breaker' => ['enabled' => 'flase']]], ['circuit_breaker.enabled', 'flase', 'true or false']],
    'routing' => [['routing' => 'weighted'], ['routing', 'weighted']],
    'cache store' => [['routing' => ['cache_store' => ['redis']]], ['cache_store', 'array']],
]);

it('keeps breaker numbers at one or more', function (mixed $value, int $threshold, int $cooldown) {
    $config = routingConfigFrom(['routing' => ['circuit_breaker' => ['threshold' => $value, 'cooldown' => $value]]]);

    expect($config->breakerThreshold)->toBe($threshold)->and($config->breakerCooldown)->toBe($cooldown)
        ->and($config->problems)->toHaveCount(2);
})->with([[0, 1, 1], [-5, 1, 1], ['many', 3, 60]]);

it('splits active and reserve providers', function () {
    $config = routingConfigFrom(['default' => 'mimsms,revesms', 'fallback' => 'revesms,bulksmsbd']);

    expect($config->active)->toBe(['mimsms', 'revesms'])->and($config->reserve)->toBe(['bulksmsbd']);
});

it('keeps unknown active names only when nothing else can send', function () {
    expect(routingConfigFrom(['default' => 'nope'])->active)->toBe(['nope'])
        ->and(routingConfigFrom(['default' => 'nope', 'fallback' => 'mimsms'])->active)->toBe([]);
});

it('keeps sender names as strings and keeps empty senders', function () {
    $config = routingConfigFrom(['senders' => [
        'acme' => ['mimsms' => 8809612345678, 'revesms' => null, 'bulksmsbd' => ['x']],
        'later' => ['mimsms' => ''],
    ]]);

    expect($config->senders)->toBe(['acme' => ['mimsms' => '8809612345678'], 'later' => []])
        ->and($config->problems)->toBe([]);
});

it('knows which providers never leave the machine', function () {
    $config = routingConfigFrom(['providers' => ['sandbox' => ['driver' => 'log'], 'log' => ['driver' => 'log']]]);

    expect($config->isLocal('log'))->toBeTrue()->and($config->isLocal('array'))->toBeTrue()
        ->and($config->isLocal('sandbox'))->toBeTrue()->and($config->isLocal('mimsms'))->toBeFalse();
});

function routingConfigStrictly(array $config): RoutingConfig
{
    set_error_handler(fn (int $level, string $message) => throw new ErrorException($message, 0, $level));

    try {
        return routingConfigFrom($config);
    } finally {
        restore_error_handler();
    }
}

it('keeps a sender name whose entry is not an array, so it is never sent as typed', function () {
    $config = routingConfigFrom(['senders' => ['acme' => 'ACME']]);
    $resolver = new SenderResolver($config->senders);

    expect($config->senders)->toBe(['acme' => []])
        ->and($resolver->nameFor('acme', 'mimsms'))->toBeNull()
        ->and($resolver->isMissing('acme', 'mimsms'))->toBeTrue()
        ->and($config->problems)->toHaveCount(1)
        ->and($config->problems[0])->toContain('senders.acme', 'ACME', 'missing_sender')
        ->not->toContain('ignored');
});

it('caps a huge number at the upper bound', function (string $setting, string $property, int $max, mixed $value) {
    $overrides = [];
    data_set($overrides, $setting, $value);

    $config = routingConfigStrictly($overrides);

    expect($config->{$property})->toBe($max)->and($config->problems)->toHaveCount(1)
        ->and($config->problems[0])->toContain($setting, var_export($value, true), "1 to {$max}");
})->with([
    'max_seconds' => ['routing.max_seconds', 'maxSeconds', 86400],
    'threshold' => ['routing.circuit_breaker.threshold', 'breakerThreshold', 1000],
    'cooldown' => ['routing.circuit_breaker.cooldown', 'breakerCooldown', 86400],
])->with(['INF' => [INF], 'float' => [1e30], 'exponent' => ['1e30'], 'digits' => ['99999999999999999999']]);

it('caps a huge weight', function (mixed $weights) {
    $config = routingConfigStrictly(['default' => 'mimsms', 'routing' => ['weights' => $weights]]);

    expect($config->weights)->toBe(['mimsms' => 1000])->and($config->problems)->toHaveCount(1)
        ->and($config->problems[0])->toContain('routing.weights', 'mimsms', '1 to 1000');
})->with([
    'INF' => [['mimsms' => INF]],
    'float' => [['mimsms' => 1e30]],
    'exponent' => ['mimsms:1e30'],
    'digits' => ['mimsms:99999999999999999999'],
    'just over' => [['mimsms' => 1001]],
]);

it('treats NAN as not a number', function () {
    $config = routingConfigStrictly(['routing' => ['max_seconds' => NAN, 'circuit_breaker' => ['threshold' => NAN, 'cooldown' => NAN]]]);

    expect($config->maxSeconds)->toBe(55)->and($config->breakerThreshold)->toBe(3)
        ->and($config->breakerCooldown)->toBe(60)->and($config->problems)->toHaveCount(3);
});

it('treats a blank boolean like an unset one', function (string $blank) {
    $config = routingConfigFrom([
        'fallback_on_timeout' => $blank,
        'fallback_on_server_error' => $blank,
        'routing' => ['strict_via' => $blank, 'circuit_breaker' => ['enabled' => $blank]],
    ]);

    expect($config->fallbackOnTimeout)->toBeFalse()->and($config->fallbackOnServerError)->toBeTrue()
        ->and($config->strictVia)->toBeFalse()->and($config->breakerEnabled)->toBeTrue()
        ->and($config->problems)->toBe([]);
})->with(['empty' => [''], 'spaces' => ['   ']]);

it('reports a weight listed twice and keeps the last', function () {
    $config = routingConfigFrom(['default' => 'mimsms', 'routing' => ['weights' => 'mimsms:5,mimsms:6']]);

    expect($config->weights)->toBe(['mimsms' => 6])->and($config->problems)->toHaveCount(1)
        ->and($config->problems[0])->toContain('mimsms', 'more than once');
});
