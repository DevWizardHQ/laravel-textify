<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use DevWizard\Textify\Models\TextifyActivity;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Laravel\Prompts\Progress;

use function Laravel\Prompts\progress;

class PruneActivitiesCommand extends Command
{
    use WritesToTerminalOrLog;

    private const MAX_DAYS = 36500;

    private const MAX_CHUNK = 10000;

    protected $signature = 'textify:prune
        {--days= : Delete activities older than this many days (default: textify.activity_tracking.retention_days)}
        {--all : Delete activities of any age}
        {--failed : Only activities that were not sent successfully}
        {--successful : Only activities that were sent successfully}
        {--status=* : Only these statuses, such as sent, failed or sending}
        {--provider=* : Only these providers}
        {--chunk=1000 : Rows deleted per query, up to 10000}
        {--dry-run : Count the matching activities without deleting them}
        {--force : Skip the confirmation of --all}';

    protected $description = 'Delete old SMS activities from the textify_activities table';

    public function handle(): int
    {
        $days = $this->integerUpTo(self::MAX_DAYS, $this->hasDays() ? $this->option('days') : config('textify.activity_tracking.retention_days'));
        $chunk = $this->integerUpTo(self::MAX_CHUNK, $this->option('chunk'));
        $error = $this->optionError($days, $chunk);

        if ($error !== null) {
            $this->failure($error);

            return self::FAILURE;
        }

        $query = $this->matching($this->option('all') ? null : $days);
        $asksFirst = $this->option('all') && ! $this->option('force');
        $total = $this->option('dry-run') || $asksFirst || $this->inTerminal() ? $this->showMatches($query) : null;

        if ($total === 0) {
            $this->success('0 SMS activities match. Nothing to delete.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->success(number_format((int) $total).' SMS activities would be deleted.');

            return self::SUCCESS;
        }

        if ($asksFirst && ! $this->agrees('Delete '.number_format((int) $total).' SMS activities of any age?', 'Deleted activities cannot be restored.')) {
            $this->caution('Nothing was deleted.');

            return self::FAILURE;
        }

        $progress = $this->inTerminal() ? progress('Deleting SMS activities', (int) $total) : null;

        $this->success(number_format($this->delete($query, (int) $chunk, $progress)).' SMS activities deleted.');

        return self::SUCCESS;
    }

    /**
     * @param  Builder<TextifyActivity>  $query
     */
    private function showMatches(Builder $query): int
    {
        $groups = $query->clone()->toBase()
            ->selectRaw('provider, status, count(*) as total')
            ->groupBy('provider', 'status')
            ->orderByDesc('total')
            ->get();

        if ($groups->isNotEmpty()) {
            $this->rows(['Provider', 'Status', 'Activities'], $groups->map(fn (object $group): array => [(string) $group->provider, (string) $group->status, number_format((int) $group->total)])->all());
        }

        return (int) $groups->sum('total');
    }

    private function optionError(?int $days, ?int $chunk): ?string
    {
        return match (true) {
            $this->option('all') && $this->hasDays() => 'Use either --all or --days, not both.',
            $this->option('failed') && $this->option('successful') => 'Use either --failed or --successful, not both.',
            ! $this->option('all') && ! $this->hasDays() && config('textify.activity_tracking.retention_days') === null => 'Add retention_days to activity_tracking in config/textify.php, or pass --days.',
            ! $this->option('all') && $days === null => 'The number of days must be a whole number from 1 to '.self::MAX_DAYS.'. Use --all to delete every age.',
            $chunk === null => 'The chunk size must be a whole number from 1 to '.self::MAX_CHUNK.'.',
            ! Schema::connection((new TextifyActivity)->getConnectionName())->hasTable((new TextifyActivity)->getTable()) => 'The textify_activities table does not exist. Run textify:table and migrate first.',
            default => null,
        };
    }

    private function hasDays(): bool
    {
        return $this->input->hasParameterOption('--days', true);
    }

    private function integerUpTo(int $max, mixed $value): ?int
    {
        if (is_bool($value)) {
            return null;
        }

        $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);

        return $integer === false ? null : $integer;
    }

    /**
     * @return Builder<TextifyActivity>
     */
    private function matching(?int $days): Builder
    {
        return TextifyActivity::query()
            ->where('id', '<=', (int) TextifyActivity::query()->max('id'))
            ->when($days !== null, fn (Builder $query) => $query->where('created_at', '<', now()->subDays((int) $days)))
            ->when($this->option('failed'), fn (Builder $query) => $query->where('success', false))
            ->when($this->option('successful'), fn (Builder $query) => $query->where('success', true))
            ->when((array) $this->option('status'), fn (Builder $query, array $statuses) => $query->whereIn('status', $statuses))
            ->when((array) $this->option('provider'), fn (Builder $query, array $providers) => $query->whereIn('provider', $providers));
    }

    /**
     * @param  Builder<TextifyActivity>  $query
     * @param  Progress<int>|null  $progress
     */
    private function delete(Builder $query, int $chunk, ?Progress $progress): int
    {
        $afterId = 0;
        $deleted = 0;
        $progress?->start();

        do {
            $ids = $query->clone()->where('id', '>', $afterId)->orderBy('id')->limit($chunk)->pluck('id');
            $batch = $ids->isEmpty() ? 0 : $query->clone()->whereIn('id', $ids)->delete();
            $deleted += $batch;
            $progress?->advance($batch);
            $afterId = (int) $ids->last();
        } while ($ids->count() === $chunk);

        $progress?->finish();

        return $deleted;
    }
}
