<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

use function Laravel\Prompts\note;

class PublishTableCommand extends Command
{
    use WritesToTerminalOrLog;

    protected $signature = 'textify:table';

    protected $description = 'Publish the Textify SMS logs database migration';

    /** @return list<string> */
    public static function existingMigrations(): array
    {
        return [
            ...File::glob(database_path('migrations/*_create_textify_table.php')),
            ...File::glob(database_path('migrations/*_create_textify_activities_table.php')),
        ];
    }

    public function handle(): int
    {
        $stubPath = __DIR__.'/../../database/migrations/create_textify_table.php.stub';

        if (! File::exists($stubPath)) {
            $this->failure('Migration stub not found.');

            return self::FAILURE;
        }

        $existing = self::existingMigrations();

        if ($existing !== []) {
            $this->caution('Migration already exists: '.basename($existing[0]));

            return self::SUCCESS;
        }

        $filename = date('Y_m_d_His').'_create_textify_table.php';
        File::copy($stubPath, database_path("migrations/{$filename}"));

        $this->success("Migration published: {$filename}");
        $steps = "Next steps:\n  1. Run php artisan migrate\n  2. Set TEXTIFY_ACTIVITY_TRACKING_ENABLED=true in .env";
        $this->inTerminal() ? note($steps) : $this->line($steps);

        return self::SUCCESS;
    }
}
