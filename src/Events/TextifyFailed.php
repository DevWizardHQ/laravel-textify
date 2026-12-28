<?php

declare(strict_types=1);

namespace DevWizard\Textify\Events;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;

class TextifyFailed
{
    public function __construct(
        public readonly TextifyMessage $message,
        public readonly TextifyResponse $response,
        public readonly string $provider,
        public readonly ?\Throwable $exception = null
    ) {}

    public function __serialize(): array
    {
        return [
            'message' => $this->message,
            'response' => $this->response,
            'provider' => $this->provider,
            'exception' => $this->exception ? TextifyException::queuedCopy($this->exception, $this->provider) : null,
        ];
    }

    public function __unserialize(array $data): void
    {
        $this->message = $data['message'];
        $this->response = $data['response'];
        $this->provider = $data['provider'];
        $this->exception = $data['exception'] ?? null;
    }
}
