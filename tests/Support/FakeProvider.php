<?php

declare(strict_types=1);

namespace DevWizard\Textify\Tests\Support;

use Closure;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;

final class FakeProvider implements TextifyProviderInterface
{
    /** @var list<TextifyMessage> */
    public array $sent = [];

    /** @param list<TextifyResponse|\Throwable|Closure> $replies */
    public function __construct(
        private string $name,
        private array $replies = [],
        private array $config = [],
        private ?Closure $accepts = null,
    ) {}

    public function send(TextifyMessage $message): TextifyResponse
    {
        $this->sent[] = $message;
        $reply = array_shift($this->replies) ?? TextifyResponse::success($this->name.'-'.count($this->sent));

        if ($reply instanceof \Throwable) {
            throw $reply;
        }

        return $reply instanceof Closure ? $reply($message) : $reply;
    }

    public function sendBulk(array $messages): array
    {
        return array_map($this->send(...), $messages);
    }

    public function getDeliveryStatus(string $messageId): string
    {
        return 'unknown';
    }

    public function getBalance(): float
    {
        return 0.0;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function supportsCountry(string $countryCode): bool
    {
        return true;
    }

    public function validatePhoneNumber(string $phoneNumber): bool
    {
        return $this->accepts === null || ($this->accepts)($phoneNumber);
    }

    public function formatPhoneNumber(string $phoneNumber): string
    {
        return $phoneNumber;
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    public function setConfig(array $config): void
    {
        $this->config = array_merge($this->config, $config);
    }
}
