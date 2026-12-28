<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

use Closure;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Support\CacheTransaction;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;

final class ProviderRouter
{
    private static ?\WeakMap $thrown = null;

    private Closure $random;

    private bool $problemsReported = false;

    /**
     * @param  Closure(string): TextifyProviderInterface  $resolve
     * @param  ?Closure(int): int  $random  returns 1..max
     */
    public function __construct(
        private RoutingConfig $config,
        private CircuitBreaker $breaker,
        private SenderResolver $senders,
        private Closure $resolve,
        ?Closure $random = null,
    ) {
        $this->random = $random ?? fn (int $max): int => random_int(1, $max);
    }

    /** @internal */
    public static function failureFor(\Throwable $exception): ?TextifyResponse
    {
        return self::$thrown[$exception] ?? null;
    }

    /**
     * @param  ?list<string>  $via
     * @param  ?list<string>  $fallbacks  null = configured, [] = none
     * @return list<string>
     */
    public function candidates(?array $via = null, ?array $fallbacks = null): array
    {
        $via = RoutingConfig::names($via);
        $strict = $via !== [] && $this->config->strictVia;

        $lead = $via ?: $this->config->active;
        $others = $via !== [] && $fallbacks === null && ! $strict ? array_values(array_diff($this->config->active, $lead)) : [];
        $reserve = match (true) {
            $fallbacks !== null => RoutingConfig::names($fallbacks),
            $strict => [],
            default => $this->config->reserve,
        };

        if (self::localOnly($this->config, $lead)) {
            return $lead;
        }

        $local = self::unused($this->config, $lead, [...$others, ...$reserve]);

        if ($local !== []) {
            SafeLog::write('warning', 'Textify ignores log and array providers next to real ones', ['providers' => $local]);
            $lead = array_values(array_diff($lead, $local));
            $others = array_values(array_diff($others, $local));
            $reserve = array_values(array_diff($reserve, $local));
        }

        $all = array_values(array_unique([...$lead, ...$others, ...$reserve]));
        $open = count($all) > 1
            ? array_values(array_filter($all, fn (string $name): bool => $this->breaker->state($name) === CircuitBreaker::OPEN))
            : [];

        $ordered = $this->order($lead, array_values(array_diff($lead, $open)));

        return array_values(array_unique([...$ordered, ...array_diff($others, $open), ...array_diff($reserve, $open), ...$open]));
    }

    /**
     * @internal
     *
     * @param  list<string>  $lead
     * @param  list<string>  $rest
     * @return list<string> names a send led by this group never uses
     */
    public static function unused(RoutingConfig $config, array $lead, array $rest): array
    {
        $all = array_values(array_unique([...$lead, ...$rest]));

        return self::localOnly($config, $lead)
            ? array_values(array_diff($all, $lead))
            : array_values(array_filter($all, $config->isLocal(...)));
    }

    /** @param list<string> $lead */
    private static function localOnly(RoutingConfig $config, array $lead): bool
    {
        return $lead !== [] && array_filter($lead, $config->isLocal(...)) === $lead;
    }

