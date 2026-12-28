<?php

declare(strict_types=1);

namespace DevWizard\Textify;

use DevWizard\Textify\Contracts\TextifyManagerInterface;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Jobs\SendTextifyJob;
use DevWizard\Textify\Routing\CircuitBreaker;
use DevWizard\Textify\Routing\FailureReason;
use DevWizard\Textify\Routing\ProviderRouter;
use DevWizard\Textify\Routing\RoutingConfig;
use DevWizard\Textify\Routing\SenderResolver;
use DevWizard\Textify\Support\SafeLog;

/**
 * TextifyManager - Core SMS management class
 *
 * This class provides the main SMS sending functionality with support for multiple providers,
 * fallback mechanisms, fluent interface, and queue integration. It serves as the central
 * orchestrator for all SMS operations in the Laravel Textify package.
 *
 * Features:
 * - Multi-provider SMS sending
 * - Automatic fallback system
 * - Fluent interface for clean code
 * - Queue integration for background processing
 * - Bulk SMS support
 * - Provider-specific configurations
 */
class TextifyManager implements TextifyManagerInterface
{
    /**
     * Registered SMS providers
     *
     * @var array<string, TextifyProviderInterface|\Closure>
     */
    protected array $providers = [];

    private ?\Closure $configFactory = null;

    /** @var array<string, array{mixed, TextifyProviderInterface}> */
    private array $built = [];

    /** @var ?list<string> */
    protected ?array $viaProviders = null;

    /** @var ?list<string> */
    protected ?array $fallbackProviders = null;

    /**
     * Configuration array
     */
    protected array $config;

    /**
     * Prepared contact data for fluent interface
     */
    protected string|array|null $preparedContacts = null;

    /**
     * Prepared message text for fluent interface
     */
    protected ?string $preparedMessage = null;

    /**
     * Prepared sender ID for fluent interface
     */
    protected string|array|null $preparedFrom = null;

    /**
     * Create a new TextifyManager instance
     *
     * @param  array  $config  Configuration array containing provider settings
     */
    public function __construct(array $config = [], protected bool $liveConfig = false)
    {
        $this->config = $config;
    }

    public function routingConfig(): RoutingConfig
    {
        return RoutingConfig::fromArray($this->config(), $this->getProviders());
    }

    public function router(): ProviderRouter
    {
        $config = $this->routingConfig();

        return new ProviderRouter(
            $config,
            new CircuitBreaker($config->cacheStore, $config->breakerEnabled, $config->breakerThreshold, $config->breakerCooldown),
            new SenderResolver($config->senders),
            fn (string $name) => $this->getDriver($name),
        );
    }

    protected function config(): array
    {
        return $this->liveConfig ? (array) config('textify', []) : $this->config;
    }

    /**
     * Register an SMS provider or provider factory
     *
     * This method allows registering either a provider instance or a closure that
     * returns a provider instance (factory pattern). Factories are useful for
     * lazy loading providers and dependency injection.
     *
     * @param  string  $name  Provider name identifier
     * @param  TextifyProviderInterface|\Closure  $provider  Provider instance or factory
     */
    public function extend(string $name, TextifyProviderInterface|\Closure $provider): self
    {
        $this->providers[$name] = $provider;

        return $this;
    }

    /**
     * @internal
     *
     * @param  \Closure(string, mixed): TextifyProviderInterface  $factory
     */
    public function buildFromConfig(\Closure $factory): void
    {
        $this->configFactory = $factory;
        $this->providers = array_diff_key($this->providers, $this->configuredProviders());
    }

    /** @return array<mixed> */
    private function configuredProviders(): array
    {
        $providers = $this->configFactory === null ? [] : ($this->config()['providers'] ?? null);

        return is_array($providers) ? $providers : [];
    }

    private function fromConfig(string $name): TextifyProviderInterface
    {
        $entry = $this->configuredProviders()[$name];

        if (! isset($this->built[$name]) || $this->built[$name][0] !== $entry) {
            $this->built[$name] = [$entry, ($this->configFactory)($name, $entry)];
        }

        return $this->built[$name][1];
    }

