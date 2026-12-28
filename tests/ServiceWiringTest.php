<?php

declare(strict_types=1);

use DevWizard\Textify\Channels\TextifyChannel;
use DevWizard\Textify\Contracts\TextifyManagerInterface;
use DevWizard\Textify\Contracts\TextifyProviderInterface;
use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Tests\Support\FakeProvider;
use DevWizard\Textify\TextifyManager;
use DevWizard\Textify\TextifyServiceProvider;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

it('migrates twice without failing', function () {
    $migration = include __DIR__.'/../database/migrations/create_textify_table.php.stub';

    $migration->up();
    $migration->up();

    expect(Schema::hasTable('textify_activities'))->toBeTrue();

    $migration->down();

    expect(Schema::hasTable('textify_activities'))->toBeFalse();
});

it('builds the configured class for a built-in driver', function (string $driver) {
    $class = new class implements TextifyProviderInterface
    {
        public function send(TextifyMessage $message): TextifyResponse
        {
            return TextifyResponse::success('own');
        }

        public function sendBulk(array $messages): array
        {
            return [];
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
            return 'own';
        }

        public function supportsCountry(string $countryCode): bool
        {
            return true;
        }

        public function validatePhoneNumber(string $phoneNumber): bool
        {
            return true;
        }

        public function formatPhoneNumber(string $phoneNumber): string
        {
            return $phoneNumber;
        }

        public function getConfig(): array
        {
            return [];
        }

        public function setConfig(array $config): void {}
    };
    $provider = new ReflectionMethod(TextifyServiceProvider::class, 'createProvider');

    $built = $provider->invoke(app()->getProvider(TextifyServiceProvider::class), ['driver' => $driver, 'class' => $class::class]);

    expect($built)->toBeInstanceOf($class::class);
})->with(['array', 'log', 'mimsms', 'twilio', 'nexmo']);

it('shares one manager however it is resolved', function () {
    $manager = app(TextifyManager::class);
    $manager->extend('shared', new FakeProvider('shared'));
    $channel = Notification::channel('textify');

    expect($manager)->toBe(app(TextifyManagerInterface::class))
        ->toBe(app('textify.manager'))
        ->toBe((new ReflectionProperty($channel, 'textify'))->getValue($channel))
        ->and($channel)->toBeInstanceOf(TextifyChannel::class)
        ->and(app('textify'))->toBe(Textify::getFacadeRoot())
        ->and(Textify::hasProvider('shared'))->toBeTrue();
});
