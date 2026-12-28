<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Bangladeshi;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\BaseProvider;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Support\SafeLog;

class BulkSmsBdProvider extends BaseProvider
{
    use ReadsRejectionText;

    protected array $supportedCountries = ['BD'];

    private const ERROR_MESSAGES = [
        '1002' => 'Sender id not correct/sender id is disabled',
        '1003' => 'Please Required all fields/Contact Your System Administrator',
        '1005' => 'Internal Error',
        '1006' => 'Balance Validity Not Available',
        '1007' => 'Balance Insufficient',
        '1011' => 'User Id not found',
        '1012' => 'Masking SMS must be sent in Bengali',
        '1013' => 'No gateway for this sender id',
        '1014' => 'Sender type name not found for this sender id',
        '1015' => 'No valid gateway for this sender id',
        '1016' => 'No active price for this sender id',
        '1017' => 'No price for this sender id',
        '1018' => 'Account is disabled',
        '1019' => 'Price of this account is disabled',
        '1020' => 'Parent account not found',
        '1021' => 'No active price on the parent account',
        '1031' => 'Account is not verified',
        '1032' => 'IP address is not whitelisted',
    ];

    /**
     * {@inheritdoc}
     */
    public function getName(): string
    {
        return 'bulksmsbd';
    }

    /**
     * {@inheritdoc}
     */
    protected function getClientConfig(): array
    {
        return [
            ...parent::getClientConfig(),
            'base_uri' => $this->config['base_uri'] ?? 'https://bulksmsbd.net',
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function validateConfig(): void
    {
        $this->ensureConfigKeys();
    }

    /**
     * {@inheritdoc}
     */
    protected function getRequiredConfigKeys(): array
    {
        return ['api_key', 'sender_id'];
    }

    protected function errorReasons(): array
    {
        return [
            '1002' => FailureReason::SenderRejected,
            '1005' => FailureReason::ServerError,
            '1006' => FailureReason::InsufficientBalance,
            '1007' => FailureReason::InsufficientBalance,
            '1011' => FailureReason::AuthenticationFailed,
            '1003' => FailureReason::ProviderError,
            '1012' => FailureReason::SenderRejected,
            '1013' => FailureReason::SenderRejected,
            '1014' => FailureReason::SenderRejected,
            '1015' => FailureReason::SenderRejected,
            '1016' => FailureReason::SenderRejected,
            '1017' => FailureReason::SenderRejected,
            '1018' => FailureReason::AuthenticationFailed,
            '1019' => FailureReason::AuthenticationFailed,
            '1020' => FailureReason::AuthenticationFailed,
            '1021' => FailureReason::AuthenticationFailed,
            '1031' => FailureReason::AuthenticationFailed,
            '1032' => FailureReason::AuthenticationFailed,
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function sendRequest(TextifyMessage $message): array
    {
        try {
            $params = [
                'api_key' => $this->config['api_key'],
                'type' => 'text',
                'number' => $message->getTo(),
                'senderid' => $message->getFrom() ?: $this->config['sender_id'],
                'message' => $message->getMessage(),
            ];

            $response = $this->client->post('/api/smsapi', [
                'form_params' => $params,
                'allow_redirects' => ['strict' => true],
                'headers' => [
                    'Accept' => 'text/plain,application/json',
                ],
            ]);

            $responseBody = $response->getBody()->getContents();

            $decodedResponse = json_decode($responseBody, true);
            if (is_array($decodedResponse)) {
                return $decodedResponse;
            }

            $text = trim($responseBody);
            if ($text === '' || str_starts_with($text, '<')) {
                throw new \UnexpectedValueException('Provider reply is not readable');
            }

            return ['response' => $text];
        } catch (\Exception $e) {
            throw new \Exception('BulkSMSBD API request failed: '.SafeLog::redact($e->getMessage()), 0, $e);
        }
    }

    /**
     * {@inheritdoc}
     */
    protected function parseResponse(array $response): TextifyResponse
    {
        $responseText = $this->replyString($response['response'] ?? null);

        if ($responseText !== null) {
            preg_match('/^\D*(\d+)/', $responseText, $anyNumber);
            preg_match('/^(?:(?:error|code)[\s:]*)*(1\d{3})\b/i', $responseText, $leading);

            $negative = preg_match('/\b(not(?! reply)|no(?!\W*\d)|unsuccessful(ly)?|unable|unauthori[sz]ed|undelivered|fail[a-z]*|errors?|invalid|reject[a-z]*|denied)\b/i', $responseText) === 1;
            $doubtful = preg_match('/\b(cannot|never|without success|false|none)\b/i', $responseText) === 1;
            $claimsSent = preg_match('/(?<!not )(?<!no )(?<!not be )(?<!not been )\b(success(ful(ly)?)?|submitted|sent|accepted|queued|delivered)\b/i', $responseText) === 1;
            $errorCode = $claimsSent ? null : ($leading[1] ?? null);

            $accepted = preg_match('/^202\b/', $responseText) === 1
                || (! $negative && ! $doubtful && (($anyNumber[1] ?? '') === '202'
                    || (! isset($leading[1]) && preg_match('/\bsuccess(ful|fully)?\b/i', $responseText) === 1)));

            if ($accepted) {
                return TextifyResponse::success(
                    messageId: uniqid('bulksmsbd_'),
                    status: 'sent',
                    rawResponse: $response
                );
            }

            return TextifyResponse::failed(
                errorMessage: self::ERROR_MESSAGES[$errorCode ?? ''] ?? $responseText,
                errorCode: $errorCode ?? 'UNKNOWN_ERROR',
                rawResponse: $response,
                failureReason: $negative || $responseText === $errorCode || ($errorCode === '1005' && $this->saysStatusUnknown($responseText))
                    ? $this->rejectionReason($errorCode, $responseText)?->value
                    : null
            );
        }

        $statusCode = $this->replyString($response['response_code'] ?? null)
            ?? $this->replyString($response['status_code'] ?? null);

        if ($statusCode === '202') {
            return TextifyResponse::success(
                messageId: $this->replyString($response['message_id'] ?? null) ?? uniqid('bulksmsbd_'),
                status: 'sent',
                rawResponse: $response
            );
        }

        $message = $this->errorText($response['error_message'] ?? null)
            ?? $this->replyString($response['error'] ?? null)
            ?? $this->replyString($response['message'] ?? null)
            ?? self::ERROR_MESSAGES[$statusCode ?? '']
            ?? 'Unknown error occurred';
        $code = $statusCode ?? $this->replyString($response['code'] ?? null) ?? 'UNKNOWN_ERROR';

        return TextifyResponse::failed(
            errorMessage: $message,
            errorCode: $code,
            rawResponse: $response,
            failureReason: $code === '1005' && $this->saysStatusUnknown($message)
                ? FailureReason::Unconfirmed->value
                : $this->rejectionReason(
                    $this->replyString($response['response_code'] ?? null),
                    $this->errorText($response['error_message'] ?? null) ?? ''
                )?->value
        );
    }

    private function rejectionReason(?string $code, string $text): ?FailureReason
    {
        if (preg_match('/^1\d{3}$/', $code ?? '') !== 1) {
            return null;
        }

        $listed = $this->errorReasons()[$code] ?? null;

        return match (true) {
            $code === '1005' && $this->saysStatusUnknown($text) => FailureReason::Unconfirmed,
            $listed === FailureReason::ServerError => $this->serverFailure(null, $text) ?? $listed,
            $listed !== null => $listed,
            $this->saysStatusUnknown($text) => null,
            default => $this->serverFailure(null, $text) ?? FailureReason::ProviderError,
        };
    }

    private function errorText(mixed $value): ?string
    {
        $text = implode(' ', array_filter((array) $value, 'is_string'));

        return $text === '' ? null : $text;
    }

    /**
     * {@inheritdoc}
     */
    public function getDeliveryStatus(string $messageId): string
    {
        // BulkSMSBD documentation doesn't specify a delivery status endpoint
        // Return 'unknown' as this feature may not be available
        return 'unknown';
    }

    /**
     * {@inheritdoc}
     */
    public function getBalance(): float
    {
        $body = trim($this->balanceReply(fn () => $this->client->post('/api/getBalanceApi', [
            'form_params' => [
                'api_key' => $this->config['api_key'],
            ],
            'allow_redirects' => ['strict' => true],
        ])));

        $data = json_decode($body, true);
        $balance = is_array($data) ? ($data['balance'] ?? null) : $body;

        if (! is_numeric($balance) || (! is_array($data) && preg_match('/^10[0-3]\d$/', $body) === 1)) {
            throw $this->balanceError($this->errorText($data['error_message'] ?? null) ?? self::ERROR_MESSAGES[$body] ?? null);
        }

        return (float) $balance;
    }

    /**
     * {@inheritdoc}
     */
    public function validatePhoneNumber(string $phoneNumber): bool
    {
        // Remove any non-digit characters
        $cleaned = preg_replace('/[^0-9]/', '', $phoneNumber);

        // Bangladesh phone number validation for BulkSMSBD format
        // Accepts: 01XXXXXXXXX (11 digits) or 8801XXXXXXXXX (13 digits)
        if (strlen($cleaned) === 11 && str_starts_with($cleaned, '01')) {
            return preg_match('/^01[3-9]\d{8}$/', $cleaned) === 1;
        }

        if (strlen($cleaned) === 13 && str_starts_with($cleaned, '880')) {
            return preg_match('/^8801[3-9]\d{8}$/', $cleaned) === 1;
        }

        if (strlen($cleaned) === 14 && str_starts_with($cleaned, '8801')) {
            return preg_match('/^8801[3-9]\d{8}$/', $cleaned) === 1;
        }

        return false;
    }

    /**
     * {@inheritdoc}
     */
    public function formatPhoneNumber(string $phoneNumber): string
    {
        // Remove any non-digit characters
        $cleaned = preg_replace('/[^0-9]/', '', $phoneNumber);

        // Convert to BulkSMSBD format (8801XXXXXXXXX - without plus sign)
        if (strlen($cleaned) === 11 && str_starts_with($cleaned, '01')) {
            return '88'.$cleaned; // Convert 01XXXXXXXXX to 8801XXXXXXXXX
        }

        if (strlen($cleaned) === 13 && str_starts_with($cleaned, '880')) {
            return $cleaned; // Already in correct format 8801XXXXXXXXX
        }

        if (strlen($cleaned) === 14 && str_starts_with($cleaned, '8801')) {
            return $cleaned; // Already in correct format 8801XXXXXXXXX
        }

        // If it starts with +88, remove the plus
        if (str_starts_with($cleaned, '88')) {
            return $cleaned;
        }

        return $phoneNumber; // Return original if can't format
    }
}
