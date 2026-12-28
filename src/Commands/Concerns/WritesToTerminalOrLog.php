<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands\Concerns;

use Symfony\Component\Console\Formatter\OutputFormatter;

use function Laravel\Prompts\confirm;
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
        $passes = $this->inTerminal() ? 2 : 1;
        $rows = array_map(fn (array $row): array => array_map(fn (string $cell): string => $this->escape($cell, $passes), $row), $rows);

        $this->inTerminal() ? table($headers, $rows) : $this->table($headers, $rows);
    }

    protected function canPrompt(): bool
    {
        return $this->inTerminal() && $this->input->isInteractive() && stream_isatty(STDIN);
    }

    protected function agrees(string $question, string $hint): bool
    {
        return $this->canPrompt() ? confirm($question, default: false, hint: $hint) : $this->confirm($question);
    }

    /**
     * Prompts formats table cells twice, so one pass of escaping still leaves live style tags.
     */
    private function escape(string $text, int $passes): string
    {
        return $passes === 0 ? $text : $this->escape(OutputFormatter::escape($text), $passes - 1);
    }
}
