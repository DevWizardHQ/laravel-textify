<?php

declare(strict_types=1);

namespace DevWizard\Textify\Routing;

final readonly class SenderResolver
{
    /** @param array<string, array<string, string>> $senders */
    public function __construct(private array $senders) {}

    /** Null means: use the provider's own default. */
    public function nameFor(string|array|null $from, string $provider): ?string
    {
        if (! is_string($from)) {
            return self::clean($from[$provider] ?? null);
        }

        if (array_key_exists($from, $this->senders)) {
            return self::clean($this->senders[$from][$provider] ?? null);
        }

        return $from === '' ? null : $from;
    }

    /** The trimmed name, or null when the value cannot be one. */
    public static function clean(mixed $name): ?string
    {
        $name = is_string($name) || is_int($name) || (is_float($name) && ! is_nan($name)) ? trim((string) $name) : '';

        return $name === '' ? null : $name;
    }

    /** True when the caller asked for a per-provider name and this provider has none. */
    public function isMissing(string|array|null $from, string $provider): bool
    {
        $perProvider = is_array($from) ? $from !== [] : ($from !== null && $from !== '' && array_key_exists($from, $this->senders));

        return $perProvider && $this->nameFor($from, $provider) === null;
    }
}
