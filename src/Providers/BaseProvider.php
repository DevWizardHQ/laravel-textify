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
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Facades\Log;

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

        if (! $enabled) {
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
            'timeout' => $this->config['timeout'] ?? 30,
            'connect_timeout' => $this->config['connect_timeout'] ?? 10,
            'verify' => $this->config['verify_ssl'] ?? false,
        ];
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
            event(new TextifySending($formattedMessage, $this->getName()));

            // Track sending attempt
            $this->activityTracker->trackSending($formattedMessage, $this->getName());

            // Log for debugging (if enabled)
            if (config('textify.logging.enabled', true)) {
                Log::info('Textify sending attempt', [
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

                if (config('textify.logging.log_successful', true)) {
                    Log::info('Textify sent successfully', [
                        'provider' => $this->getName(),
                        'message_id' => $formattedMessage->getId(),
                        'provider_message_id' => $response->getMessageId(),
                    ]);
                }

                event(new TextifySent($formattedMessage, $response, $this->getName()));
            } else {
                $this->activityTracker->trackFailed($formattedMessage, $response, $this->getName());

                if (config('textify.logging.log_failed', true)) {
                    Log::error('Textify sending failed', [
                        'provider' => $this->getName(),
                        'message_id' => $formattedMessage->getId(),
                        'error_code' => $response->getErrorCode(),
                        'error_message' => $response->getErrorMessage(),
                    ]);
                }

                event(new TextifyFailed($formattedMessage, $response, $this->getName()));
            }

            return $response;
        } catch (\Throwable $e) {
            $response = TextifyResponse::failed(
                errorMessage: $e->getMessage(),
                errorCode: $this->classifySendException($e)
            );

            // Track failed activity
            $this->activityTracker->trackFailed($message, $response, $this->getName());

            // Log exception for debugging
            Log::error('Textify sending failed with exception', [
                'provider' => $this->getName(),
                'to' => $message->to,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            event(new TextifyFailed($message, $response, $this->getName(), $e));

            return $response;
        }
    }

    /**
     * TIMEOUT means the request may have reached the provider, so the SMS may already be sent.
     */
    protected function classifySendException(\Throwable $exception): string
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof ServerException) {
                return $current->getResponse()->getStatusCode() === 504
                    ? TextifyResponse::ERROR_TIMEOUT
                    : TextifyResponse::ERROR_SERVER_ERROR;
            }

            if ($current instanceof BadResponseException) {
                return TextifyResponse::ERROR_PROVIDER_ERROR;
            }

            if ($current instanceof ConnectException) {
                return $this->isTransferTimeout($current->getMessage())
                    ? TextifyResponse::ERROR_TIMEOUT
                    : TextifyResponse::ERROR_CONNECTION_FAILED;
            }

            if ($current instanceof TransferException) {
                return TextifyResponse::ERROR_TIMEOUT;
            }
        }

        return TextifyResponse::ERROR_PROVIDER_ERROR;
    }

    /**
     * Guzzle 7 reports every cURL timeout (errno 28) as ConnectException; only connect-phase ones are safe.
     */
    private function isTransferTimeout(string $message): bool
    {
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
        $required = config('textify.validation.message.required', true);
        $minLength = (int) config('textify.validation.message.min', 1);
        $maxLength = config('textify.validation.message.max', null);

        $trimmedMessage = trim($message);

        // Check if message is required but empty
        if ($required && empty($trimmedMessage)) {
            return [
                'valid' => false,
                'error' => 'The message field is required.',
            ];
        }

        // Skip length validation if message is empty and not required
        if (! $required && empty($trimmedMessage)) {
            return ['valid' => true];
        }

        // Check minimum length (combines empty check with min length)
        if (strlen($trimmedMessage) < $minLength) {
            return [
                'valid' => false,
                'error' => sprintf('The message must be at least %d characters.', $minLength),
            ];
        }

        // Check maximum length if specified
        if ($maxLength !== null && strlen($trimmedMessage) > $maxLength) {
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
