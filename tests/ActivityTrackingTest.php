<?php

declare(strict_types=1);

use DevWizard\Textify\ActivityTrackers\DatabaseActivityTracker;
use DevWizard\Textify\Loggers\DatabaseLogger;
use DevWizard\Textify\Models\TextifyActivity;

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
