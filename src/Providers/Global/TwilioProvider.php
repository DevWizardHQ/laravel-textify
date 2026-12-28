<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Global;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Support\SafeLog;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;
use Twilio\Exceptions\RestException;
use Twilio\Http\GuzzleClient;
use Twilio\Rest\Client;

class TwilioProvider extends BaseProvider
{
    protected string $name = 'twilio';

    protected array $supportedCountries = []; // Supports all countries

    private $twilioClient;

    protected function getClientConfig(): array
    {
        // Return empty array since we're using Twilio client directly
        return [];
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['account_sid', 'auth_token', 'from'];
    }

    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
        $this->initializeTwilioClient();
    }

    /**
     * Initialize the Twilio client
     */
    private function initializeTwilioClient(): void
    {
        if (! class_exists('Twilio\Rest\Client')) {
            throw new TextifyException(
                'Twilio client not found. Please install it using: composer require twilio/sdk'
            );
        }

        try {
            $this->twilioClient = new Client(
                $this->config['account_sid'],
                $this->config['auth_token'],
                httpClient: new GuzzleClient($this->buildHttpClient())
            );
        } catch (\Exception $e) {
            throw new TextifyException('Failed to initialize Twilio client: '.SafeLog::redact($e->getMessage()));
        }
    }

    private function buildHttpClient(): \GuzzleHttp\Client
    {
        $timeout = $this->timeoutSetting('timeout', 30);
        $stack = HandlerStack::create();

        // Twilio passes 'timeout' => null per request, which overrides a client default.
        $stack->push(fn (callable $handler) => fn (RequestInterface $request, array $options) => $handler(
            $request,
            array_merge($options, ['timeout' => ($options['timeout'] ?? null) ?: $timeout])
        ));

        return new \GuzzleHttp\Client([
            'handler' => $stack,
            'connect_timeout' => $this->timeoutSetting('connect_timeout', 10),
        ]);
    }

    protected function failureReasonFor(\Throwable $exception): FailureReason
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof RestException) {
                return match (true) {
                    in_array($current->getStatusCode(), [401, 403], true) => FailureReason::AuthenticationFailed,
                    $current->getStatusCode() === 429 => FailureReason::RateLimitExceeded,
                    $current->getStatusCode() === 504 => FailureReason::Timeout,
                    $current->getStatusCode() >= 500 => FailureReason::ServerError,
                    default => FailureReason::ProviderError,
                };
            }
        }

        return parent::failureReasonFor($exception);
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        try {
            $messageInstance = $this->twilioClient->messages->create(
                $message->getTo(), // to
                [
                    'from' => $message->getFrom() ?: $this->config['from'],
                    'body' => $message->getMessage(),
                ]
            );

            return [
                'sid' => $messageInstance->sid,
                'status' => $messageInstance->status,
                'to' => $messageInstance->to,
                'from' => $messageInstance->from,
                'body' => $messageInstance->body,
                'price' => $messageInstance->price,
                'price_unit' => $messageInstance->priceUnit,
                'uri' => $messageInstance->uri,
                'date_created' => $messageInstance->dateCreated ? $messageInstance->dateCreated->format('Y-m-d H:i:s') : null,
                'date_updated' => $messageInstance->dateUpdated ? $messageInstance->dateUpdated->format('Y-m-d H:i:s') : null,
                'date_sent' => $messageInstance->dateSent ? $messageInstance->dateSent->format('Y-m-d H:i:s') : null,
                'error_code' => $messageInstance->errorCode,
                'error_message' => $messageInstance->errorMessage,
                'num_segments' => $messageInstance->numSegments,
                'direction' => $messageInstance->direction,
            ];
        } catch (\Exception $e) {
            throw new TextifyException('Twilio SMS sending failed: '.SafeLog::redact($e->getMessage()), previous: $e);
        }
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        // Check for successful response with SID
        if (isset($response['sid'])) {
            $status = match ($response['status']) {
                'accepted', 'queued', 'sending' => 'queued',
                'sent' => 'sent',
                'delivered' => 'delivered',
                'failed', 'undelivered' => 'failed',
                default => 'unknown'
            };

            // Check if there's an error
            if ($status === 'failed' || ! empty($response['error_code']) || ! empty($response['error_message'])) {
                return TextifyResponse::failed(
                    errorCode: (string) ($response['error_code'] ?? 'TWILIO_ERROR'),
                    errorMessage: $response['error_message'] ?? 'Unknown Twilio error',
                    rawResponse: [
                        'provider' => $this->name,
                        'response' => $response,
                    ]
                );
            }

            return TextifyResponse::success(
                messageId: $response['sid'],
                status: $status,
                cost: isset($response['price']) ? abs((float) $response['price']) : null,
                rawResponse: [
                    'provider' => $this->name,
                    'response' => $response,
                ]
            );
        }

        return TextifyResponse::failed(
            errorCode: 'invalid_response',
            errorMessage: 'Invalid response format from Twilio API',
            rawResponse: [
                'provider' => $this->name,
                'response' => $response,
            ]
        );
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDeliveryStatus(string $messageId): string
    {
        try {
            $message = $this->twilioClient->messages($messageId)->fetch();

            return $message->status;
        } catch (\Exception $e) {
            throw new TextifyException('Failed to get delivery status: '.SafeLog::redact($e->getMessage()));
        }
    }

    public function getBalance(): float
    {
        try {
            $balance = $this->twilioClient->api->v2010->balance->fetch();

            return (float) $balance->balance;
        } catch (\Exception $e) {
            throw new TextifyException('Failed to retrieve Twilio account balance: '.SafeLog::redact($e->getMessage()));
        }
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Global providers expect international format with + prefix
        return preg_match('/^\+[1-9]\d{6,14}$/', preg_replace('/[\s\-().]+/', '', $phoneNumber)) === 1;
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Remove all non-digit characters
        $phoneNumber = preg_replace('/[^\d]/', '', $phoneNumber);

        // Add + prefix for international format (consistent with global providers)
        return '+'.$phoneNumber;
    }
}
