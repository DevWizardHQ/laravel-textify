<?php

declare(strict_types=1);

namespace DevWizard\Textify\Exceptions;

use DevWizard\Textify\Support\SafeLog;
use Exception;

class TextifyException extends Exception
{
    protected string $provider;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, string $provider = '')
    {
        parent::__construct($message, $code, $previous);
        $this->provider = $provider;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public static function queuedCopy(\Throwable $exception, string $provider): self
    {
        $code = $exception->getCode();
        $copy = new self(SafeLog::redact($exception->getMessage()), is_int($code) ? $code : 0, null, $provider);

        // The trace of either exception can hold closures or streams, which cannot be serialized.
        foreach (['trace' => [], 'file' => $exception->getFile(), 'line' => $exception->getLine()] as $name => $value) {
            (new \ReflectionProperty(Exception::class, $name))->setValue($copy, $value);
        }

        return $copy;
    }

    public static function providerNotFound(string $provider): self
    {
        return new self("Textify provider '{$provider}' not found.", 0, null, $provider);
    }

    public static function configurationMissing(string $key, string $provider): self
    {
        return new self("Missing configuration key '{$key}' for provider '{$provider}'.", 0, null, $provider);
    }

    public static function providerError(string $message, string $provider, ?\Throwable $previous = null): self
    {
        return new self($message, 0, $previous, $provider);
    }
}
