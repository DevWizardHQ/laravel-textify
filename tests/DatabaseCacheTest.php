<?php

declare(strict_types=1);

use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Tests\Support\FakeProvider;
use Illuminate\Cache\ArrayStore;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    $this->freezeTime();
    Schema::create('cache', function (Blueprint $table) {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    config()->set('cache.stores.database', ['driver' => 'database', 'table' => 'cache', 'connection' => null]);
    config()->set('cache.default', 'database');
});

function databaseBreaker(string $store = 'database'): CircuitBreaker
{
    return new CircuitBreaker($store, true, 3, 60);
}

function cacheRows(): array
{
    return DB::table('cache')->orderBy('key')->get()->map(fn ($row): array => (array) $row)->all();
}

it('writes no breaker state inside a transaction', function () {
    DB::transaction(function () {
        databaseBreaker()->recordFailure('alpha', FailureReason::InsufficientBalance);
        databaseBreaker()->recordFailure('alpha', FailureReason::ConnectionFailed);
    });

    expect(cacheRows())->toBe([]);
});

it('reads the breaker inside a transaction without changing it', function () {
    databaseBreaker()->recordFailure('alpha', FailureReason::InsufficientBalance);
    $this->travel(61)->seconds();
    $before = cacheRows();

    DB::transaction(function () use ($before) {
        expect(databaseBreaker()->state('alpha'))->toBe(CircuitBreaker::HALF_OPEN)
            ->and(databaseBreaker()->acquire('alpha'))->toBeTrue();
        databaseBreaker()->recordSuccess('alpha');
        expect(cacheRows())->toBe($before);
    });
});

it('refuses a cooling provider inside a transaction', function () {
    databaseBreaker()->recordFailure('alpha', FailureReason::InsufficientBalance);

    DB::transaction(fn () => expect(databaseBreaker()->acquire('alpha'))->toBeFalse());
});

it('writes no round robin counter inside a transaction', function () {
    foreach (['a', 'b'] as $name) {
        app('textify.manager')->extend($name, new FakeProvider($name));
    }
    config()->set('textify.default', 'a,b');

    DB::transaction(fn () => Textify::send('01711111111', 'Hi'));
    expect(cacheRows())->toBe([]);

    Textify::send('01711111111', 'Hi');
    expect(cacheRows())->not->toBe([]);
});

it('keeps writing to another store inside a transaction', function () {
    DB::transaction(fn () => databaseBreaker('array')->recordFailure('alpha', FailureReason::InsufficientBalance));

    expect(databaseBreaker('array')->state('alpha'))->toBe(CircuitBreaker::OPEN);
});

it('does not report a repeated write of the same value as a broken cache', function () {
    Log::spy();

    databaseBreaker()->recordFailure('alpha', FailureReason::InsufficientBalance);
    databaseBreaker()->recordFailure('alpha', FailureReason::InsufficientBalance);

    Log::shouldNotHaveReceived('log', fn (string $level, string $message) => str_contains($message, 'unavailable'));
    expect(databaseBreaker()->state('alpha'))->toBe(CircuitBreaker::OPEN);
});

it('accepts a store that says no to an unchanged value', function () {
    Log::spy();
    Cache::extend('unchanged', fn () => Cache::repository(new class extends ArrayStore
    {
        public function put($key, $value, $seconds)
        {
            $same = $this->get($key) === $value;

            return parent::put($key, $value, $seconds) && ! $same;
        }
    }));
    config()->set('cache.stores.unchanged', ['driver' => 'unchanged']);

    databaseBreaker('unchanged')->recordFailure('alpha', FailureReason::InsufficientBalance);
    databaseBreaker('unchanged')->recordFailure('alpha', FailureReason::InsufficientBalance);

    Log::shouldNotHaveReceived('log', fn (string $level, string $message) => str_contains($message, 'unavailable'));
});

it('writes no state to a failover store that holds a database store', function () {
    config()->set('cache.stores.spare', ['driver' => 'failover', 'stores' => ['database', 'array']]);

    DB::transaction(fn () => databaseBreaker('spare')->recordFailure('alpha', FailureReason::InsufficientBalance));
    expect(cacheRows())->toBe([]);

    databaseBreaker('spare')->recordFailure('alpha', FailureReason::InsufficientBalance);
    expect(cacheRows())->not->toBe([]);
});

it('keeps writing to a failover store without a database store', function () {
    config()->set('cache.stores.spare', ['driver' => 'failover', 'stores' => ['array']]);

    DB::transaction(fn () => databaseBreaker('spare')->recordFailure('alpha', FailureReason::InsufficientBalance));

    expect(databaseBreaker('spare')->state('alpha'))->toBe(CircuitBreaker::OPEN);
});
