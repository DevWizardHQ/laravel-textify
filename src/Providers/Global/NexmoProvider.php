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
use Psr\Http\Message\ResponseInterface;
use Vonage\Client;
use Vonage\Client\Credentials\Basic;
use Vonage\Client\Exception\Request;
use Vonage\Client\Exception\RequestException;
use Vonage\Client\Exception\Server;
use Vonage\Client\Exception\ServerException;
use Vonage\Client\Exception\ThrottleException;
use Vonage\SMS\Message\SMS;

class NexmoProvider extends BaseProvider
{
    protected string $name = 'nexmo';

    protected array $supportedCountries = []; // Supports all countries

    private Client $vonageClient;

    protected function getClientConfig(): array
    {
        // Return empty array since we're using Vonage client directly
        return [];
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['api_key', 'api_secret', 'from'];
    }

    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
        $this->initializeVonageClient();
    }

    /**
     * Initialize the Vonage client
     */
    private function initializeVonageClient(): void
    {
        if (! class_exists(Client::class)) {
            throw new TextifyException(
                'Vonage client not found. Please install it using: composer require vonage/client'
            );
        }

        try {
            // Use Basic authentication with API Key and Secret
            $basic = new Basic($this->config['api_key'], $this->config['api_secret']);
            $this->vonageClient = new Client($basic, [], $this->buildHttpClient());
        } catch (\Exception $e) {
            throw new TextifyException('Failed to initialize Vonage client: '.SafeLog::redact($e->getMessage()));
        }
    }

    private function buildHttpClient(): \GuzzleHttp\Client
    {
        $stack = HandlerStack::create();

        // The Vonage SDK ignores HTTP error statuses, and PSR-18 sendRequest() turns http_errors off.
        $stack->push(fn (callable $handler) => fn (RequestInterface $request, array $options) => $handler($request, $options)->then(
            fn (ResponseInterface $response) => $response->getStatusCode() >= 400
                ? throw \GuzzleHttp\Exception\RequestException::create($request, $response)
                : $this->refuseThrottled($response)
        ));

        return new \GuzzleHttp\Client([
            'handler' => $stack,
            'timeout' => $this->timeoutSetting('timeout', 30),
            'connect_timeout' => $this->timeoutSetting('connect_timeout', 10),
        ]);
    }

    // SMS\Client::send() resends a throttled SMS without limit, so the reply must not reach the SDK.
    private function refuseThrottled(ResponseInterface $response): ResponseInterface
    {
        $reply = json_decode((string) $response->getBody(), true);
        $response->getBody()->rewind();

        foreach (is_array($reply) && is_array($reply['messages'] ?? null) ? $reply['messages'] : [] as $part) {
            $status = (string) ($part['status'] ?? '0');

            if ($status === '1') {
                $exception = new RequestException((string) ($part['error-text'] ?? 'Throttled'), 1);
                $exception->setEntity($reply);

                throw $exception;
            }

            if ($status !== '0') {
                break;
            }
        }

        return $response;
    }

    protected function failureReasonFor(\Throwable $exception): FailureReason
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($this->hasAcceptedPart($current)) {
                return FailureReason::Unconfirmed;
            }

            if ($current instanceof ThrottleException) {
                return FailureReason::RateLimitExceeded;
            }

            if ($current instanceof ServerException || $current instanceof Server) {
                return FailureReason::ServerError;
            }

            if (($current instanceof RequestException || $current instanceof Request) && $current->getCode() !== 0) {
                return match ((int) $current->getCode()) {
                    1 => FailureReason::RateLimitExceeded,
                    4 => FailureReason::AuthenticationFailed,
                    9 => FailureReason::InsufficientBalance,
                    15 => FailureReason::SenderRejected,
                    default => FailureReason::ProviderError,
                };
            }
        }

        return parent::failureReasonFor($exception);
    }

    private function hasAcceptedPart(\Throwable $exception): bool
    {
        $entity = method_exists($exception, 'getEntity') ? $exception->getEntity() : null;
        $parts = is_array($entity) ? ($entity['messages'] ?? null) : null;

        foreach (is_array($parts) ? $parts : [] as $part) {
            if (is_array($part) && in_array($part['status'] ?? null, [0, '0'], true)) {
                return true;
            }
        }

        return false;
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        try {
            $sms = new SMS(
                $message->getTo(),
                $message->getFrom() ?: $this->config['from'],
                $message->getMessage(),
                $this->messageType($message->getMessage())
            );

            // Add optional client reference if configured
            if (isset($this->config['client_ref'])) {
                $sms->setClientRef($this->config['client_ref']);
            }

            // Send the SMS
            $collection = $this->vonageClient->sms()->send($sms);

            $price = 0.0;

            foreach ($collection as $part) {
                $price += (float) $part->getMessagePrice();
            }

            $collection->rewind();
            $response = $collection->current();

            return [
                'message_id' => $response->getMessageId(),
                'status' => $response->getStatus(),
                'remaining_balance' => $response->getRemainingBalance(),
                'message_price' => round($price, 8),
                'network' => $response->getNetwork(),
                'to' => $response->getTo(),
                'message_count' => count($collection), // Total message parts
            ];
        } catch (\Exception $e) {
            throw new TextifyException('Vonage SMS sending failed: '.SafeLog::redact($e->getMessage()), previous: $e);
        }
    }

    private function messageType(string $text): string
    {
        $isGsm7 = method_exists(SMS::class, 'isGsm7') ? SMS::isGsm7($text) : preg_match('/[^\r\n\x20-\x7E]/', $text) === 0;

        return $isGsm7 ? 'text' : 'unicode';
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        // Check for successful response with message_id
        if (isset($response['message_id'])) {
            $status = match ((int) $response['status']) {
                0 => 'sent',
                1 => 'queued',
                2 => 'failed',
                3 => 'failed',
                4 => 'failed',
                5 => 'failed',
                6 => 'failed',
                7 => 'failed',
                8 => 'failed',
                9 => 'failed',
                10 => 'failed',
                11 => 'failed',
                12 => 'failed',
                13 => 'failed',
                14 => 'failed',
                15 => 'failed',
                default => 'unknown'
            };

            return TextifyResponse::success(
                messageId: $response['message_id'],
                status: $status,
                cost: isset($response['message_price']) ? (float) $response['message_price'] : null,
                rawResponse: [
                    'provider' => $this->name,
                    'response' => $response,
                ]
            );
        }

        return TextifyResponse::failed(
            errorCode: 'invalid_response',
            errorMessage: 'Invalid response format from Vonage SMS API',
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
        // Vonage SMS API doesn't have direct status query
        // Status is typically received via webhooks
        return 'pending';
    }

    public function getBalance(): float
    {
        try {
            $response = $this->vonageClient->account()->getBalance();

            return (float) $response->getBalance();
        } catch (\Exception $e) {
            throw new TextifyException('Failed to retrieve Vonage account balance: '.SafeLog::redact($e->getMessage()));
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
