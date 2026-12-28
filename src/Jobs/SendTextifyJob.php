<?php

declare(strict_types=1);

namespace DevWizard\Textify\Jobs;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Routing\ProviderRouter;
use DevWizard\Textify\Support\Flag;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendTextifyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $timeout;

    /** @var int|array<int, int> */
    public int|array $backoff;

    /** @var string|array<string, string>|null */
    public string|array|null $sender = null;

    /** @var list<string>|null */
    public ?array $fallbacks = null;

    public bool $balanced = false;

    public function __construct(
        public readonly TextifyMessage $message,
        public readonly string $provider = 'default'
    ) {
        $config = config('textify.queue', []);

        $this->tries = max(1, (int) ($config['tries'] ?? 3));
        $this->timeout = (int) ($config['timeout'] ?? 60);
        $this->backoff = $this->parseBackoff($config['backoff'] ?? '10,30,60');

        $this->onConnection($config['connection'] ?? null);
        $this->onQueue($config['name'] ?? null);

        if (($config['delay'] ?? 0) > 0) {
            $this->delay((int) $config['delay']);
        }
    }

    public function handle(): void
    {
        $textify = Textify::getFacadeRoot();

        if (! $this->balanced && $this->provider !== 'default') {
            $textify = $textify->via($this->provider);
        }

        if ($this->fallbacks !== null) {
            $textify = $textify->fallback($this->fallbacks);
        }

        try {
            $response = $textify->send(
                [['to' => $this->message->to, 'message' => $this->message->message, 'metadata' => $this->message->metadata]],
                null,
                $this->sender ?? $this->message->from
            );
        } catch (\Throwable $exception) {
            $failure = ProviderRouter::failureFor($exception) ?? throw $exception;

            if ($this->isRetryable($failure)) {
                throw $exception;
            }

            $this->fail($exception);

            return;
        }

        $response = is_array($response) ? $response[0] : $response;

        if (! $response instanceof TextifyResponse || ! $response->isFailed()) {
            return;
        }

        $exception = new TextifyException(
            "SMS to {$this->message->to} failed ({$response->getErrorCode()}): {$response->getErrorMessage()}",
            0,
            null,
            $response->getProvider() ?? $this->provider
        );

        if ($this->isRetryable($response)) {
            throw $exception;
        }

        $this->fail($exception);
    }

    private function isRetryable(TextifyResponse $response): bool
    {
        $final = FailureReason::fromResponse($response)?->value;
        $reasons = [$final, ...array_column($response->getAttempts(), 'failure_reason')];

        if (array_intersect($reasons, [TextifyResponse::ERROR_TIMEOUT, 'UNCONFIRMED']) !== []) {
            return $this->shouldRetry(TextifyResponse::ERROR_TIMEOUT);
        }

        if ($this->shouldRetry($response->getErrorCode())) {
            return true;
        }

        if ($final === null) {
            return false;
        }

        foreach ($response->getAttempts() as $attempt) {
            if ($this->shouldRetry($attempt['error_code'])) {
                return true;
            }
        }

        return false;
    }

    protected function shouldRetry(?string $errorCode): bool
    {
        $retry = config('textify.queue.retry', []);

        return match ($errorCode) {
            TextifyResponse::ERROR_CONNECTION_FAILED => (bool) ($retry['connection_errors'] ?? true),
            TextifyResponse::ERROR_SERVER_ERROR => (bool) ($retry['server_errors'] ?? true),
            TextifyResponse::ERROR_TIMEOUT => (bool) ($retry['timeouts'] ?? false),
            TextifyResponse::ERROR_INVALID_PHONE_NUMBER, TextifyResponse::ERROR_INVALID_MESSAGE_CONTENT => false,
            default => (bool) ($retry['provider_errors'] ?? false),
        };
    }

    /**
     * @return int|array<int, int>
     */
    protected function parseBackoff(int|string|array $backoff): int|array
    {
        $delays = is_array($backoff) ? $backoff : explode(',', (string) $backoff);
        $delays = array_values(array_map('intval', array_filter(array_map(fn (mixed $delay) => trim((string) $delay), $delays), fn (string $delay) => $delay !== '')));

        return count($delays) === 1 ? $delays[0] : $delays;
    }

    public function failed(\Throwable $exception): void
    {
        $provider = $this->provider;

        if ($this->balanced || str_contains($provider, ',')) {
            $thrower = ProviderRouter::failureFor($exception)?->getProvider()
                ?? ($exception instanceof TextifyException ? $exception->getProvider() : null);
            $provider = $thrower ?: $provider;
        }

        SafeLog::write('error', 'Textify Job Failed', [
            'message_id' => $this->message->getId(),
            'to' => $this->message->to,
            'provider' => $provider,
            'error' => SafeLog::redact($exception->getMessage()),
            'trace' => $exception->getTraceAsString(),
        ]);

        if (Flag::on('textify.events.enabled')) {
            event(new TextifyJobFailed($this->message, $provider, $exception));
        }
    }
}
