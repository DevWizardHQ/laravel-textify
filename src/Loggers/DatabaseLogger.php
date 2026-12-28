<?php

declare(strict_types=1);

namespace DevWizard\Textify\Loggers;

use DevWizard\Textify\Contracts\TextifyLoggerInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Models\TextifyActivity;
use DevWizard\Textify\Support\SafeLog;

class DatabaseLogger implements TextifyLoggerInterface
{
    public function logSending(TextifyMessage $message, string $provider): void
    {
        try {
            TextifyActivity::inSavepoint(fn () => TextifyActivity::create([
                'message_id' => $message->getId(),
                'provider' => $provider,
                'to' => $message->getTo(),
                'from' => $message->getFrom(),
                'message' => $message->getMessage(),
                'status' => 'sending',
                'success' => false,
                'metadata' => $message->getMetadata(),
                'sent_at' => null,
            ]));
        } catch (\Throwable $e) {
            SafeLog::write('error', 'Failed to log SMS to database', ['message_id' => $message->getId(), 'provider' => $provider, 'exception' => $e::class, 'error' => SafeLog::cause($e)]);
        }
    }

    public function logSent(TextifyMessage $message, TextifyResponse $response, string $provider): void
    {
        try {
            TextifyActivity::inSavepoint(fn () => $this->updateOrCreateLog($message, $response, $provider, 'sent', true));
        } catch (\Throwable $e) {
            SafeLog::write('error', 'Failed to log successful SMS to database', ['message_id' => $message->getId(), 'provider' => $provider, 'exception' => $e::class, 'error' => SafeLog::cause($e)]);
        }
    }

    public function logFailed(TextifyMessage $message, TextifyResponse $response, string $provider): void
    {
        try {
            TextifyActivity::inSavepoint(fn () => $this->updateOrCreateLog($message, $response, $provider, 'failed', false));
        } catch (\Throwable $e) {
            SafeLog::write('error', 'Failed to log failed SMS to database', ['message_id' => $message->getId(), 'provider' => $provider, 'exception' => $e::class, 'error' => SafeLog::cause($e)]);
        }
    }

    public function updateStatus(string $messageId, string $status, array $metadata = []): void
    {
        try {
            TextifyActivity::inSavepoint(fn () => TextifyActivity::mergeStatus($messageId, $status, $metadata));
        } catch (\Throwable $e) {
            SafeLog::write('error', 'Failed to update SMS status in database', ['message_id' => $messageId, 'status' => $status, 'exception' => $e::class, 'error' => SafeLog::cause($e)]);
        }
    }

    private function updateOrCreateLog(
        TextifyMessage $message,
        TextifyResponse $response,
        string $provider,
        string $status,
        bool $success
    ): void {
        $data = [
            'provider' => $provider,
            'to' => $message->getTo(),
            'from' => $message->getFrom(),
            'message' => $message->getMessage(),
            'status' => $status,
            'success' => $success,
            'error_code' => $response->getErrorCode(),
            'error_message' => $response->getErrorMessage(),
            'cost' => $response->getCost(),
            'metadata' => [...$message->getMetadata(), ...$response->getMetadata()],
            'sent_at' => $success ? now() : null,
        ];

        $updated = TextifyActivity::where('message_id', $message->getId())
            ->update($data);

        if (! $updated) {
            $data['message_id'] = $message->getId();
            TextifyActivity::create($data);
        }
    }
}
