<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

final readonly class RoutingConfig
{
    /**
     * @param  list<string>  $active
     * @param  list<string>  $reserve
     * @param  array<string, int>  $weights
     * @param  array<string, array<string, string>>  $senders
     * @param  list<string>  $problems
     * @param  array<string, string>  $drivers
     */
    private function __construct(
        public array $active,
        public array $reserve,
        public RoutingStrategy $strategy,
        public array $weights,
        public bool $strictVia,
        public int $maxSeconds,
        public ?string $cacheStore,
        public bool $breakerEnabled,
        public int $breakerThreshold,
        public int $breakerCooldown,
        public bool $fallbackOnTimeout,
        public bool $fallbackOnServerError,
        public array $senders,
        public bool $skipMissingSender,
        public array $problems,
        private array $drivers,
    ) {}

    /**
     * @param  array  $config  the whole textify config
     * @param  list<string>  $registered  provider names
     */
    public static function fromArray(array $config, array $registered): self
    {
        $problems = [];
        $routing = self::section($config['routing'] ?? null, 'routing', $problems);
        $breaker = self::section($routing['circuit_breaker'] ?? null, 'routing.circuit_breaker', $problems);

        $drivers = [];

        foreach (self::section($config['providers'] ?? null, 'providers', $problems) as $name => $provider) {
            if (! is_array($provider)) {
                continue;
            }

            if (is_string($provider['driver'] ?? null)) {
                $drivers[$name] = $provider['driver'];
            }

            self::checkErrorCodes($provider['error_codes'] ?? null, "providers.{$name}.error_codes", $problems);
        }

        $real = fn (string $name): bool => ! self::localDriver($drivers, $name);
        $listed = self::listed($config['default'] ?? null, 'default', $problems);
        $active = self::known($listed, $registered, 'default', $problems);
        $reserve = self::known(self::listed($config['fallback'] ?? null, 'fallback', $problems), $registered, 'fallback', $problems);

        if (count($active) < count($listed) && array_filter($active, $real) === []) {
            $active = [];
        }

        $reserve = array_values(array_diff($reserve, $active));

        if ($active === [] && $reserve === []) {
            $active = array_values(array_filter($listed, $real)) ?: $listed;
        }

        return new self(
            active: $active,
            reserve: $reserve,
            strategy: self::strategy($routing['strategy'] ?? null, $problems),
            weights: self::weights($routing['weights'] ?? null, $active, $problems),
            strictVia: self::boolean($routing['strict_via'] ?? null, false, 'routing.strict_via', $problems),
            maxSeconds: self::number($routing['max_seconds'] ?? null, 55, 55, 86400, 'routing.max_seconds', $problems),
            cacheStore: self::cacheStore($routing['cache_store'] ?? null, $problems),
            breakerEnabled: self::boolean($breaker['enabled'] ?? null, true, 'routing.circuit_breaker.enabled', $problems),
            breakerThreshold: self::number($breaker['threshold'] ?? null, 3, 1, 1000, 'routing.circuit_breaker.threshold', $problems),
            breakerCooldown: self::number($breaker['cooldown'] ?? null, 60, 1, 86400, 'routing.circuit_breaker.cooldown', $problems),
            fallbackOnTimeout: self::boolean($config['fallback_on_timeout'] ?? null, false, 'fallback_on_timeout', $problems),
            fallbackOnServerError: self::boolean($config['fallback_on_server_error'] ?? null, true, 'fallback_on_server_error', $problems),
            senders: self::senders($config['senders'] ?? null, $registered, $problems),
            skipMissingSender: self::skipMissingSender($config['missing_sender'] ?? null, $problems),
            problems: $problems,
            drivers: $drivers,
        );
    }

    /** @return list<string> trimmed, unique, without '' and 'default' */
    public static function names(string|array|null $providers): array
    {
        $names = [];

        foreach (is_array($providers) ? $providers : explode(',', $providers ?? '') as $name) {
            $name = is_string($name) || is_int($name) ? trim((string) $name) : '';

            if ($name !== '' && $name !== 'default') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /** True when the provider's configured driver (or its name) is log or array. */
    public function isLocal(string $provider): bool
    {
        return self::localDriver($this->drivers, $provider);
    }

    private static function localDriver(array $drivers, string $provider): bool
    {
        return in_array($drivers[$provider] ?? $provider, ['log', 'array'], true);
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }

    private static function section(mixed $value, string $setting, array &$problems): array
    {
        if (is_array($value)) {
            return $value;
        }

        if ($value !== null && $value !== '') {
            $problems[] = "{$setting} is ".self::show($value).'; it must be an array. It is ignored.';
        }

        return [];
    }

    private static function listed(mixed $value, string $setting, array &$problems): array
    {
        if ($value === null || is_string($value)) {
            return self::names($value);
        }

        if (is_array($value) && array_filter($value, fn (mixed $name): bool => $name !== null && ! is_string($name)) === []) {
            return self::names($value);
        }

        $problems[] = "{$setting} is ".self::show($value).'; use a provider name, a comma list or an array of names.';

        return is_array($value) ? self::names($value) : [];
    }

    private static function known(array $names, array $registered, string $setting, array &$problems): array
    {
        foreach (array_diff($names, $registered) as $unknown) {
            $problems[] = "{$setting} names the unknown provider ".self::show($unknown).'; known providers: '.implode(', ', $registered).'.';
        }

        return array_values(array_intersect($names, $registered));
    }

    private static function strategy(mixed $value, array &$problems): RoutingStrategy
    {
        if ($value === null || $value === '') {
            return RoutingStrategy::RoundRobin;
        }

        $strategy = is_string($value) ? RoutingStrategy::tryFrom(strtolower(trim($value))) : null;

        if ($strategy === null) {
            $problems[] = 'routing.strategy is '.self::show($value).'; allowed: '
                .implode(', ', array_column(RoutingStrategy::cases(), 'value')).'. Using round_robin.';
        }

        return $strategy ?? RoutingStrategy::RoundRobin;
    }

    private static function weights(mixed $value, array $active, array &$problems): array
    {
        $format = "use 'name:weight,name:weight' or ['name' => weight] with whole numbers of 1 or more";
        $pairs = [];

        if (is_string($value)) {
            foreach (array_filter(array_map(trim(...), explode(',', $value)), fn (string $entry): bool => $entry !== '') as $entry) {
                [$name, $weight] = array_pad(explode(':', $entry, 2), 2, null);
                $pairs[] = [trim($name), $weight === null ? null : trim($weight), $entry];
            }
        } elseif (is_array($value)) {
            foreach ($value as $name => $weight) {
                $pairs[] = [(string) $name, $weight, $name.':'.self::show($weight)];
            }
        } elseif ($value !== null) {
            $problems[] = 'routing.weights is '.self::show($value)."; {$format}.";
        }

        $weights = [];

        foreach ($pairs as [$name, $weight, $entry]) {
            $huge = is_numeric($weight) && $weight > 1000;

            if (! $huge && (! (is_int($weight) || (is_string($weight) && ctype_digit($weight))) || (int) $weight < 1)) {
                $problems[] = 'routing.weights has the bad entry '.self::show($entry)."; {$format}.";
            } elseif (! in_array($name, $active, true)) {
                $problems[] = 'routing.weights names '.self::show($name).', which is not in default; only these can be weighted: '
                    .implode(', ', $active).'.';
            } else {
                if ($huge) {
                    $problems[] = 'routing.weights has the entry '.self::show($entry).'; allowed: 1 to 1000. Using 1000.';
                }

                if (isset($weights[$name])) {
                    $problems[] = 'routing.weights names '.self::show($name).' more than once; the last weight is used.';
                }

                $weights[$name] = $huge ? 1000 : (int) $weight;
            }
        }

        return $weights;
    }

    private static function boolean(mixed $value, bool $default, string $setting, array &$problems): bool
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $default;
        }

        $boolean = is_float($value) && is_nan($value) ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($boolean === null) {
            $problems[] = "{$setting} is ".self::show($value).'; allowed: true or false. Using '.self::show($default).'.';
        }

        return $boolean ?? $default;
    }

    private static function number(mixed $value, int $default, int $tooLow, int $max, string $setting, array &$problems): int
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $numeric = is_numeric($value) && ! (is_float($value) && is_nan($value));

        if ($numeric && $value >= 1 && $value <= $max) {
            return (int) $value;
        }

        $used = match (true) {
            ! $numeric => $default,
            $value < 1 => $tooLow,
            default => $max,
        };
        $problems[] = "{$setting} is ".self::show($value)."; allowed: a number from 1 to {$max}. Using {$used}.";

        return $used;
    }

    private static function cacheStore(mixed $value, array &$problems): ?string
    {
        if ($value !== null && ! is_string($value)) {
            $problems[] = 'routing.cache_store is '.self::show($value).'; use a cache store name or null. Using the app default.';

            return null;
        }

        return trim($value ?? '') ?: null;
    }

    private static function senders(mixed $value, array $registered, array &$problems): array
    {
        $senders = [];

        foreach (self::section($value, 'senders', $problems) as $sender => $entries) {
            $senders[$sender] = [];

            if (! is_array($entries)) {
                $problems[] = "senders.{$sender} is ".self::show($entries).'; it must be an array of provider => name. '
                    .'Until fixed, each provider uses its own default sender, or is skipped, as missing_sender says.';

                continue;
            }

            foreach ($entries as $provider => $name) {
                if (! in_array((string) $provider, $registered, true)) {
                    $problems[] = "senders.{$sender} names the unknown provider ".self::show($provider)
                        .'; known providers: '.implode(', ', $registered).'.';

                    continue;
                }

                $name = SenderResolver::clean($name);

                if ($name !== null) {
                    $senders[$sender][$provider] = $name;
                }
            }
        }

        return $senders;
    }

    private static function skipMissingSender(mixed $value, array &$problems): bool
    {
        if ($value === null || $value === '') {
            return false;
        }

        $mode = is_string($value) ? strtolower(trim($value)) : null;

        if ($mode !== 'default' && $mode !== 'skip') {
            $problems[] = 'missing_sender is '.self::show($value).'; allowed: default, skip. Using default.';
        }

        return $mode === 'skip';
    }

    private static function checkErrorCodes(mixed $value, string $setting, array &$problems): void
    {
        foreach (self::section($value, $setting, $problems) as $code => $reason) {
            if (! is_string($reason) || FailureReason::tryFrom($reason) === null) {
                $problems[] = "{$setting} maps code ".self::show($code).' to '.self::show($reason).'; allowed: '
                    .implode(', ', array_column(FailureReason::cases(), 'value')).'.';
            }
        }
    }
}
