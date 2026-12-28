<?php

declare(strict_types=1);

namespace DevWizard\Textify;

use DevWizard\Textify\Channels\TextifyChannel;
use DevWizard\Textify\Commands\PruneActivitiesCommand;
use DevWizard\Textify\Commands\PublishTableCommand;
use DevWizard\Textify\Commands\RoutingStatusCommand;
use DevWizard\Textify\Commands\TextifyCommand;
use DevWizard\Textify\Contracts\TextifyManagerInterface;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\Providers\ArrayProvider;
use DevWizard\Textify\Providers\Bangladeshi\AlphaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\BulkSmsBdProvider;
use DevWizard\Textify\Providers\Bangladeshi\DhorolaSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\EsmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\MimSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\ReveSmsProvider;
use DevWizard\Textify\Providers\Bangladeshi\SasBulkSmsProvider;
use DevWizard\Textify\Providers\Global\NexmoPlaceholderProvider;
use DevWizard\Textify\Providers\Global\NexmoProvider;
use DevWizard\Textify\Providers\Global\TwilioPlaceholderProvider;
use DevWizard\Textify\Providers\Global\TwilioProvider;
use DevWizard\Textify\Providers\LogProvider;
use DevWizard\Textify\Providers\TextifyProvider;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\Notification;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class TextifyServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('textify')
            ->hasConfigFile('textify')
            ->hasMigration('create_textify_table')
            ->hasCommands([
                TextifyCommand::class,
                PublishTableCommand::class,
                PruneActivitiesCommand::class,
                RoutingStatusCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton('textify.manager', function ($app) {
            $config = $app['config']->get('textify', []);

            return new TextifyManager($config, liveConfig: true);
        });

        $this->app->singleton('textify', function ($app) {
            return new Textify($app['textify.manager']);
        });

        $this->app->alias('textify', Textify::class);
        $this->app->alias('textify.manager', TextifyManagerInterface::class);
        $this->app->alias('textify.manager', TextifyManager::class);
    }

    public function packageBooted(): void
    {
        $this->registerProviderFactories();
        $this->registerNotificationChannel();
        $this->reuseExistingMigration();
    }

    private function reuseExistingMigration(): void
    {
        if ($this->app->runningInConsole() && ($existing = PublishTableCommand::existingMigrations()) !== []) {
            $stub = $this->package->basePath('/../database/migrations/create_textify_table.php.stub');
            $this->publishes([$stub => $existing[0]], 'textify-migrations');
        }
    }

    protected function registerProviderFactories(): void
    {
        $this->app['textify.manager']->buildFromConfig(function (string $name, mixed $providerConfig): TextifyProviderInterface {
            try {
                return $this->named($this->createProvider($providerConfig), $name, $providerConfig);
            } catch (\Throwable $e) {
                throw new \RuntimeException(
                    "Failed to create SMS provider '{$name}': ".SafeLog::redact($e->getMessage()).'. Please check your configuration.',
                    0,
                    $e
                );
            }
        });
    }

    private function named(TextifyProviderInterface $provider, string $name, array $config): TextifyProviderInterface
    {
        $class = (new \ReflectionMethod($provider, 'getName'))->getDeclaringClass();

        if (! str_starts_with($class->getName(), __NAMESPACE__.'\\Providers\\')
            || $class->getName() === TextifyProvider::class
            || $provider->getName() === $name) {
            return $provider;
        }

        // These two return a literal from getName(), so only a subclass can rename them.
        $provider = match ($provider::class) {
            DhorolaSmsProvider::class => new class($config) extends DhorolaSmsProvider
            {
                public string $name = '';

                public function getName(): string
                {
                    return $this->name ?: parent::getName();
                }
            },
            BulkSmsBdProvider::class => new class($config) extends BulkSmsBdProvider
            {
                public string $name = '';

                public function getName(): string
                {
                    return $this->name ?: parent::getName();
                }
            },
            default => $provider,
        };

        if (property_exists($provider, 'name')) {
            (new \ReflectionProperty($provider, 'name'))->setValue($provider, $name);
        }

        return $provider;
    }

    /**
     * Register the Textify notification channel
     */
    protected function registerNotificationChannel(): void
    {
        if (class_exists(ChannelManager::class)) {
            Notification::extend('textify', function ($app) {
                return new TextifyChannel($app[TextifyManagerInterface::class]);
            });
        }
    }

    protected function createProvider(array $config): mixed
    {
        if (isset($config['class'])) {
            return $this->createCustomProvider($config);
        }

        $driver = $config['driver'] ?? null;

        return match ($driver) {
            'dhorola' => new DhorolaSmsProvider($config),
            'bulksmsbd' => new BulkSmsBdProvider($config),
            'mimsms' => new MimSmsProvider($config),
            'esms' => new EsmsProvider($config),
            'revesms' => new ReveSmsProvider($config),
            'sasbulksms' => new SasBulkSmsProvider($config),
            'alphasms' => new AlphaSmsProvider($config),
            'twilio' => $this->createTwilioProvider($config),
            'nexmo' => $this->createNexmoProvider($config),
            'log' => new LogProvider($config),
            'array' => new ArrayProvider($config),
            default => $this->createCustomProvider($config),
        };
    }

    /**
     * Create a custom provider instance
     */
    protected function createCustomProvider(array $config): mixed
    {
        if (! isset($config['class'])) {
            throw new \InvalidArgumentException('Custom provider requires a "class" configuration key');
        }

        $class = $config['class'];

        // If it's already an instance, validate and return it
        if (is_object($class)) {
            if (! $class instanceof TextifyProviderInterface) {
                throw new \InvalidArgumentException(
                    'Custom provider must implement TextifyProviderInterface'
                );
            }

            return $class;
        }

        // If it's a class name string, instantiate and validate it
        if (is_string($class) && class_exists($class)) {
            $instance = new $class($config);

            if (! $instance instanceof TextifyProviderInterface) {
                throw new \InvalidArgumentException(
                    "Custom provider '{$class}' must implement TextifyProviderInterface"
                );
            }

            return $instance;
        }

        throw new \InvalidArgumentException("Custom provider class '{$class}' does not exist or is not valid");
    }

    /**
     * Create Nexmo provider with dependency check
     */
    private function createNexmoProvider(array $config): NexmoProvider|NexmoPlaceholderProvider
    {
        if (! class_exists('Vonage\Client')) {
            return new NexmoPlaceholderProvider($config);
        }

        return new NexmoProvider($config);
    }

    /**
     * Create Twilio provider with dependency check
     */
    private function createTwilioProvider(array $config): TwilioProvider|TwilioPlaceholderProvider
    {
        if (! class_exists('Twilio\Rest\Client')) {
            return new TwilioPlaceholderProvider($config);
        }

        return new TwilioProvider($config);
    }
}
