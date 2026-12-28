<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Console\Command;

use function Laravel\Prompts\select;
use function Laravel\Prompts\spin;
use function Laravel\Prompts\text;

class TextifyCommand extends Command
{
    use WritesToTerminalOrLog;

    protected $signature = 'textify:test
        {--driver= : The provider to send with (default: textify.default)}
        {--to= : The phone number to send to}
        {--message=Test SMS from Laravel Textify : The text to send}';

    protected $description = 'Test SMS sending with Laravel Textify';

    public function handle(): int
    {
        $driver = $this->option('driver');
        $to = $this->option('to');

        if (! $to) {
            $to = $this->askForNumber();

            if (blank($to)) {
                $this->failure('Phone number is required. Pass it with --to.');

                return self::FAILURE;
            }

            $driver = $driver ?: $this->askForDriver();
        }

        try {
            $response = $this->withSpinner('Sending SMS...', fn (): TextifyResponse => $driver
                ? Textify::via($driver)->fallback([])->send($to, $this->option('message'))
                : Textify::send($to, $this->option('message')));
        } catch (\Exception $exception) {
            $this->failure('An error occurred: '.SafeLog::redact($exception->getMessage()));

            return self::FAILURE;
        }

        $this->showResult($response, (string) $to);

        return $response->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }

    private function askForNumber(): ?string
    {
        $question = 'Which phone number should get the test SMS?';

        return $this->canPrompt() ? text($question, placeholder: '01712345678', required: 'Phone number is required.') : $this->ask($question);
    }

    private function askForDriver(): string
    {
        $question = 'Which provider should send it?';
        $drivers = array_keys(config('textify.providers'));
        $default = collect(app('textify.manager')->routingConfig()->active)->first(fn (string $name): bool => in_array($name, $drivers, true));

        return (string) ($this->canPrompt() ? select($question, $drivers, default: $default, scroll: 10) : $this->choice($question, $drivers, $default));
    }

    /**
     * @param  \Closure(): TextifyResponse  $send
     */
    private function withSpinner(string $message, \Closure $send): TextifyResponse
    {
        return $this->inTerminal() ? spin($send, $message) : $send();
    }

    private function showResult(TextifyResponse $response, string $to): void
    {
        $response->isSuccessful() ? $this->success('SMS sent successfully.') : $this->failure('SMS sending failed.');

        $this->rows(['Detail', 'Value'], collect([
            'Provider' => $response->getProvider(),
            'To' => $to,
            'Message ID' => $response->getMessageId(),
            'Status' => $response->getStatus(),
            'Cost' => $response->getCost(),
            'Error' => $response->getErrorMessage(),
            'Error code' => $response->getErrorCode(),
        ])->filter(fn (mixed $value): bool => filled($value))->map(fn (mixed $value, string $detail): array => [$detail, (string) $value])->values()->all());
    }
}
