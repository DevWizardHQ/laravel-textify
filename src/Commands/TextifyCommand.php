<?php

declare(strict_types=1);

namespace DevWizard\Textify\Commands;

use DevWizard\Textify\Commands\Concerns\WritesToTerminalOrLog;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use Illuminate\Console\Command;
use Laravel\Prompts\Exceptions\NonInteractiveValidationException;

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
            try {
                $to = text('Which phone number should get the test SMS?', placeholder: '01712345678', required: 'Phone number is required.');
            } catch (NonInteractiveValidationException) {
                $this->failure('Phone number is required. Pass it with --to.');

                return self::FAILURE;
            }

            $driver = $driver ?: $this->askForDriver();
        }

        try {
            $response = $this->withSpinner('Sending SMS...', fn (): TextifyResponse => $driver
                ? Textify::via($driver)->send($to, $this->option('message'))
                : Textify::send($to, $this->option('message')));
        } catch (\Exception $exception) {
            $this->failure('An error occurred: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->showResult($response, (string) $to, (string) ($driver ?: config('textify.default')));

        return self::SUCCESS;
    }

    private function askForDriver(): string
    {
        return (string) select('Which provider should send it?', array_keys(config('textify.providers')), default: config('textify.default'), scroll: 10);
    }

    /**
     * @param  \Closure(): TextifyResponse  $send
     */
    private function withSpinner(string $message, \Closure $send): TextifyResponse
    {
        return $this->inTerminal() ? spin($send, $message) : $send();
    }

    private function showResult(TextifyResponse $response, string $to, string $driver): void
    {
        $response->isSuccessful() ? $this->success('SMS sent successfully.') : $this->failure('SMS sending failed.');

        $this->rows(['Detail', 'Value'], collect([
            'Provider' => $driver,
            'To' => $to,
            'Message ID' => $response->getMessageId(),
            'Status' => $response->getStatus(),
            'Cost' => $response->getCost(),
            'Error' => $response->getErrorMessage(),
            'Error code' => $response->getErrorCode(),
        ])->filter(fn (mixed $value): bool => filled($value))->map(fn (mixed $value, string $detail): array => [$detail, (string) $value])->values()->all());
    }
}
