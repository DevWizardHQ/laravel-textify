<?php

use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Models\TextifyActivity;
use DevWizard\Textify\Providers\ArrayProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Symfony\Component\Console\Output\BufferedOutput;

function smsActivity(array $attributes = []): void
{
    TextifyActivity::create(['provider' => 'revesms', 'to' => '01712345678', 'message' => 'Hello', 'status' => 'sent', 'success' => true, ...$attributes]);
}

describe('textify:prune', function () {
    beforeEach(fn () => (include __DIR__.'/../database/migrations/create_textify_table.php.stub')->up());

    it('shows what matches by provider and status', function (array $options) {
        smsActivity();
        smsActivity();
        smsActivity(['provider' => 'twilio', 'status' => 'failed', 'success' => false]);

        $command = $this->artisan('textify:prune', ['--all' => true, ...$options])
            ->expectsTable(['Provider', 'Status', 'Activities'], [['revesms', 'sent', '2'], ['twilio', 'failed', '1']]);

        $options === [] ? $command->expectsConfirmation('Delete 3 SMS activities of any age?', 'no')->assertFailed() : $command->assertSuccessful();
        expect(TextifyActivity::count())->toBe(3);
    })->with(['before asking' => [[]], 'in a dry run' => [['--dry-run' => true]]]);

    it('does not ask when nothing matches', function () {
        $this->artisan('textify:prune', ['--all' => true])->expectsOutputToContain('Nothing to delete')->assertSuccessful();
    });

    it('counts only what the filters match', function () {
        smsActivity();
        smsActivity(['provider' => 'twilio', 'status' => 'failed', 'success' => false]);

        $this->artisan('textify:prune', ['--all' => true, '--failed' => true])
            ->expectsTable(['Provider', 'Status', 'Activities'], [['twilio', 'failed', '1']])
            ->expectsConfirmation('Delete 1 SMS activities of any age?', 'yes')
            ->assertSuccessful();

        expect(TextifyActivity::pluck('provider')->all())->toBe(['revesms']);
    });

    it('prints names that look like style tags', function (bool $terminal) {
        $this->withoutMockingConsoleOutput();
        smsActivity(['provider' => '</info>odd']);
        $output = new BufferedOutput(decorated: $terminal);

        $exitCode = Artisan::call('textify:prune', ['--all' => true, '--dry-run' => true], $output);

        expect($exitCode)->toBe(0)->and($output->fetch())->toContain('</info>odd');
    })->with(['terminal' => true, 'log file' => false]);

    it('prints one line in the scheduler', function () {
        $this->withoutMockingConsoleOutput();
        smsActivity();
        $output = new BufferedOutput;

        Artisan::call('textify:prune', ['--all' => true, '--force' => true], $output);

        expect($output->fetch())->toContain('1 SMS activities deleted')->not->toContain('Provider');
    });

    it('draws a progress bar in a terminal only', function (bool $terminal) {
        $this->withoutMockingConsoleOutput();
        smsActivity();
        $output = new BufferedOutput(decorated: $terminal);

        Artisan::call('textify:prune', ['--all' => true, '--force' => true], $output);

        $text = $output->fetch();
        expect(str_contains($text, 'Deleting SMS activities'))->toBe($terminal)
            ->and(str_contains($text, "\e["))->toBe($terminal)
            ->and($text)->toContain('1 SMS activities deleted')
            ->and(TextifyActivity::count())->toBe(0);
    })->with(['terminal' => true, 'scheduler or log file' => false]);
});

describe('textify:test', function () {
    beforeEach(function () {
        config()->set('textify.default', 'array');
        ArrayProvider::clearMessages();
    });

    it('asks for the number and the provider', function () {
        $this->artisan('textify:test')
            ->expectsQuestion('Which phone number should get the test SMS?', '01712345678')
            ->expectsQuestion('Which provider should send it?', 'array')
            ->expectsOutputToContain('SMS sent successfully')
            ->assertSuccessful();

        expect(ArrayProvider::getMessages())->toHaveCount(1);
    });

    it('asks nothing when the number is given', function () {
        $this->artisan('textify:test', ['--to' => '01712345678', '--driver' => 'array', '--message' => 'Hi'])
            ->expectsOutputToContain('SMS sent successfully')
            ->assertSuccessful();

        expect(collect(ArrayProvider::getMessages())->first()['message'] ?? null)->toBe('Hi');
    });

    it('needs a number when it cannot ask', function () {
        $this->withoutMockingConsoleOutput();
        $output = new BufferedOutput;

        expect(Artisan::call('textify:test', ['--no-interaction' => true], $output))->toBe(1)
            ->and($output->fetch())->toContain('--to')
            ->and(ArrayProvider::getMessages())->toBe([]);
    });

    it('shows the error of an SMS that was not sent', function (bool $terminal) {
        $this->withoutMockingConsoleOutput();
        Textify::shouldReceive('send')->andReturn(TextifyResponse::failed('Bad </info> sender', 'E1'));
        $output = new BufferedOutput(decorated: $terminal);

        Artisan::call('textify:test', ['--to' => '01712345678'], $output);

        expect($output->fetch())->toContain('SMS sending failed', 'Bad </info> sender', 'E1')->not->toContain('successfully');
    })->with(['terminal' => true, 'log file' => false]);

    it('explains a provider that does not work', function () {
        $this->artisan('textify:test', ['--to' => '01712345678', '--driver' => 'missing'])
            ->expectsOutputToContain('An error occurred')
            ->assertFailed();
    });
});

describe('textify:table', function () {
    beforeEach(function () {
        $this->app->useDatabasePath(sys_get_temp_dir().'/textify-'.uniqid());
        File::ensureDirectoryExists(database_path('migrations'));
    });

    afterEach(fn () => File::deleteDirectory(database_path()));

    it('publishes the migration and asks before adding a second one', function () {
        $this->artisan('textify:table')->expectsOutputToContain('TEXTIFY_ACTIVITY_TRACKING_ENABLED=true')->assertSuccessful();
        $this->artisan('textify:table')->expectsConfirmation('Do you want to create a new migration anyway?', 'no')->assertSuccessful();

        expect(File::glob(database_path('migrations/*_create_textify_activities_table.php')))->toHaveCount(1);
    });

    it('does not add a second migration when it cannot ask', function () {
        $this->withoutMockingConsoleOutput();
        File::put(database_path('migrations/2020_01_01_000000_create_textify_activities_table.php'), '');

        Artisan::call('textify:table', ['--no-interaction' => true], new BufferedOutput);

        expect(File::glob(database_path('migrations/*_create_textify_activities_table.php')))->toHaveCount(1);
    });
});
