<?php

declare(strict_types=1);

use DevWizard\Textify\ActivityTrackers\DatabaseActivityTracker;
use DevWizard\Textify\ActivityTrackers\FileActivityTracker;
use DevWizard\Textify\ActivityTrackers\NullActivityTracker;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Factories\ActivityTrackerFactory;
use DevWizard\Textify\Factories\TextifyLoggerFactory;
use DevWizard\Textify\Loggers\DatabaseLogger;
use DevWizard\Textify\Loggers\FileLogger;
use DevWizard\Textify\Loggers\NullLogger;
use DevWizard\Textify\Models\TextifyActivity;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\TestHandler;

beforeEach(function () {
    (include __DIR__.'/../database/migrations/create_textify_table.php.stub')->up();
});

function trackedRow(string $messageId, array $attributes = []): TextifyActivity
{
    return TextifyActivity::create([
        'message_id' => $messageId,
        'provider' => 'revesms',
        'to' => '01712345678',
        'message' => 'Hello',
        'status' => 'sent',
        'success' => true,
        ...$attributes,
    ]);
}

it('updates a status and merges its metadata', function (string $class, array $metadata) {
    $row = trackedRow('one', ['metadata' => ['order' => 7, 'note' => 'old']]);
    $other = trackedRow('two', ['metadata' => ['order' => 8]]);

    (new $class)->updateStatus('one', 'delivered', $metadata);

    expect($row->refresh()->status)->toBe('delivered')
        ->and($row->metadata)->toEqual(['order' => 7, 'note' => 'old', ...$metadata])
        ->and($row->message)->toBe('Hello')
        ->and($other->refresh()->only('status', 'message', 'metadata'))->toBe(['status' => 'sent', 'message' => 'Hello', 'metadata' => ['order' => 8]]);
})->with([DatabaseActivityTracker::class, DatabaseLogger::class])->with([
    'quotes' => [['note' => 'it\'s "ok" \\ fine']],
    'injection' => [['note' => "x'), message = 'pwned', updated_at = ? where ? is not null -- "]],
    'none' => [[]],
]);

function trackingLog(string $channel = 'sms'): TestHandler
{
    config([
        "logging.channels.{$channel}" => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.default' => $channel,
    ]);

    return Log::channel($channel)->getLogger()->getHandlers()[0];
}

function trackingCalls(object $subject): void
{
    $message = new TextifyMessage('01712345678', 'OTP 994411');
    $verb = str_ends_with($subject::class, 'Logger') ? 'log' : 'track';

    $subject->{$verb.'Sending'}($message, 'revesms');
    $subject->{$verb.'Sent'}($message, TextifyResponse::success('gw-1'), 'revesms');
    $subject->{$verb.'Failed'}($message, TextifyResponse::failed('no'), 'revesms');
    $subject->updateStatus($message->getId(), 'delivered', ['note' => 'OTP 994411']);

    if ($subject instanceof DatabaseActivityTracker) {
        $subject->getActivities(['to' => '01712345678']);
        $subject->getStats();
    }
}

it('treats a null activity driver as the null tracker', function () {
    config(['textify.activity_tracking.enabled' => true, 'textify.activity_tracking.driver' => null]);

    expect(ActivityTrackerFactory::create(null))->toBeInstanceOf(NullActivityTracker::class)
        ->and(app('textify.manager')->getDriver('array')->send(new TextifyMessage('01712345678', 'Hi'))->isSuccessful())->toBeTrue();
});

it('treats a null logger driver as the null logger', function () {
    config(['textify.logging.driver' => null]);

    expect(TextifyLoggerFactory::create(null))->toBeInstanceOf(NullLogger::class)
        ->and(TextifyLoggerFactory::createFromConfig())->toBeInstanceOf(NullLogger::class);
});

it('keeps a file record whose metadata is not valid UTF-8', function () {
    $file = storage_path('logs/textify-activities.log');
    @unlink($file);

    (new FileActivityTracker)->trackSending(new TextifyMessage('01712345678', 'Hi', metadata: ['name' => "bad \xB1 byte"]), 'revesms');

    expect(json_decode(trim(file_get_contents($file)), true))->toMatchArray(['provider' => 'revesms', 'status' => 'sending']);
});

