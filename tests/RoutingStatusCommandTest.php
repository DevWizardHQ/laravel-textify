<?php

declare(strict_types=1);

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function () {
    config()->set('cache.default', 'array');
    config()->set('textify.default', 'a,b');
    config()->set('textify.fallback', 'c');
    statusFakes();
});

/** @return array<string, FakeProvider> */
function statusFakes(array $replies = []): array
{
    $fakes = [];

    foreach (['a', 'b', 'c'] as $name) {
        $fakes[$name] = new FakeProvider($name, $replies[$name] ?? [], ['timeout' => 20]);
        app('textify.manager')->extend($name, $fakes[$name]);
    }

    return $fakes;
}

/** @return array{int, string} */
function statusRun(string $command = 'textify:routing', array $options = []): array
{
    test()->withoutMockingConsoleOutput();
    $output = new BufferedOutput;

    return [Artisan::call($command, $options, $output), $output->fetch()];
}

it('shows a healthy setup', function () {
    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)
        ->and($output)->toContain('round_robin', 'strict_via', 'max_seconds', 'missing_sender')
        ->toMatch('/\|\s*a\s*\|\s*active\s*\|\s*-\s*\|\s*closed\s*\|\s*20\s*\|/')
        ->toMatch('/\|\s*c\s*\|\s*reserve\s*\|/')
        ->not->toContain('Problems', 'Sender');
});

it('shows weights only for the weighted strategy', function () {
    config()->set('textify.routing.strategy', 'weighted');
    config()->set('textify.routing.weights', 'a:70,b:30');

    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)
        ->and($output)->toMatch('/\|\s*a\s*\|\s*active\s*\|\s*70\s*\|/')
        ->toMatch('/\|\s*c\s*\|\s*reserve\s*\|\s*-\s*\|/');
});

it('shows an open breaker', function () {
    (new CircuitBreaker(null, true, 1, 60))->recordFailure('a', FailureReason::ConnectionFailed);

    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)->and($output)->toMatch('/\|\s*a\s*\|\s*active\s*\|\s*-\s*\|\s*open\s*\|/');
});

it('shows a sender gap without failing', function () {
    config()->set('textify.senders', ['acme' => ['a' => 'ACME', 'c' => 'ACME3']]);

    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)->and($output)->toMatch('/\|\s*acme\s*\|\s*ACME\s*\|\s*missing\s*\|\s*ACME3\s*\|/');
});

it('reports a problem and still prints the report', function (array $config, string $expected) {
    foreach ($config as $key => $value) {
        config()->set($key, $value);
    }

    [$exit, $output] = statusRun();

    expect($exit)->toBe(1)->and($output)->toContain('Problems', $expected, 'Circuit breaker');
})->with([
    'strategy' => [['textify.routing.strategy' => 'fastest'], 'fastest'],
    'max_seconds' => [['textify.routing.max_seconds' => 60, 'textify.queue.timeout' => 60], 'queue.timeout'],
    'timeouts' => [['textify.fallback_on_timeout' => true, 'textify.routing.max_seconds' => 30], 'fallback_on_timeout'],
    'missing keys' => [['textify.default' => 'mimsms'], 'mimsms'],
    'unknown provider' => [['textify.default' => 'a,typo'], 'typo'],
    'no provider' => [['textify.default' => null, 'textify.fallback' => 'log'], 'No usable SMS provider'],
]);

it('prints no credential values', function () {
    config()->set('textify.providers.mimsms.apikey', 'SECRET-KEY');
    config()->set('textify.default', 'mimsms,a');
    app('textify.manager')->extend('a', fn () => throw new RuntimeException('GET https://gate.test/send?apikey=SECRET-KEY failed'));

    [$exit, $output] = statusRun();

    expect($exit)->toBe(1)->and($output)->not->toContain('SECRET-KEY');
});

it('sends nothing and leaves the routing state alone', function () {
    $fakes = statusFakes();
    $breaker = new CircuitBreaker(null, true, 1, 60);
    $breaker->recordFailure('c', FailureReason::ConnectionFailed);
    $this->travel(61)->seconds();
    $first = app('textify.manager')->router()->candidates();

    statusRun();
    statusRun();

    expect($first)->toBe(['a', 'b', 'c'])
        ->and(app('textify.manager')->router()->candidates())->toBe(['b', 'a', 'c'])
        ->and($breaker->acquire('c'))->toBeTrue()
        ->and($fakes['a']->sent)->toBe([]);
});

