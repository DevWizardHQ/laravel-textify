<?php

declare(strict_types=1);

namespace DevWizard\Textify\Facades;

use DevWizard\Textify\Contracts\TextifyManagerInterface;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use Illuminate\Support\Facades\Facade;

/**
 * @method static mixed send(string|array|null $to = null, ?string $message = null, string|array|null $from = null)
 * @method static \DevWizard\Textify\DTOs\TextifyResponse sendWithFallback(string $to, string $message, string|array|null $from = null)
 * @method static TextifyManagerInterface to(string|array $contacts)
 * @method static TextifyManagerInterface message(string $message)
 * @method static TextifyManagerInterface from(string|array $from)
 * @method static TextifyManagerInterface via(string|array $driver)
 * @method static TextifyManagerInterface driver(string|array $driver)
 * @method static mixed queue(?string $queueName = null)
 * @method static TextifyManagerInterface fallback(string|array $driver)
 * @method static array getProviders()
 * @method static bool hasProvider(string $name)
 * @method static TextifyProviderInterface getProvider(string $name)
 * @method static TextifyProviderInterface getDriver(?string $name = null)
 * @method static float getBalance(?string $provider = null)
 * @method static TextifyManagerInterface reset()
 *
 * @see \DevWizard\Textify\Textify
 */
class Textify extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'textify';
    }
}
