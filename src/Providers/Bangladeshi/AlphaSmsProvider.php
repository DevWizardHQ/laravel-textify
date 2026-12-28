<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Bangladeshi;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Routing\FailureReason;
use GuzzleHttp\Exception\GuzzleException;

class AlphaSmsProvider extends BaseProvider
{
    protected string $name = 'alphasms';

    protected array $supportedCountries = ['BD'];

    protected function getClientConfig(): array
    {
        return [
            ...parent::getClientConfig(),
            'base_uri' => $this->config['base_uri'] ?? 'https://api.sms.net.bd',
        ];
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['api_key'];
    }

    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
    }

    protected function errorReasons(): array
    {
        return [
            '400' => FailureReason::ProviderError,
            '403' => FailureReason::AuthenticationFailed,
            '404' => FailureReason::ProviderError,
            '405' => FailureReason::AuthenticationFailed,
            '409' => FailureReason::ServerError,
            '410' => FailureReason::AuthenticationFailed,
            '411' => FailureReason::AuthenticationFailed,
            '412' => FailureReason::ProviderError,
            '413' => FailureReason::SenderRejected,
            '414' => FailureReason::InvalidMessageContent,
            '415' => FailureReason::InvalidMessageContent,
            '416' => FailureReason::InvalidPhoneNumber,
            '417' => FailureReason::InsufficientBalance,
            '420' => FailureReason::InvalidMessageContent,
        ];
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        $payload = [
            'api_key' => $this->config['api_key'],
            'to' => $message->getTo(),
            'msg' => $message->getMessage(),
        ];

        // Add sender_id only if provided
        if ($message->getFrom() || ! empty($this->config['sender_id'])) {
            $payload['sender_id'] = $message->getFrom() ?? $this->config['sender_id'];
        }

        $response = $this->client->post('/sendsms', [
            'form_params' => $payload,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ]);

        return $this->decodeReply($response->getBody()->getContents());
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        $error = $this->replyString($response['error'] ?? null);

        if ($error === '0') {
            return TextifyResponse::success(
                messageId: $this->replyString($response['data']['request_id'] ?? null) ?? uniqid('alphasms_'),
                status: 'sent',
                cost: null, // Alpha SMS doesn't return cost in send response
                rawResponse: [
                    'provider' => $this->name,
                    'response' => $response,
                ]
            );
        }

        return TextifyResponse::failed(
            errorCode: $error ?? 'unknown',
            errorMessage: $this->replyString($response['msg'] ?? null) ?? 'Unknown error occurred',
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
            $response = $this->client->get("/report/request/{$messageId}/", [
                'query' => [
                    'api_key' => $this->config['api_key'],
                ],
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            if ($response->getStatusCode() === 200 && isset($body['error']) && (int) $body['error'] === 0) {
                $status = $body['data']['request_status'] ?? $body['data']['recipients'][0]['status'] ?? null;

                return strtolower($this->replyString($status) ?? 'unknown');
            }

            return 'unknown';
        } catch (GuzzleException $e) {
            return 'unknown';
        }
    }

    public function getBalance(): float
    {
        $body = json_decode($this->balanceReply(fn () => $this->client->get('/user/balance/', [
            'query' => [
                'api_key' => $this->config['api_key'],
            ],
        ])), true);

        $balance = $body['data']['balance'] ?? null;

        if ($this->replyString($body['error'] ?? null) !== '0' || ! is_numeric($balance)) {
            throw $this->balanceError($this->replyString($body['msg'] ?? null));
        }

        return (float) $balance;
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Bangladesh mobile number validation - Alpha SMS accepts both formats
        $phoneNumber = $this->formatPhoneNumber($phoneNumber);

        // Check for 01XXXXXXXXX format (11 digits)
        if (preg_match('/^01[3-9]\d{8}$/', $phoneNumber)) {
            return true;
        }

        // Check for 8801XXXXXXXXX format (13 digits)
        if (preg_match('/^8801[3-9]\d{8}$/', $phoneNumber)) {
            return true;
        }

        return false;
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Remove non-digits
        $phoneNumber = preg_replace('/[^\d]/', '', $phoneNumber);

        // Handle different formats - Alpha SMS accepts both 880XXXXXXXXXX and 01XXXXXXXXX
        if (str_starts_with($phoneNumber, '8801')) {
            return $phoneNumber; // Keep international format
        }

        if (str_starts_with($phoneNumber, '01')) {
            return $phoneNumber; // Keep local format
        }

        if (strlen($phoneNumber) === 10 && str_starts_with($phoneNumber, '1')) {
            return '0'.$phoneNumber;
        }

        return $phoneNumber;
    }
}
