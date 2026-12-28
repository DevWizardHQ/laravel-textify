<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers;

use DevWizard\Textify\Contracts\ActivityTrackerInterface;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifySending;
use DevWizard\Textify\Events\TextifySent;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Factories\ActivityTrackerFactory;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Support\Flag;
use DevWizard\Textify\Support\SafeLog;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * BaseProvider - Abstract base class for all SMS providers
 *
 * This class provides the foundation for all SMS providers in the Laravel Textify package.
 * It handles common functionality like HTTP client setup, activity tracking, event dispatching,
 * logging, and error handling. All concrete providers should extend this class.
 *
 * Key features:
 * - HTTP client management with GuzzleHTTP
 * - Automatic activity tracking
 * - Event dispatching for SMS lifecycle
 * - Comprehensive error handling
 * - Phone number validation and formatting
 * - Configuration validation
 * - Logging integration
 */
abstract class BaseProvider implements TextifyProviderInterface
{
    /**
     * HTTP client for API requests
     */
    protected Client $client;

    /**
     * Provider configuration
     */
    protected array $config;

    /**
     * List of supported country codes
     *
     * @var array<string>
     */
    protected array $supportedCountries = [];

    /**
     * Activity tracker instance
     */
    protected ActivityTrackerInterface $activityTracker;

    /**
     * Create a new provider instance
     *
     * Initializes the HTTP client, activity tracker, and validates configuration.
     *
     * @param  array  $config  Provider configuration
     *
     * @throws TextifyException If configuration is invalid
     */
    public function __construct(array $config = [])
    {
        $this->config = $config;
        $this->client = new Client($this->getClientConfig());
        $this->activityTracker = $this->createActivityTracker();
        $this->validateConfig();
    }

    /**
     * Create activity tracker based on configuration
     *
     * Creates the appropriate activity tracker based on the global configuration.
     * Returns a null tracker if activity tracking is disabled.
     */
    protected function createActivityTracker(): ActivityTrackerInterface
    {
        $enabled = config('textify.activity_tracking.enabled', true);
        $driver = config('textify.activity_tracking.driver', 'database');

        if (! Flag::cast($enabled, true)) {
            $driver = 'null';
        }

        return ActivityTrackerFactory::create($driver);
    }

    /**
     * Get HTTP client configuration
     */
    protected function getClientConfig(): array
    {
        return [
            'timeout' => $this->timeoutSetting('timeout', 30),
            'connect_timeout' => $this->timeoutSetting('connect_timeout', 10),
            'verify' => $this->verifySetting(),
        ];
    }

    protected function timeoutSetting(string $key, int $default): int|float
    {
        $value = $this->config[$key] ?? null;

        return is_numeric($value) ? $value + 0 : $default;
    }

    protected function verifySetting(): bool|string
    {
        $value = $this->config['verify_ssl'] ?? null;

        if ($value === null || (is_string($value) && trim($value) === '') || (is_float($value) && is_nan($value))) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? (is_string($value) ? $value : true);
    }

    /**
     * Validate provider configuration
     */
    abstract protected function validateConfig(): void;

    /**
     * Send HTTP request to provider API
     */
    abstract protected function sendRequest(TextifyMessage $message): array;

    /**
     * Parse provider response
     */
    abstract protected function parseResponse(array $response): TextifyResponse;

