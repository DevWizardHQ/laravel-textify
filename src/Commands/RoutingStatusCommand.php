<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\ProviderRouter;
use DevWizard\Textify\Routing\RoutingConfig;
use DevWizard\Textify\Routing\RoutingStrategy;
use DevWizard\Textify\Support\SafeLog;
use DevWizard\Textify\TextifyManager;
use Illuminate\Console\Command;

class RoutingStatusCommand extends Command
{
    use WritesToTerminalOrLog;

    protected $signature = 'textify:routing';

    protected $description = 'Show the provider routing setup and report its problems';

    public function handle(): int
    {
        /** @var TextifyManager $manager */
        $manager = app('textify.manager');
        $config = $manager->routingConfig();
        $pool = [...$config->active, ...$config->reserve];
        $problems = $config->problems;

        $this->rows(['Setting', 'Value'], [
            ['strategy', $config->strategy->value],
            ['strict_via', $config->strictVia ? 'true' : 'false'],
            ['max_seconds', (string) $config->maxSeconds],
            ['missing_sender', $config->skipMissingSender ? 'skip' : 'default'],
        ]);

        $unused = ProviderRouter::unused($config, $config->active, $config->reserve);
        $timeouts = $this->showProviders($manager, $config, $pool, $unused, $problems);
        $this->showSenders($config, array_values(array_diff($pool, $unused)));
        $this->checkLimits($config, $timeouts, $problems);

        if ($problems === []) {
            $this->success('No routing problems found.');

            return self::SUCCESS;
        }

        $this->caution('Problems');

        foreach ($problems as $problem) {
            $this->failure($problem);
        }

        return self::FAILURE;
    }

    /**
     * @param  list<string>  $pool
     * @param  list<string>  $unused
     * @param  list<string>  $problems
     * @return array<string, float> timeouts of the providers that can send for real
     */
    private function showProviders(TextifyManager $manager, RoutingConfig $config, array $pool, array $unused, array &$problems): array
    {
        $breaker = new CircuitBreaker($config->cacheStore, $config->breakerEnabled, $config->breakerThreshold, $config->breakerCooldown);
        $weighted = $config->strategy === RoutingStrategy::Weighted;
        $rows = $timeouts = [];

        foreach ($pool as $name) {
            $group = match (true) {
                in_array($name, $unused, true) => 'unused',
                in_array($name, $config->active, true) => 'active',
                default => 'reserve',
            };
            $timeout = null;

            if ($group !== 'unused' && $manager->hasProvider($name)) {
                try {
                    $provider = $manager->getDriver($name);
                    $configured = $provider->getConfig()['timeout'] ?? null;
                    $timeout = is_numeric($configured) ? (float) $configured : 30.0;
                    $package = match (true) {
                        $provider instanceof TwilioPlaceholderProvider => 'twilio/sdk',
                        $provider instanceof NexmoPlaceholderProvider => 'vonage/client',
                        default => null,
                    };

                    if ($package !== null) {
                        $problems[] = "{$name} cannot send without its SDK. Install it using: composer require {$package}";
                    } elseif (! $config->isLocal($name)) {
                        $timeouts[$name] = $timeout;
                    }
                } catch (\Throwable $exception) {
                    $problems[] = SafeLog::redact($this->maskSecrets($exception->getMessage(), $name));
                }
            }

            $rows[] = [
                $name,
                $group,
                $weighted && $group === 'active' ? (string) ($config->weights[$name] ?? 0) : '-',
                $config->breakerEnabled ? $breaker->state($name) : 'off',
                $timeout === null ? '-' : (string) $timeout,
            ];
        }

        $this->rows(['Provider', 'Group', 'Weight', 'Circuit breaker', 'Timeout'], $rows);

        return $timeouts;
    }

    private function maskSecrets(string $message, string $name): string
    {
        $secrets = [];

        foreach ((array) config("textify.providers.{$name}") as $key => $value) {
            if (preg_match('/(key|password|token|secret)$/i', (string) $key) && (is_string($value) || is_int($value)) && (string) $value !== '') {
                $secrets[(string) $value] = '***';
            }
        }

        return strtr($message, $secrets);
    }

    /** @param list<string> $pool */
    private function showSenders(RoutingConfig $config, array $pool): void
    {
        if ($config->senders === []) {
            return;
        }

        $rows = [];

        foreach ($config->senders as $sender => $names) {
            $rows[] = [(string) $sender, ...array_map(fn (string $provider): string => $names[$provider] ?? 'missing', $pool)];
        }

        $this->rows(['Sender', ...$pool], $rows);
    }

    /**
     * @param  array<string, float>  $timeouts
     * @param  list<string>  $problems
     */
    private function checkLimits(RoutingConfig $config, array $timeouts, array &$problems): void
    {
        if ($config->active === [] && array_filter($config->reserve, fn (string $name): bool => ! $config->isLocal($name)) === []) {
            $problems[] = 'No usable SMS provider is configured.';
        }

        $jobTimeout = (int) (config('textify.queue.timeout') ?? 60);

        if ($jobTimeout > 0 && $config->maxSeconds >= $jobTimeout) {
            $problems[] = "routing.max_seconds ({$config->maxSeconds}) must be below queue.timeout ({$jobTimeout}).";
        }

        $firstTwo = array_slice(array_values($timeouts), 0, 2);

        if ($config->fallbackOnTimeout && count($firstTwo) === 2 && array_sum($firstTwo) > $config->maxSeconds) {
            $problems[] = 'fallback_on_timeout is on, but the first two providers can wait '.array_sum($firstTwo)
                ." seconds, more than routing.max_seconds ({$config->maxSeconds}).";
        }
    }
}
