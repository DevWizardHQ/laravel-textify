<?php

declare(strict_types=1);

namespace DevWizard\Textify\Support;

use Illuminate\Support\Facades\Log;

final class SafeLog
{
    public static function write(string $level, string $message, array $context = []): void
    {
        try {
            $channel = config('textify.logging.log_channel');

            if (is_string($channel) && $channel !== '') {
                Log::channel($channel)->log($level, $message, $context);
            } else {
                Log::log($level, $message, $context);
            }
        } catch (\Throwable) {
        }
    }

    public static function cause(\Throwable $exception): string
    {
        return $exception instanceof \PDOException
            ? 'SQLSTATE '.$exception->getCode()
            : self::redact($exception->getMessage());
    }

    public static function redact(string $message, ?string $smsText = null): string
    {
        if ($smsText !== null && mb_strlen($smsText) >= 6) {
            $message = str_replace($smsText, '[message]', $message);
        }

        return preg_replace('~(https?://[^\s`"\'<>?#]*)[?#][^\s`]*~i', '$1', $message) ?? '';
    }
}
