<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use DevWizard\Textify\Routing\CircuitBreaker;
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

        $timeouts = $this->showProviders($manager, $config, $pool, $problems);
        $this->showSenders($config, $pool);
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
     * @param  list<string>  $problems
     * @return array<string, float> timeouts of the providers that can send for real
     */
    private function showProviders(TextifyManager $manager, RoutingConfig $config, array $pool, array &$problems): array
    {
        $breaker = new CircuitBreaker($config->cacheStore, $config->breakerEnabled, $config->breakerThreshold, $config->breakerCooldown);
        $weighted = $config->strategy === RoutingStrategy::Weighted;
        $rows = $timeouts = [];

        foreach ($pool as $name) {
            $active = in_array($name, $config->active, true);
            $timeout = null;

            if ($manager->hasProvider($name)) {
                try {
                    $configured = $manager->getDriver($name)->getConfig()['timeout'] ?? null;
                    $timeout = is_numeric($configured) ? (float) $configured : 30.0;
                } catch (\Throwable $exception) {
                    $problems[] = SafeLog::redact($exception->getMessage());
                }
            }

            if ($timeout !== null && ! $config->isLocal($name)) {
                $timeouts[$name] = $timeout;
            }

            $rows[] = [
                $name,
                $active ? 'active' : 'reserve',
                $weighted && $active ? (string) ($config->weights[$name] ?? 0) : '-',
                $config->breakerEnabled ? $breaker->state($name) : 'off',
                $timeout === null ? '-' : (string) $timeout,
            ];
        }

        $this->rows(['Provider', 'Group', 'Weight', 'Circuit breaker', 'Timeout'], $rows);

        return $timeouts;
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

        $jobTimeout = (int) config('textify.queue.timeout', 60);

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
