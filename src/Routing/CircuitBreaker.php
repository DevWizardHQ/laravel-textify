<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

use Closure;
use DevWizard\Textify\Support\CacheTransaction;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

final class CircuitBreaker
{
    public const CLOSED = 'closed';

    public const OPEN = 'open';

    public const HALF_OPEN = 'half_open';

    private const PROBE_SECONDS = 120;

    private const OPEN_UNTIL_GRACE_SECONDS = 86400;

    public function __construct(
        private ?string $store,
        private bool $enabled,
        private int $threshold,
        private int $cooldown,
    ) {}

    public function state(string $provider): string
    {
        return $this->guard($provider, self::CLOSED, function (Repository $cache) use ($provider): string {
            $openUntil = $cache->get($this->key($provider, 'open_until'));

            return match (true) {
                $openUntil === null => self::CLOSED,
                $this->coolingDown($openUntil), $cache->has($this->key($provider, 'probe')) => self::OPEN,
                default => self::HALF_OPEN,
            };
        });
    }

    public function acquire(string $provider): bool
    {
        return $this->guard($provider, true, function (Repository $cache) use ($provider): bool {
            $openUntil = $cache->get($this->key($provider, 'open_until'));

            if ($openUntil === null) {
                return true;
            }

            return ! $this->coolingDown($openUntil)
                && (CacheTransaction::holdsWrites($cache)
                    ? ! $cache->has($this->key($provider, 'probe'))
                    : $cache->add($this->key($provider, 'probe'), 1, self::PROBE_SECONDS));
        });
    }

    public function recordSuccess(string $provider): void
    {
        $this->guard($provider, null, function (Repository $cache) use ($provider): void {
            if (CacheTransaction::holdsWrites($cache)) {
                return;
            }

            $wasOpened = $cache->get($this->key($provider, 'open_until')) !== null;

            (new RateLimiter($cache))->clear($this->key($provider, 'failures'));
            $cache->forget($this->key($provider, 'open_until'));
            $cache->forget($this->key($provider, 'probe'));

            if ($wasOpened) {
                SafeLog::write('info', 'Textify provider restored', ['provider' => $provider]);
            }
        });
    }

    public function recordFailure(string $provider, ?FailureReason $reason): void
    {
        $this->guard($provider, null, function (Repository $cache) use ($provider, $reason): void {
            if (CacheTransaction::holdsWrites($cache)) {
                return;
            }

            $openUntil = $cache->get($this->key($provider, 'open_until'));
            $opensAtOnce = $reason?->opensBreakerAtOnce() ?? false;

            if (! $opensAtOnce && ! $reason?->countsTowardBreaker()) {
                if ($openUntil !== null && ! $this->coolingDown($openUntil)) {
                    $cache->forget($this->key($provider, 'probe'));
                }

                return;
            }

            $limiter = new RateLimiter($cache);
            $failures = $this->key($provider, 'failures');

            if ($openUntil === null && ! $opensAtOnce && $limiter->increment($failures, $this->cooldown) < $this->threshold) {
                return;
            }

            $until = now()->getTimestamp() + $this->cooldown;
            $stored = $cache->put($this->key($provider, 'open_until'), $until, $this->cooldown + self::OPEN_UNTIL_GRACE_SECONDS);

            // MySQL reports an unchanged row as not written.
            if (! $stored && (int) $cache->get($this->key($provider, 'open_until')) !== $until) {
                throw new \RuntimeException('The cache store refused the write.');
            }

            $limiter->clear($failures);
            $cache->forget($this->key($provider, 'probe'));

            if ($openUntil === null || ! $this->coolingDown($openUntil)) {
                SafeLog::write('warning', 'Textify provider paused', ['provider' => $provider]);
            }
        });
    }

    private function guard(string $provider, mixed $whenClosed, Closure $work): mixed
    {
        if (! $this->enabled) {
            return $whenClosed;
        }

        try {
            return $work(Cache::store($this->store));
        } catch (\Throwable $exception) {
            SafeLog::write('warning', 'Textify circuit breaker cache unavailable', [
                'provider' => $provider,
                'error' => $exception->getMessage(),
            ]);

            return $whenClosed;
        }
    }

    private function coolingDown(mixed $openUntil): bool
    {
        return now()->getTimestamp() < (int) $openUntil;
    }

    private function key(string $provider, string $name): string
    {
        return "textify:breaker:{$provider}:{$name}";
    }
}