    /**
     * {@inheritdoc}
     */
    public function send(string|array|null $to = null, ?string $message = null, string|array|null $from = null): mixed
    {
        $contacts = $to ?? $this->preparedContacts;
        $messageText = $message ?? $this->preparedMessage;
        $sender = $this->sender($from) ?? $this->preparedFrom;

        if ($contacts === null) {
            throw new TextifyException('No contacts specified. Use to() method or provide contacts in send().');
        }

        if (is_array($contacts)) {
            $contacts = $this->checkedContacts($contacts);
        }

        if ($messageText === null && ! $this->isStructuredArray($contacts)) {
            throw new TextifyException('No message specified. Use message() method or provide message in send().');
        }

        $this->reset();

        return $this->processSend($contacts, $messageText, $sender);
    }

    /**
     * {@inheritdoc}
     */
    public function to(string|array $contacts): self
    {
        $clone = clone $this;
        $clone->preparedContacts = $contacts;

        return $clone;
    }

    /**
     * {@inheritdoc}
     */
    public function message(string $message): self
    {
        $clone = clone $this;
        $clone->preparedMessage = $message;

        return $clone;
    }

    /**
     * {@inheritdoc}
     */
    public function from(string|array $from): self
    {
        $clone = clone $this;
        $clone->preparedFrom = $this->sender($from);

        return $clone;
    }

    /**
     * {@inheritdoc}
     */
    public function reset(): self
    {
        $this->preparedContacts = null;
        $this->preparedMessage = null;
        $this->preparedFrom = null;

        return $this;
    }

    protected function sender(string|array|null $from): string|array|null
    {
        if (is_array($from)) {
            return $from ?: null;
        }

        return trim($from ?? '') === '' ? null : $from;
    }

    /**
     * Process different types of send operations
     */
    protected function processSend(string|array $contacts, ?string $message, string|array|null $from): mixed
    {
        if (is_string($contacts)) {
            return $this->sendOne($this->router(), $contacts, $message, $from);
        }

        if ($this->isStructuredArray($contacts)) {
            return $this->sendStructuredArray($contacts, $this->router(), $from);
        }

        if ($message !== null) {
            return $this->sendToMultiple($contacts, $message, $this->router(), $from);
        }

        throw new TextifyException('Invalid array format. Provide structured array with to/message or simple array with message parameter.');
    }

    protected function sendOne(ProviderRouter $router, string $to, string $message, string|array|null $from, array $metadata = []): TextifyResponse
    {
        return $router->send($to, $message, $from, $this->viaProviders, $this->fallbackProviders, $metadata);
    }

    private function sendInBulk(bool $started, ProviderRouter $router, string $to, string $message, string|array|null $from, array $metadata = []): TextifyResponse
    {
        try {
            return $this->sendOne($router, $to, $message, $from, $metadata);
        } catch (\Throwable $exception) {
            if (! $started) {
                throw $exception;
            }

            $reason = FailureReason::fromThrowable($exception);
            SafeLog::write('error', 'Textify could not send one message of a bulk send', [
                'exception' => $exception::class,
                'failure_reason' => $reason->value,
            ]);
            $response = TextifyResponse::failed(
                errorMessage: SafeLog::redact($exception->getMessage(), $message),
                errorCode: $reason->errorCode(),
                failureReason: $reason->value
            );
            $routed = ProviderRouter::failureFor($exception);

            return $routed === null ? $response : $response->withRouting($routed->getProvider(), $routed->getAttempts());
        }
    }

    /**
     * Check if array contains structured messages with 'to' and 'message' keys
     */
    protected function isStructuredArray(mixed $data): bool
    {
        if (! is_array($data) || empty($data)) {
            return false;
        }

        $firstElement = reset($data);

        return is_array($firstElement) && isset($firstElement['to']) && isset($firstElement['message']);
    }

    private function checkedContacts(array $contacts): array
    {
        if (array_key_exists('to', $contacts)) {
            throw new TextifyException("Wrap a single message in a list of messages: [['to' => ..., 'message' => ...]].");
        }

        $structured = $this->isStructuredArray($contacts);
        $position = 0;

        foreach ($contacts as $key => $item) {
            $position++;
            $contacts[$key] = ($structured ? $this->checkedMessage($item) : $this->text($item))
                ?? throw new TextifyException("Nothing was sent: item {$position} of the list is not valid.");
        }

        return $contacts;
    }

