<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

use DevWizard\Textify\DTOs\TextifyResponse;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TransferException;

enum FailureReason: string
{
    case ConnectionFailed = 'CONNECTION_FAILED';
    case NetworkError = 'NETWORK_ERROR';
    case RateLimitExceeded = 'RATE_LIMIT_EXCEEDED';
    case ServerError = 'SERVER_ERROR';
    case InsufficientBalance = 'INSUFFICIENT_BALANCE';
    case AuthenticationFailed = 'AUTHENTICATION_FAILED';
    case SenderRejected = 'SENDER_REJECTED';
    case ProviderError = 'PROVIDER_ERROR';
    case ProviderUnavailable = 'PROVIDER_UNAVAILABLE';
    case Timeout = 'TIMEOUT';
    case Unconfirmed = 'UNCONFIRMED';
    case InvalidPhoneNumber = 'INVALID_PHONE_NUMBER';
    case InvalidMessageContent = 'INVALID_MESSAGE_CONTENT';

    public static function fromThrowable(\Throwable $exception): self
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ServerException) {
                return $current->getResponse()->getStatusCode() === 504 ? self::Timeout : self::ServerError;
            }

            if ($current instanceof BadResponseException) {
                return match ($current->getResponse()->getStatusCode()) {
                    401, 403 => self::AuthenticationFailed,
                    429 => self::RateLimitExceeded,
                    default => self::ProviderError,
                };
            }

            if ($current instanceof ConnectException) {
                return self::isTransferTimeout($current->getMessage()) ? self::Timeout : self::ConnectionFailed;
            }

            if ($current instanceof TransferException) {
                return self::isRejectedCertificate($current) ? self::ConnectionFailed : self::Timeout;
            }
        }

        return self::Unconfirmed;
    }

    public static function fromResponse(TextifyResponse $response): ?self
    {
        return self::tryFrom($response->getFailureReason() ?? $response->getErrorCode() ?? '');
    }

    public function errorCode(): string
    {
        return match ($this) {
            self::AuthenticationFailed,
            self::RateLimitExceeded,
            self::Unconfirmed,
            self::ProviderUnavailable => TextifyResponse::ERROR_PROVIDER_ERROR,
            default => $this->value,
        };
    }

    public function allowsNextProvider(bool $onTimeout, bool $onServerError): bool
    {
        return match ($this) {
            self::Timeout, self::Unconfirmed => $onTimeout,
            self::ServerError => $onServerError,
            self::InvalidPhoneNumber, self::InvalidMessageContent => false,
            default => true,
        };
    }

    public function countsTowardBreaker(): bool
    {
        return in_array($this, [
            self::ConnectionFailed,
            self::NetworkError,
            self::RateLimitExceeded,
            self::ServerError,
            self::Timeout,
            self::Unconfirmed,
        ], true);
    }

    public function opensBreakerAtOnce(): bool
    {
        return $this === self::InsufficientBalance || $this === self::AuthenticationFailed;
    }

    /** Guzzle 7 reports these handshake failures as a plain RequestException. */
    private static function isRejectedCertificate(TransferException $exception): bool
    {
        $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;

        return $response === null && preg_match('/cURL error (?:51|60|83|90|91)\b/', $exception->getMessage()) === 1;
    }

    /**
     * Guzzle 7 reports every cURL timeout (errno 28) as ConnectException; only connect-phase ones are safe.
     */
    private static function isTransferTimeout(string $message): bool
    {
        if (preg_match('/cURL error 52\b/', $message) === 1) {
            return true;
        }

        if (! str_contains($message, 'cURL error 28')) {
            return false;
        }

        foreach (['Failed to connect', 'Connection timed out', 'Connection timeout', 'Connection time-out', 'Resolving timed out', 'name lookup timed out', 'Proxy CONNECT aborted due to timeout'] as $connectPhase) {
            if (stripos($message, $connectPhase) !== false) {
                return false;
            }
        }

        return true;
    }
}