    /**
     * {@inheritdoc}
     */
    public function send(TextifyMessage $message): TextifyResponse
    {
        $response = null;
        $formattedMessage = $message;

        try {
            // Validate phone number
            if (! $this->validatePhoneNumber($message->to)) {
                return TextifyResponse::failed(
                    errorMessage: 'Invalid phone number format',
                    errorCode: TextifyResponse::ERROR_INVALID_PHONE_NUMBER
                );
            }

            // Validate message content
            $messageValidationResult = $this->validateMessageContent($message->message);
            if (! $messageValidationResult['valid']) {
                return TextifyResponse::failed(
                    errorMessage: $messageValidationResult['error'],
                    errorCode: TextifyResponse::ERROR_INVALID_MESSAGE_CONTENT
                );
            }

            // Format phone number
            $formattedMessage = new TextifyMessage(
                to: $this->formatPhoneNumber($message->to),
                message: $message->message,
                from: $message->from,
                metadata: $message->metadata
            );

            // Dispatch sending event
            $this->emit(new TextifySending($formattedMessage, $this->getName()));

            // Track sending attempt
            $this->activityTracker->trackSending($formattedMessage, $this->getName());

            // Log for debugging (if enabled)
            if (Flag::on('textify.logging.enabled')) {
                SafeLog::write('info', 'Textify sending attempt', [
                    'provider' => $this->getName(),
                    'to' => $formattedMessage->getTo(),
                    'message_id' => $formattedMessage->getId(),
                ]);
            }

            // Send request
            $rawResponse = $this->sendRequest($formattedMessage);

            // Parse response
            $response = $this->parseResponse($rawResponse);

            // Track and log the result
            if ($response->isSuccessful()) {
                $this->activityTracker->trackSent($formattedMessage, $response, $this->getName());

                if (Flag::on('textify.logging.enabled') && Flag::cast(config('textify.logging.log_successful', true), true)) {
                    SafeLog::write('info', 'Textify sent successfully', [
                        'provider' => $this->getName(),
                        'message_id' => $formattedMessage->getId(),
                        'provider_message_id' => $response->getMessageId(),
                    ]);
                }

                $this->emit(new TextifySent($formattedMessage, $response, $this->getName()));
            } else {
                $response = $this->withResolvedReason($response);

                if (($error = $response->getErrorMessage()) !== null) {
                    $response = $response->withErrorMessage(SafeLog::redact($error, $message->message));
                }

                $this->activityTracker->trackFailed($formattedMessage, $response, $this->getName());

                if (Flag::on('textify.logging.enabled') && Flag::cast(config('textify.logging.log_failed', true), true)) {
                    SafeLog::write('error', 'Textify sending failed', [
                        'provider' => $this->getName(),
                        'message_id' => $formattedMessage->getId(),
                        'error_code' => $response->getErrorCode(),
                        'error_message' => $response->getErrorMessage(),
                    ]);
                }

                $this->emit(new TextifyFailed($formattedMessage, $response, $this->getName()));
            }

            return $response;
        } catch (\Throwable $e) {
            if ($response !== null) {
                SafeLog::write('error', 'Textify failed after the provider replied', [
                    'provider' => $this->getName(),
                    'provider_message_id' => $response->getMessageId(),
                    'error' => SafeLog::redact($e->getMessage(), $message->message),
                ]);

                return $response;
            }

            $response = TextifyResponse::failed(
                errorMessage: SafeLog::redact($e->getMessage(), $message->message),
                errorCode: $this->classifySendException($e),
                failureReason: $this->failureReasonFor($e)->value
            );

            // Track failed activity
            $this->reportSafely(fn () => $this->activityTracker->trackFailed($formattedMessage, $response, $this->getName()), $message->message);

            if (Flag::on('textify.logging.enabled')) {
                SafeLog::write('error', 'Textify sending failed with exception', [
                    'provider' => $this->getName(),
                    'to' => $message->to,
                    'error' => SafeLog::redact($e->getMessage(), $message->message),
                ]);
            }

            $this->reportSafely(fn () => $this->emit(new TextifyFailed($formattedMessage, $response, $this->getName(), $e)), $message->message);

            return $response;
        }
    }

    private function emit(object $event): void
    {
        if (Flag::on('textify.events.enabled')) {
            event($event);
        }
    }

    private function reportSafely(\Closure $report, string $smsText): void
    {
        try {
            $report();
        } catch (\Throwable $e) {
            SafeLog::write('error', 'Textify could not report a failed SMS', [
                'provider' => $this->getName(),
                'error' => SafeLog::redact($e->getMessage(), $smsText),
            ]);
        }
    }

    /**
     * TIMEOUT means the request may have reached the provider, so the SMS may already be sent.
     */
    protected function classifySendException(\Throwable $exception): string
    {
        return $this->failureReasonFor($exception)->errorCode();
    }

    protected function failureReasonFor(\Throwable $exception): FailureReason
    {
        return FailureReason::fromThrowable($exception);
    }

    /**
     * @return array<int|string, FailureReason> native code => reason
     */
    protected function errorReasons(): array
    {
        return [];
    }

    /** @param \Closure(): ResponseInterface $request */
    protected function balanceReply(\Closure $request): string
    {
        try {
            return $request()->getBody()->getContents();
        } catch (\Exception $e) {
            throw $this->balanceError($e->getMessage());
        }
    }