it('tests only the named provider', function () {
    config()->set('textify.fallback', 'b');
    $fakes = statusFakes(['a' => [TextifyResponse::failed('down', TextifyResponse::ERROR_CONNECTION_FAILED)]]);

    [$exit, $output] = statusRun('textify:test', ['--to' => '01712345678', '--driver' => 'a']);

    expect($exit)->toBe(1)
        ->and($output)->toMatch('/\|\s*Provider\s*\|\s*a\s*\|/')
        ->and($fakes['b']->sent)->toBe([]);
});

it('shows the provider that answered', function () {
    statusFakes(['a' => [TextifyResponse::failed('down', TextifyResponse::ERROR_CONNECTION_FAILED)]]);

    [$exit, $output] = statusRun('textify:test', ['--to' => '01712345678']);

    expect($exit)->toBe(0)->and($output)->toMatch('/\|\s*Provider\s*\|\s*b\s*\|/');
});

it('preselects the first known name of a comma list', function () {
    config()->set('textify.default', 'typo,array');

    $this->artisan('textify:test')
        ->expectsQuestion('Which phone number should get the test SMS?', '01712345678')
        ->expectsChoice('Which provider should send it?', 'array', array_keys(config('textify.providers')))
        ->assertSuccessful();
});

it('names an unknown driver', function () {
    [$exit, $output] = statusRun('textify:test', ['--to' => '01712345678', '--driver' => 'nope']);

    expect($exit)->toBe(1)->and($output)->toContain('nope')->not->toContain('Stack trace');
});

it('reports a provider whose SDK is missing', function (string $class, string $package) {
    app('textify.manager')->extend('a', new $class([]));

    [$exit, $output] = statusRun();

    expect($exit)->toBe(1)->and($output)->toContain('Problems', "composer require {$package}");
})->with([
    'twilio' => [TwilioPlaceholderProvider::class, 'twilio/sdk'],
    'vonage' => [NexmoPlaceholderProvider::class, 'vonage/client'],
]);

it('leaves a local reserve default with an unused real fallback alone', function () {
    config()->set('textify.default', 'log');
    config()->set('textify.fallback', 'mimsms');
    config()->set('textify.providers.mimsms.apikey', null);
    config()->set('textify.providers.mimsms.username', null);
    config()->set('textify.senders', ['acme' => ['log' => 'ACME']]);

    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)
        ->and($output)->toMatch('/\|\s*log\s*\|\s*active\s*\|/')
        ->toMatch('/\|\s*mimsms\s*\|\s*unused\s*\|\s*-\s*\|\s*closed\s*\|\s*-\s*\|/')
        ->toMatch('/\|\s*Sender\s*\|\s*log\s*\|\s*\n/')
        ->not->toContain('Problems');
});

it('marks a local provider beside a real one as unused', function () {
    config()->set('textify.default', 'a,log');
    config()->set('textify.senders', ['acme' => ['a' => 'ACME', 'c' => 'ACME3']]);

    [$exit, $output] = statusRun();

    expect($exit)->toBe(0)
        ->and($output)->toMatch('/\|\s*log\s*\|\s*unused\s*\|/')
        ->toMatch('/\|\s*Sender\s*\|\s*a\s*\|\s*c\s*\|\s*\n/');
});

it('counts a null queue timeout as 60', function () {
    config()->set('textify.queue.timeout', null);
    config()->set('textify.routing.max_seconds', 60);

    [$exit, $output] = statusRun();

    expect($exit)->toBe(1)->and($output)->toContain('queue.timeout (60)');
});

it('masks the configured secrets in a creation error', function (string $key) {
    config()->set("textify.providers.a.{$key}", 'SECRET-VALUE');
    app('textify.manager')->extend('a', fn () => throw new RuntimeException('Rejected credential SECRET-VALUE'));

    [$exit, $output] = statusRun();

    expect($exit)->toBe(1)->and($output)->toContain('Rejected credential ***')->not->toContain('SECRET-VALUE');
})->with(['api_key', 'apikey', 'password', 'token', 'secret', 'auth_token', 'api_secret', 'secretkey']);

it('reports a TypeError from a provider as a failed test', function () {
    statusFakes(['a' => [new TypeError('bad apikey at https://gate.test/?apikey=SECRET')]]);

    [$exit, $output] = statusRun('textify:test', ['--to' => '01712345678', '--driver' => 'a']);

    expect($exit)->toBe(1)->and($output)->toContain('An error occurred: bad apikey at https://gate.test/')->not->toContain('SECRET');
});
