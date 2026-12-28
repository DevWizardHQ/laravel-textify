<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Bangladeshi;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Routing\FailureReason;
use GuzzleHttp\Exception\GuzzleException;

class EsmsProvider extends BaseProvider
{
    use ReadsRejectionText;

    protected string $name = 'esms';

    protected array $supportedCountries = ['BD'];

    protected function getClientConfig(): array
    {
        return [
            ...parent::getClientConfig(),
            'base_uri' => $this->config['base_uri'] ?? 'https://login.esms.com.bd',
        ];
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['api_token', 'sender_id'];
    }

    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
    }

    protected function sendRequest(TextifyMessage $message): array
    {
        $payload = [
            'recipient' => $message->getTo(),
            'sender_id' => $message->getFrom() ?? $this->config['sender_id'] ?? 'eSMS',
            'type' => 'plain',
            'message' => $message->getMessage(),
        ];

        $response = $this->client->post('/api/v3/sms/send', [
            'form_params' => $payload,
            'headers' => [
                'Authorization' => 'Bearer '.$this->config['api_token'],
                'Accept' => 'application/json',
            ],
        ]);

        return $this->decodeReply($response->getBody()->getContents());
    }

    protected function parseResponse(array $response): TextifyResponse
    {
        if (isset($response['status']) && $response['status'] === 'success') {
            return TextifyResponse::success(
                messageId: $this->replyString($response['data']['message_id'] ?? null)
                    ?? $this->replyString($response['data']['uid'] ?? null)
                    ?? uniqid('esms_'),
                status: 'sent',
                cost: is_numeric($response['data']['cost'] ?? null) ? (float) $response['data']['cost'] : null,
                rawResponse: [
                    'provider' => $this->name,
                    'response' => $response,
                ]
            );
        }

        return TextifyResponse::failed(
            errorCode: $this->replyString($response['error_code'] ?? null) ?? 'unknown',
            errorMessage: $this->replyString($response['message'] ?? null) ?? 'Unknown error occurred',
            rawResponse: [
                'provider' => $this->name,
                'response' => $response,
            ],
            failureReason: $this->rejectionReason($response)?->value
        );
    }

    private function rejectionReason(array $response): ?FailureReason
    {
        if (($response['status'] ?? null) !== 'error') {
            return null;
        }

        $text = $this->replyString($response['message'] ?? null) ?? '';

        $server = $this->serverFailure($this->replyString($response['error_code'] ?? null), $text);

        return match (true) {
            $this->saysStatusUnknown($text) => null,
            $server !== null => $server,
            preg_match('/^\W*(unauthenticated|unauthori[sz]ed)\W*$/i', $text) === 1 => FailureReason::AuthenticationFailed,
            $this->saysBalanceShortage($text) => FailureReason::InsufficientBalance,
            default => FailureReason::ProviderError,
        };
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDeliveryStatus(string $messageId): string
    {
        try {
            $response = $this->client->get("/api/v3/sms/{$messageId}", [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->config['api_token'],
                    'Accept' => 'application/json',
                ],
            ]);

            $body = json_decode($response->getBody()->getContents(), true);

            if ($response->getStatusCode() === 200 && isset($body['status']) && $body['status'] === 'success') {
                return $this->replyString($body['data']['status'] ?? null) ?? 'unknown';
            }

            return 'unknown';
        } catch (GuzzleException $e) {
            return 'unknown';
        }
    }

    public function getBalance(): float
    {
        throw new TextifyException('eSMS does not support a balance check', 0, null, $this->name);
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Bangladesh mobile number validation
        $phoneNumber = $this->formatPhoneNumber($phoneNumber);

        return preg_match('/^01[3-9]\d{8}$/', $phoneNumber) === 1;
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Remove non-digits
        $phoneNumber = preg_replace('/[^\d]/', '', $phoneNumber);

        // Handle different formats
        if (str_starts_with($phoneNumber, '8801')) {
            return '0'.substr($phoneNumber, 3); // Remove 880 and add 0
        }

        if (str_starts_with($phoneNumber, '01')) {
            return $phoneNumber; // Already in correct format
        }

        if (strlen($phoneNumber) === 10 && str_starts_with($phoneNumber, '1')) {
            return '0'.$phoneNumber;
        }

        return $phoneNumber;
    }
}