    protected function balanceError(?string $reason = null): TextifyException
    {
        $reason = SafeLog::redact($reason ?? 'the reply could not be read');

        return new TextifyException("Could not get the {$this->getName()} balance: {$reason}", 0, null, $this->getName());
    }

    protected function decodeReply(string $body): array
    {
        $decoded = json_decode($body, true);

        if (! is_array($decoded)) {
            throw new \UnexpectedValueException('Provider reply is not a JSON array or object');
        }

        return $decoded;
    }

    protected function replyString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    private function withResolvedReason(TextifyResponse $response): TextifyResponse
    {
        $code = $response->getErrorCode() ?? '';

        $override = $this->config['error_codes'][$code] ?? null;

        $reason = (is_string($override) ? FailureReason::tryFrom($override)?->value : null)
            ?? $response->getFailureReason()
            ?? ($this->errorReasons()[$code]->value ?? null);

        return $response->withFailureReason($reason);
    }

    /**
     * {@inheritdoc}
     */
    public function sendBulk(array $messages): array
    {
        $responses = [];

        foreach ($messages as $message) {
            if ($message instanceof TextifyMessage) {
                $responses[] = $this->send($message);
            } else {
                $responses[] = TextifyResponse::failed(
                    errorMessage: 'Invalid message format',
                    errorCode: 'INVALID_MESSAGE_FORMAT'
                );
            }
        }

        return $responses;
    }

    /**
     * {@inheritdoc}
     */
    public function supportsCountry(string $countryCode): bool
    {
        if (empty($this->supportedCountries)) {
            return true; // Support all countries if not specified
        }

        return in_array(strtoupper($countryCode), $this->supportedCountries, true);
    }

    /**
     * {@inheritdoc}
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * {@inheritdoc}
     */
    public function setConfig(array $config): void
    {
        $this->config = array_merge($this->config, $config);
        $this->validateConfig();
        $this->client = new Client($this->getClientConfig());
    }

    /**
     * Get required config keys
     */
    abstract protected function getRequiredConfigKeys(): array;

    /**
     * Check if required config keys are present
     */
    protected function ensureConfigKeys(): void
    {
        $requiredKeys = $this->getRequiredConfigKeys();
        $missingKeys = [];

        foreach ($requiredKeys as $key) {
            if (! isset($this->config[$key]) || empty($this->config[$key])) {
                $missingKeys[] = $key;
            }
        }

        if (! empty($missingKeys)) {
            throw new TextifyException(
                sprintf(
                    'Missing required configuration keys for %s provider: %s',
                    $this->getName(),
                    implode(', ', $missingKeys)
                )
            );
        }
    }

    /**
     * Validate message content according to configuration rules
     *
     * @param  string  $message  The message content to validate
     * @return array{valid: bool, error?: string}
     */
    protected function validateMessageContent(string $message): array
    {
        // Use Laravel-style validation config structure
        $required = Flag::cast(config('textify.validation.message.required', true), true);
        $minLength = (int) config('textify.validation.message.min', 1);
        $maxLength = config('textify.validation.message.max', null);

        $trimmedMessage = trim($message);

        // Check if message is required but empty
        if ($required && $trimmedMessage === '') {
            return [
                'valid' => false,
                'error' => 'The message field is required.',
            ];
        }

        // Skip length validation if message is empty and not required
        if (! $required && $trimmedMessage === '') {
            return ['valid' => true];
        }

        // Check minimum length (combines empty check with min length)
        if (mb_strlen($trimmedMessage) < $minLength) {
            return [
                'valid' => false,
                'error' => sprintf('The message must be at least %d characters.', $minLength),
            ];
        }

        // Check maximum length if specified
        if (is_numeric($maxLength) && mb_strlen($trimmedMessage) > $maxLength) {
            return [
                'valid' => false,
                'error' => sprintf('The message may not be greater than %d characters.', $maxLength),
            ];
        }

        return ['valid' => true];
    }

    /**
     * {@inheritdoc}
     */
    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Basic validation - check if not empty and contains only digits, +, -, spaces, and parentheses
        $cleaned = preg_replace('/[\s\-\(\)]+/', '', $phoneNumber);

        return ! empty(trim($phoneNumber)) &&
               preg_match('/^\+?[0-9]{7,15}$/', $cleaned);
    }

    /**
     * {@inheritdoc}
     */
    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Default implementation - just trim whitespace
        // Providers should override this method for their specific formatting requirements
        return trim($phoneNumber);
    }
}