it('keeps the message and number out of the log when the database fails', function (string $class) {
    $log = trackingLog();
    Schema::drop('textify_activities');

    trackingCalls(new $class);

    $records = json_encode(array_map(fn ($record) => [$record->message, $record->context], $log->getRecords()));

    expect($records)->toContain('SQLSTATE HY000', 'QueryException', 'textify_')
        ->not->toContain('994411', '01712345678', 'insert into', 'select ');
})->with([DatabaseActivityTracker::class, DatabaseLogger::class]);

it('logs to the package channel', function (string $class) {
    $default = trackingLog('app');
    config(['logging.channels.sms' => ['driver' => 'monolog', 'handler' => TestHandler::class], 'textify.logging.log_channel' => 'sms']);
    Schema::drop('textify_activities');

    trackingCalls(new $class);

    expect($default->getRecords())->toBe([])
        ->and(Log::channel('sms')->getLogger()->getHandlers()[0]->getRecords())->not->toBeEmpty();
})->with([DatabaseActivityTracker::class, DatabaseLogger::class, FileLogger::class]);

it('logs a file it cannot write to the package channel', function () {
    $default = trackingLog('app');
    config(['logging.channels.sms' => ['driver' => 'monolog', 'handler' => TestHandler::class], 'textify.logging.log_channel' => 'sms']);
    $tracker = new FileActivityTracker;
    (new ReflectionProperty($tracker, 'logFile'))->setValue($tracker, __DIR__.'/no-such-directory/a.log');

    $tracker->trackSending(new TextifyMessage('01712345678', 'Hi'), 'revesms');

    expect($default->getRecords())->toBe([])
        ->and(Log::channel('sms')->getLogger()->getHandlers()[0]->getRecords())->toHaveCount(1);
});

it('stores the gateway message id beside the existing metadata', function () {
    $message = new TextifyMessage('01712345678', 'Hi', metadata: ['order' => 7]);
    $tracker = new DatabaseActivityTracker;

    $tracker->trackSending($message, 'revesms');
    $tracker->trackSent($message, TextifyResponse::success('gw-1'), 'revesms');

    expect(TextifyActivity::sole()->metadata)->toMatchArray(['order' => 7, 'provider_message_id' => 'gw-1']);
});

it('uses a savepoint only inside a transaction', function (string $class) {
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun) {
        $begun++;
    });

    trackingCalls(new $class);

    expect($begun)->toBe(0);

    DB::transaction(fn () => trackingCalls(new $class));

    expect($begun)->toBe(5)->and(TextifyActivity::count())->toBe(2);
})->with([DatabaseActivityTracker::class, DatabaseLogger::class]);

it('never lets a tracker write throw', function (string $class) {
    TextifyActivity::saving(fn () => throw new Error('boom'));
    TextifyActivity::creating(fn () => throw new Error('boom'));

    DB::transaction(fn () => trackingCalls(new $class));

    expect(TextifyActivity::count())->toBeLessThanOrEqual(1);
})->with([DatabaseActivityTracker::class, DatabaseLogger::class]);

it('does not count an SMS still being sent as failed', function () {
    trackedRow('sent');
    trackedRow('failed', ['status' => 'failed', 'success' => false]);
    trackedRow('flying', ['status' => 'sending', 'success' => false]);

    expect((new DatabaseActivityTracker)->getStats())->toMatchArray(['total' => 3, 'successful' => 1, 'failed' => 1]);
});

it('formats a stored cost', function (?float $cost, string $expected) {
    $row = trackedRow('one', ['cost' => $cost]);

    expect($row->refresh()->getCostFormatted())->toBe($expected);
})->with([[0.25, '$0.2500'], [null, 'N/A']]);

it('updates a status when the stored metadata is not an array', function () {
    trackedRow('one');
    DB::table('textify_activities')->update(['metadata' => '"legacy"']);

    (new DatabaseActivityTracker)->updateStatus('one', 'delivered', ['order' => 7]);

    expect(TextifyActivity::sole()->only('status', 'metadata'))->toBe(['status' => 'delivered', 'metadata' => ['order' => 7]]);
});
