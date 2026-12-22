<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands\Concerns;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\table;
use function Laravel\Prompts\warning;

/**
 * Laravel Prompts always writes colour codes, so scheduler logs and piped output get plain text instead.
 */
trait WritesToTerminalOrLog
{
    protected function inTerminal(): bool
    {
        return $this->output->isDecorated();
    }

    protected function success(string $message): void
    {
        $this->inTerminal() ? info($message) : $this->components->info($message);
    }

    protected function caution(string $message): void
    {
        $this->inTerminal() ? warning($message) : $this->components->warn($message);
    }

    protected function failure(string $message): void
    {
        $this->inTerminal() ? error($message) : $this->components->error($message);
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, list<string>>  $rows
     */
    protected function rows(array $headers, array $rows): void
    {
        $this->inTerminal() ? table($headers, $rows) : $this->table($headers, $rows);
    }
}