    public function send(string $to, string $message, string|array|null $from, ?array $via = null, ?array $fallbacks = null, array $metadata = []): TextifyResponse
    {
        $this->reportProblems();

        $queue = $this->candidates($via, $fallbacks) ?: throw $this->emptyPool($fallbacks);
        $pooled = count($queue) > 1;
        $started = now();
        $attempts = $deferred = [];
        $last = $lastName = $unresolved = null;
        $usable = $senderSkipped = false;

        while (($name = array_shift($queue)) !== null) {
            try {
                $provider = ($this->resolve)($name);
                $accepts = $provider->validatePhoneNumber($to);
            } catch (\Throwable $exception) {
                $unresolved = $exception;
                $attempts[] = $this->attempt($name, FailureReason::ProviderUnavailable->errorCode(), FailureReason::ProviderUnavailable);
                SafeLog::write('error', 'Textify provider is unavailable', ['provider' => $name, 'exception' => $exception::class]);

                continue;
            }

            $usable = true;

            if (! $accepts) {
                continue;
            }

            $missingSender = $this->senders->isMissing($from, $name);

            if ($missingSender && $this->config->skipMissingSender) {
                $senderSkipped = true;

                continue;
            }

            if ($last !== null && $started->diffInSeconds(now(), true) + $this->timeoutOf($provider) > $this->config->maxSeconds) {
                SafeLog::write('warning', 'Textify skipped a provider that does not fit in max_seconds', ['provider' => $name]);

                continue;
            }

            if ($pooled && ! isset($deferred[$name]) && ! $this->breaker->acquire($name)) {
                $deferred[$name] = true;
                $queue[] = $name;

                continue;
            }

            if ($missingSender) {
                SafeLog::write('warning', 'Textify has no sender name for the provider; using its default', ['provider' => $name]);
            }

            $sender = $this->senders->nameFor($from, $name);
            $thrown = null;

            try {
                $response = $provider->send(new TextifyMessage($to, $message, $sender, $metadata));
                $reason = $response->isSuccessful() ? null : FailureReason::fromResponse($response);
            } catch (\Throwable $exception) {
                $thrown = $exception;
                $reason = FailureReason::fromThrowable($exception);
                $response = TextifyResponse::failed(errorCode: $reason->errorCode(), failureReason: $reason->value);
                SafeLog::write('error', 'Textify provider threw while sending', [
                    'provider' => $name,
                    'exception' => $exception::class,
                    'failure_reason' => $reason->value,
                ]);
            }

            if ($response->isSuccessful()) {
                if ($pooled) {
                    $this->breaker->recordSuccess($name);
                }

                return $response->withRouting($name, [...$attempts, $this->attempt($name, null, null)]);
            }

            if ($pooled) {
                $this->breaker->recordFailure($name, $reason);
            }

            $attempts[] = $this->attempt($name, $response->getErrorCode(), $reason);
            $last = $thrown ?? $response;
            $lastName = $name;

            if ($reason === null) {
                SafeLog::write('warning', 'Textify stopped on an unmapped provider code; map it in the provider\'s error_codes', [
                    'provider' => $name,
                    'error_code' => $response->getErrorCode(),
                ]);

                break;
            }

            if (! $reason->allowsNextProvider($this->config->fallbackOnTimeout, $this->config->fallbackOnServerError)) {
                break;
            }
        }

        if ($last instanceof \Throwable) {
            self::$thrown ??= new \WeakMap;
            self::$thrown[$last] = $response->withRouting($lastName, $attempts);

            throw $last;
        }

        if ($last !== null) {
            return $last->withRouting($lastName, $attempts);
        }

        if ($unresolved !== null && ! $usable) {
            throw $unresolved;
        }

        $failed = $senderSkipped
            ? TextifyResponse::failed('No sender name is configured for any provider', TextifyResponse::ERROR_SENDER_NOT_CONFIGURED)
            : TextifyResponse::failed('Invalid phone number format', TextifyResponse::ERROR_INVALID_PHONE_NUMBER);

        return $failed->withRouting(null, $attempts);
    }

    private function reportProblems(): void
    {
        if ($this->problemsReported) {
            return;
        }

        $this->problemsReported = true;

        foreach ($this->config->problems as $problem) {
            SafeLog::write('warning', "Textify config: {$problem}");
        }
    }

    /** @internal */
    public function emptyPool(?array $fallbacks): TextifyException
    {
        if ($this->config->active === [] && $this->config->reserve === [] && RoutingConfig::names($fallbacks) === []) {
            return TextifyException::providerNotFound('No default provider configured');
        }

        $reasons = $this->config->problems;

        if (array_filter(RoutingConfig::names($fallbacks ?? $this->config->reserve), $this->config->isLocal(...)) !== []) {
            $reasons[] = 'log and array providers in the reserve are not used.';
        }

        return new TextifyException(implode(' ', ['No usable SMS provider.', ...$reasons]));
    }

    /**
     * @param  list<string>  $lead  the whole group, which names the round robin counter
     * @param  list<string>  $healthy
     * @return list<string>
     */
    private function order(array $lead, array $healthy): array
    {
        if (count($healthy) < 2 || $this->config->strategy === RoutingStrategy::Failover) {
            return $healthy;
        }

        if ($this->config->strategy === RoutingStrategy::Weighted) {
            $weights = array_map(fn (string $name): int => $this->config->weights[$name] ?? 0, $healthy);

            if (($sum = array_sum($weights)) > 0) {
                $draw = ($this->random)($sum);

                foreach ($healthy as $index => $name) {
                    if (($draw -= $weights[$index]) <= 0) {
                        return array_values(array_unique([$name, ...$healthy]));
                    }
                }
            }
        }

        $start = $this->turn($lead, count($healthy));

        return [...array_slice($healthy, $start), ...array_slice($healthy, 0, $start)];
    }

    private function turn(array $lead, int $count): int
    {
        try {
            $cache = Cache::store($this->config->cacheStore);

            if (CacheTransaction::holdsWrites($cache)) {
                return ($this->random)($count) - 1;
            }

            $limiter = new RateLimiter($cache);
            $hits = $limiter->increment('textify:routing:rr:'.md5(implode(',', $lead)), 86400);

            if ($hits < 1) {
                throw new \RuntimeException('The cache store refused the write.');
            }

            return ($hits - 1) % $count;
        } catch (\Throwable $exception) {
            SafeLog::write('warning', 'Textify round robin cache unavailable', ['error' => $exception->getMessage()]);

            return ($this->random)($count) - 1;
        }
    }

    private function timeoutOf(TextifyProviderInterface $provider): float
    {
        $timeout = $provider->getConfig()['timeout'] ?? null;

        return is_numeric($timeout) ? (float) $timeout : 30.0;
    }

    /** @return array{provider: string, error_code: ?string, failure_reason: ?string} */
    private function attempt(string $provider, ?string $errorCode, ?FailureReason $reason): array
    {
        return ['provider' => $provider, 'error_code' => $errorCode, 'failure_reason' => $reason?->value];
    }
}
