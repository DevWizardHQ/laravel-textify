<?php

declare(strict_types=1);

namespace DevWizard\Textify\Notifications;

/**
 * Textify Message for Notifications
 *
 * This class represents an SMS message data structure for Laravel notifications.
 * It provides a convenient way to structure SMS data in notification classes.
 */
class TextifyMessage
{
    public function __construct(
        public readonly string $message,
        public readonly string|array|null $from = null,
        public readonly string|array|null $driver = null,
        public readonly array $metadata = []
    ) {}

    /**
     * Create a new Textify message instance
     *
     * @param  string  $message  The SMS message content
     * @param  string|array<string, string>|null  $from  Sender ID, or a map of provider => sender ID (optional)
     * @param  string|list<string>|null  $driver  SMS provider or providers to use (optional)
     * @param  array  $metadata  Additional metadata (optional)
     */
    public static function create(
        string $message,
        string|array|null $from = null,
        string|array|null $driver = null,
        array $metadata = []
    ): self {
        return new self($message, $from, $driver, $metadata);
    }

    /**
     * Set the SMS message content
     */
    public function message(string $message): self
    {
        return new self($message, $this->from, $this->driver, $this->metadata);
    }

    /**
     * Set the sender ID
     */
    public function from(string|array $from): self
    {
        return new self($this->message, $from, $this->driver, $this->metadata);
    }

    /**
     * Set the SMS provider/driver
     */
    public function driver(string|array $driver): self
    {
        return new self($this->message, $this->from, $driver, $this->metadata);
    }

    /**
     * Set metadata
     */
    public function metadata(array $metadata): self
    {
        return new self($this->message, $this->from, $this->driver, $metadata);
    }

    /**
     * Get the message content
     */
    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * Get the sender ID
     */
    public function getFrom(): string|array|null
    {
        return $this->from;
    }

    /**
     * Get the driver/provider
     */
    public function getDriver(): string|array|null
    {
        return $this->driver;
    }

    /**
     * Get the metadata
     */
    public function getMetadata(): array
    {
        return $this->metadata;
    }

    /**
     * Convert to array
     */
    public function toArray(): array
    {
        return [
            'message' => $this->message,
            'from' => $this->from,
            'driver' => $this->driver,
            'metadata' => $this->metadata,
        ];
    }
}
