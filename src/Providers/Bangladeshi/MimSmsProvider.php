<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Bangladeshi;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Routing\FailureReason;

class MimSmsProvider extends BaseProvider
{
    use ReadsRejectionText;

    protected string $name = 'mimsms';

    protected array $supportedCountries = ['BD'];

    protected function getClientConfig(): array
    {
        return [
            ...parent::getClientConfig(),
            'base_uri' => $this->config['base_uri'] ?? 'https://api.mimsms.com',
        ];
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['username', 'apikey'];
    }

    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        $payload = [
            'UserName' => $this->config['username'],
            'Apikey' => $this->config['apikey'],
            'MobileNumber' => $this->formatPhoneNumber($message->getTo()),
            'SenderName' => $message->getFrom() ?? (filled($this->config['sender_id'] ?? null) ? $this->config['sender_id'] : 'MiMSMS'),
            'TransactionType' => $this->config['transaction_type'] ?? 'T', // T=Transactional, P=Promotional, D=Dynamic
            'Message' => $message->getMessage(),
        ];

        // Add CampaignId for promotional messages
        if (($this->config['transaction_type'] ?? 'T') === 'P' && isset($this->config['campaign_id'])) {
            $payload['CampaignId'] = $this->config['campaign_id'];
        } else {
            $payload['CampaignId'] = 'null';
        }

        $response = $this->client->post('/api/SmsSending/SMS', [
            'json' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);

        return $this->decodeReply($response->getBody()->getContents());
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        if (
            $this->replyString($response['statusCode'] ?? null) === '200' &&
            isset($response['status']) && $response['status'] === 'Success'
        ) {
            return TextifyResponse::success(
                messageId: $this->replyString($response['trxnId'] ?? null) ?? uniqid('mimsms_'),
                status: 'sent',
                cost: null, // MiMSMS doesn't return cost in response
                rawResponse: [
                    'provider' => $this->name,
                    'response' => $response,
                ]
            );
        }

        return TextifyResponse::failed(
            errorCode: $this->replyString($response['statusCode'] ?? null) ?? 'unknown',
            errorMessage: $this->replyString($response['responseResult'] ?? null)
                ?? $this->replyString($response['status'] ?? null)
                ?? 'Unknown error occurred',
            rawResponse: [
                'provider' => $this->name,
                'response' => $response,
            ],
            failureReason: $this->rejectionReason($response)?->value
        );
    }

    private function rejectionReason(array $response): ?FailureReason
    {
        $code = $this->replyString($response['statusCode'] ?? null);

        if (! is_numeric($code) || $code === '200' || ! in_array($response['status'] ?? null, ['Failed', 'Unauthorized'], true)) {
            return null;
        }

        $text = $this->replyString($response['responseResult'] ?? null) ?? '';

        $server = $this->serverFailure($code, $text);

        return match (true) {
            $this->saysStatusUnknown($text) => null,
            $server !== null => $server,
            $code === '401' => FailureReason::AuthenticationFailed,
            $this->saysBalanceShortage($text) => FailureReason::InsufficientBalance,
            preg_match('/\bsender/i', $text) === 1 => FailureReason::SenderRejected,
            preg_match('/invalid\b.*\bmobile|mobile\b.*\binvalid/i', $text) === 1 => FailureReason::InvalidPhoneNumber,
            preg_match('/\bip\b/i', $text) === 1,
            preg_match('/white-?list/i', $text) === 1 && preg_match('/\b(domain|server)\b/i', $text) === 1 => FailureReason::AuthenticationFailed,
            default => FailureReason::ProviderError,
        };
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDeliveryStatus(string $messageId): string
    {
        // MiMSMS documentation doesn't specify a delivery status endpoint
        // The trxnId can be used for checking logs but no specific endpoint is documented
        return 'unknown';
    }

    public function getBalance(): float
    {
        $body = json_decode($this->balanceReply(fn () => $this->client->post('/api/SmsSending/balanceCheck', [
            'json' => [
                'UserName' => $this->config['username'],
                'Apikey' => $this->config['apikey'],
            ],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ])), true);

        $result = $this->replyString($body['responseResult'] ?? null);

        if ($this->replyString($body['statusCode'] ?? null) !== '200' || ! is_numeric($result)) {
            throw $this->balanceError($result);
        }

        return (float) $result;
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Bangladesh mobile number validation for international format
        $phoneNumber = $this->formatPhoneNumber($phoneNumber);

        // MiMSMS expects international format: 8801XXXXXXXXX (without +)
        return preg_match('/^8801[3-9]\d{8}$/', $phoneNumber) === 1;
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Remove non-digits and + sign
        $phoneNumber = preg_replace('/[^\d]/', '', $phoneNumber);

        // Handle different formats - convert to international format without +
        if (str_starts_with($phoneNumber, '8801')) {
            return $phoneNumber; // Already in correct format (8801XXXXXXXXX)
        }

        if (str_starts_with($phoneNumber, '01')) {
            return '880'.substr($phoneNumber, 1); // Convert 01XXXXXXXXX to 8801XXXXXXXXX (remove the 0, add 880)
        }

        if (strlen($phoneNumber) === 10 && str_starts_with($phoneNumber, '1')) {
            return '880'.$phoneNumber;
        }

        return $phoneNumber;
    }
}