    private function checkedMessage(mixed $item): ?array
    {
        if (! is_array($item)) {
            return null;
        }

        $to = $this->text($item['to'] ?? null);
        $message = $this->text($item['message'] ?? null);
        $from = is_int($item['from'] ?? null) ? (string) $item['from'] : ($item['from'] ?? null);

        if ($to === null || $message === null || ! is_array($item['metadata'] ?? [])) {
            return null;
        }

        if ($from !== null && ! is_string($from) && ! is_array($from)) {
            return null;
        }

        return ['to' => $to, 'message' => $message, 'from' => $from] + $item;
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /**
     * Send structured array of messages
     */
    protected function sendStructuredArray(array $messages, ProviderRouter $router, string|array|null $from = null): array
    {
        $responses = [];
        foreach ($messages as $messageData) {
            $responses[] = $this->sendInBulk(
                $responses !== [],
                $router,
                $messageData['to'],
                $messageData['message'],
                $this->sender($messageData['from'] ?? null) ?? $from,
                $messageData['metadata'] ?? []
            );
        }

        return $responses;
    }

    /**
     * Send same message to multiple phone numbers
     */
    protected function sendToMultiple(array $phoneNumbers, string $message, ProviderRouter $router, string|array|null $from): array
    {
        $responses = [];
        foreach ($phoneNumbers as $phoneNumber) {
            $responses[] = $this->sendInBulk($responses !== [], $router, $phoneNumber, $message, $from);
        }

        return $responses;
    }

    /**
     * {@inheritdoc}
     */
    public function via(string|array $driver): self
    {
        $names = RoutingConfig::names($driver);
        $known = array_values(array_filter($names, $this->hasProvider(...)));

        if ($known === []) {
            throw TextifyException::providerNotFound(implode(', ', $names));
        }

        $this->warnUnknown('via', array_diff($names, $known));

        $clone = clone $this;
        $clone->viaProviders = $known;

        return $clone;
    }

    /**
     * Alias for via() method for Laravel Manager pattern compatibility
     */
    public function driver(string|array $driver): self
    {
        return $this->via($driver);
    }

    protected function warnUnknown(string $method, array $names): void
    {
        if ($names !== []) {
            SafeLog::write('warning', "Textify {$method}() ignores unknown providers", ['providers' => array_values($names)]);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function queue(?string $queueName = null): mixed
    {
        if ($this->preparedContacts === null) {
            throw new TextifyException('No contacts prepared for queue. Use to() method first.');
        }

        $contacts = is_array($this->preparedContacts)
            ? $this->checkedContacts($this->preparedContacts)
            : $this->preparedContacts;

        if ($this->preparedMessage === null && ! $this->isStructuredArray($contacts)) {
            throw new TextifyException('No message prepared for queue. Use message() method first.');
        }

        if (is_string($contacts)) {
            return $this->dispatchQueuedMessage(
                $contacts,
                $this->preparedMessage,
                $this->preparedFrom,
                [],
                $queueName,
                0
            );
        }

        $jobs = [];

        if ($this->isStructuredArray($contacts)) {
            foreach ($contacts as $messageData) {
                $jobs[] = $this->dispatchQueuedMessage(
                    $messageData['to'],
                    $messageData['message'],
                    $this->sender($messageData['from'] ?? null) ?? $this->preparedFrom,
                    $messageData['metadata'] ?? [],
                    $queueName,
                    count($jobs)
                );
            }
        } else {
            foreach ($contacts as $phoneNumber) {
                $jobs[] = $this->dispatchQueuedMessage(
                    $phoneNumber,
                    $this->preparedMessage,
                    $this->preparedFrom,
                    [],
                    $queueName,
                    count($jobs)
                );
            }
        }

        return $jobs;
    }

    protected function dispatchQueuedMessage(string $to, string $message, string|array|null $from, array $metadata, ?string $queueName, int $position): mixed
    {
        $balanced = $this->viaProviders === null && $this->liveConfig;
        $fallbacks = $this->fallbackProviders;
        $names = $this->viaProviders;

        if ($names === null) {
            $config = $this->routingConfig();
            $real = fn (string $name): bool => ! $config->isLocal($name);
            $reserve = $this->liveConfig ? $config->reserve : $this->configuredNames('fallback');
            $names = $config->active ?: array_values(array_filter($fallbacks ?? $reserve, $real));

            if ($names === [] && [...$this->configuredNames('default'), ...$this->configuredNames('fallback')] !== []) {
                throw $this->router()->emptyPool($fallbacks);
            }

            if (! $this->liveConfig && $names !== []) {
                $fallbacks ??= array_values(array_filter($reserve, $real));
            }
        }

        $job = new SendTextifyJob(
            TextifyMessage::create($to, $message, is_array($from) ? null : $from, $metadata),
            implode(',', $names) ?: 'default'
        );
        $job->sender = is_array($from) ? $from : null;
        $job->fallbacks = $fallbacks;
        $job->balanced = $balanced;

        if ($queueName) {
            $job->onQueue($queueName);
        }

        $cooldown = (int) ($this->config()['queue']['cooldown'] ?? 0);

        if ($cooldown > 0 && $position > 0) {
            $job->delay((int) ($job->delay ?? 0) + $position * $cooldown);
        }

        return dispatch($job);
    }

    /** @return list<string> */
    private function configuredNames(string $key): array
    {
        $value = $this->config()[$key] ?? null;

        return is_string($value) || is_array($value) ? RoutingConfig::names($value) : [];
    }

    protected function firstProvider(): ?string
    {
        return $this->viaProviders[0] ?? $this->routingConfig()->active[0] ?? null;
    }

    /**
     * {@inheritdoc}
     */
    public function getDriver(?string $name = null): TextifyProviderInterface
    {
        $name = $name ?: $this->firstProvider();

        if (! $name) {
            throw TextifyException::providerNotFound('No default provider configured');
        }

        if (! isset($this->providers[$name])) {
            return array_key_exists($name, $this->configuredProviders())
                ? $this->fromConfig($name)
                : throw TextifyException::providerNotFound($name);
        }

        $provider = $this->providers[$name];

        // If it's a closure (factory), call it to create the provider instance
        if ($provider instanceof \Closure) {
            $provider = $provider();
            // Cache the resolved provider
            $this->providers[$name] = $provider;
        }

        return $provider;
    }

    /**
     * {@inheritdoc}
     */
    public function fallback(string|array $driver): self
    {
        $names = RoutingConfig::names($driver);
        $known = array_values(array_filter($names, $this->hasProvider(...)));
        $this->warnUnknown('fallback', array_diff($names, $known));

        $clone = clone $this;

        if ($names === [] || $known !== []) {
            $clone->fallbackProviders = $known;
        }

        return $clone;
    }

    public function sendWithFallback(string $to, string $message, string|array|null $from = null): TextifyResponse
    {
        return $this->send($to, $message, $from);
    }

    /**
     * Determine if fallback should be used based on response
     */
    protected function shouldUseFallback(TextifyResponse $response): bool
    {
        $config = $this->routingConfig();

        return FailureReason::fromResponse($response)
            ?->allowsNextProvider($config->fallbackOnTimeout, $config->fallbackOnServerError) ?? false;
    }

    /**
     * Get all registered providers
     */
    public function getProviders(): array
    {
        $names = [...array_keys($this->providers), ...array_keys($this->configuredProviders())];

        return array_values(array_unique(array_map(strval(...), $names)));
    }

    /**
     * Check if provider exists
     */
    public function hasProvider(string $name): bool
    {
        return isset($this->providers[$name]) || array_key_exists($name, $this->configuredProviders());
    }

    /**
     * Get provider instance
     */
    public function getProvider(string $name): TextifyProviderInterface
    {
        return $this->getDriver($name);
    }

    /**
     * Get account balance from the default or specified provider
     */
    public function getBalance(?string $provider = null): float
    {
        $driverName = $provider ?? $this->firstProvider();

        if (! $driverName) {
            throw new TextifyException('No provider specified and no default provider configured');
        }

        try {
            $driver = $this->getDriver($driverName);

            return $driver->getBalance();
        } catch (\Exception $e) {
            throw new TextifyException(
                "Failed to get balance from provider '{$driverName}': ".SafeLog::redact($e->getMessage()),
                0,
                $e
            );
        }
    }
}
