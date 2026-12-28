<?php

declare(strict_types=1);

use DevWizard\Textify\TextifyServiceProvider;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->app->useDatabasePath(sys_get_temp_dir().'/textify-'.uniqid());
    File::ensureDirectoryExists(database_path('migrations'));
});

afterEach(fn () => File::deleteDirectory(database_path()));

function textifyMigrations(): array
{
    return array_map(basename(...), File::glob(database_path('migrations/*_create_textify*_table.php')));
}

function rebootTextify(): void
{
    app()->getProvider(TextifyServiceProvider::class)->boot();
}

it('writes the name vendor:publish uses', function () {
    $this->artisan('textify:table', ['--no-interaction' => true])->assertSuccessful();
    rebootTextify();
    $this->artisan('vendor:publish', ['--tag' => 'textify-migrations'])->assertSuccessful();

    expect(textifyMigrations())->toHaveCount(1)
        ->and(textifyMigrations()[0])->toEndWith('_create_textify_table.php');
});

it('adds nothing beside a migration with either name', function (string $name) {
    File::put(database_path("migrations/2020_01_01_000000_{$name}.php"), '');

    $this->artisan('textify:table', ['--no-interaction' => true])->assertSuccessful();
    rebootTextify();
    $this->artisan('vendor:publish', ['--tag' => 'textify-migrations'])->assertSuccessful();

    expect(textifyMigrations())->toBe(["2020_01_01_000000_{$name}.php"]);
})->with(['create_textify_table', 'create_textify_activities_table']);
