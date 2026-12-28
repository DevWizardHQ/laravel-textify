<?php

use DevWizard\Textify\Models\TextifyActivity;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    (include __DIR__.'/../database/migrations/create_textify_table.php.stub')->up();
});

function activity(int $days, array $attributes = []): TextifyActivity
{
    $activity = TextifyActivity::create([
        'provider' => 'revesms',
        'to' => '01712345678',
        'message' => 'Hello',
        'status' => 'sent',
        'success' => true,
        ...$attributes,
    ]);
    $activity->forceFill(['created_at' => now()->subDays($days)])->save();

    return $activity;
}

it('deletes activities older than the configured retention', function () {
    config()->set('textify.activity_tracking.retention_days', 45);
    activity(46);
    $recent = activity(44);

    $this->artisan('textify:prune')->assertSuccessful();

    expect(TextifyActivity::pluck('id')->all())->toBe([$recent->id]);
});

it('deletes nothing when a published config has no retention key', function () {
    config()->set('textify.activity_tracking', ['enabled' => true, 'driver' => 'database']);
    activity(1000);

    $this->artisan('textify:prune')->expectsOutputToContain('retention_days')->assertFailed();
    expect(TextifyActivity::count())->toBe(1);

    $this->artisan('textify:prune', ['--days' => 90])->assertSuccessful();
    expect(TextifyActivity::count())->toBe(0);
});

it('lets --days override the config', function () {
    activity(11);
    activity(9);

    $this->artisan('textify:prune', ['--days' => 10])->assertSuccessful();

    expect(TextifyActivity::count())->toBe(1);
});

it('limits the prune with filters', function (array $options, array $deleted) {
    activity(100, ['message_id' => 'sent-reve']);
    activity(100, ['message_id' => 'failed-reve', 'status' => 'failed', 'success' => false]);
    activity(100, ['message_id' => 'sent-twilio', 'provider' => 'twilio']);
    activity(100, ['message_id' => 'failed-twilio', 'provider' => 'twilio', 'status' => 'failed', 'success' => false]);
    activity(100, ['message_id' => 'stuck-reve', 'status' => 'sending', 'success' => false]);
    activity(1, ['message_id' => 'recent-sent']);
    activity(1, ['message_id' => 'recent-failed', 'provider' => 'twilio', 'status' => 'failed', 'success' => false]);
    $before = TextifyActivity::orderBy('id')->pluck('message_id');

    $this->artisan('textify:prune', $options)->assertSuccessful();

    expect($before->diff(TextifyActivity::pluck('message_id'))->values()->all())->toBe($deleted);
})->with([
    'failed' => [['--failed' => true], ['failed-reve', 'failed-twilio', 'stuck-reve']],
    'successful' => [['--successful' => true], ['sent-reve', 'sent-twilio']],
    'provider' => [['--provider' => ['twilio']], ['sent-twilio', 'failed-twilio']],
    'status' => [['--status' => ['sending', 'failed']], ['failed-reve', 'failed-twilio', 'stuck-reve']],
    'one status as text' => [['--status' => 'sending'], ['stuck-reve']],
    'combined' => [['--failed' => true, '--provider' => ['twilio']], ['failed-twilio']],
]);

it('only counts on a dry run', function () {
    activity(100);

    $this->artisan('textify:prune', ['--dry-run' => true])->expectsOutputToContain('1 SMS activities would be deleted')->assertSuccessful();

    expect(TextifyActivity::count())->toBe(1);
});

it('deletes every age with --all after a confirmation', function () {
    activity(0);
    activity(100);

    $this->artisan('textify:prune', ['--all' => true])->expectsConfirmation('Delete 2 SMS activities of any age?', 'no')->assertFailed();
    expect(TextifyActivity::count())->toBe(2);

    $this->artisan('textify:prune', ['--all' => true])->expectsConfirmation('Delete 2 SMS activities of any age?', 'yes')->assertSuccessful();
    expect(TextifyActivity::count())->toBe(0);
});

it('skips the confirmation with --force', function () {
    activity(0);

    $this->artisan('textify:prune', ['--all' => true, '--force' => true])->assertSuccessful();

    expect(TextifyActivity::count())->toBe(0);
});

it('does not run --all without an answer or --force', function () {
    $this->withoutMockingConsoleOutput();
    activity(0);

    expect(Artisan::call('textify:prune', ['--all' => true, '--no-interaction' => true]))->toBe(1)
        ->and(TextifyActivity::count())->toBe(1);
});

it('works through more rows than one chunk', function () {
    foreach (range(1, 5) as $ignored) {
        activity(100);
    }

    $this->artisan('textify:prune', ['--chunk' => 2])->expectsOutputToContain('5 SMS activities deleted')->assertSuccessful();

    expect(TextifyActivity::count())->toBe(0);
});

it('deletes nothing when an option is invalid', function (array $options) {
    activity(100);

    $this->artisan('textify:prune', $options)->assertFailed();

    expect(TextifyActivity::count())->toBe(1);
})->with([
    'huge days' => [['--days' => '9999999999999999']],
    'huge chunk' => [['--chunk' => '10001']],
    'empty days with all' => [['--days' => null, '--all' => true, '--force' => true]],
    'empty days' => [['--days' => null]],
    'zero days' => [['--days' => '0']],
    'negative days' => [['--days' => '-5']],
    'text days' => [['--days' => 'abc']],
    'zero chunk' => [['--chunk' => '0']],
    'days with all' => [['--days' => '5', '--all' => true, '--force' => true]],
    'failed with successful' => [['--failed' => true, '--successful' => true]],
]);

it('rejects an invalid configured retention', function (mixed $days) {
    config()->set('textify.activity_tracking.retention_days', $days);
    activity(100);

    $this->artisan('textify:prune')->assertFailed();

    expect(TextifyActivity::count())->toBe(1);
})->with([0, '', 'abc']);

it('fails clearly when the table is missing', function () {
    Schema::drop('textify_activities');

    $this->artisan('textify:prune')->expectsOutputToContain('textify_activities')->assertFailed();
});

it('keeps a row that stops matching the filters before the delete', function () {
    $stuck = activity(100, ['status' => 'sending', 'success' => false]);
    $changed = false;
    DB::listen(function ($query) use ($stuck, &$changed) {
        if (! $changed && preg_match('/^select [`"]id[`"]/', $query->sql) === 1) {
            $changed = true;
            DB::table('textify_activities')->where('id', $stuck->id)->update(['status' => 'sent', 'success' => true]);
        }
    });

    $this->artisan('textify:prune', ['--failed' => true])->assertSuccessful();

    expect($changed)->toBeTrue()->and(TextifyActivity::count())->toBe(1);
});

it('rejects a boolean retention', function () {
    config()->set('textify.activity_tracking.retention_days', true);
    activity(3);

    $this->artisan('textify:prune')->assertFailed();

    expect(TextifyActivity::count())->toBe(1);
});
