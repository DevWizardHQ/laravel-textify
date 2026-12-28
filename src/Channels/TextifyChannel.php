<?php

declare(strict_types=1);

namespace DevWizard\Textify\Channels;

use DevWizard\Textify\Contracts\TextifyManagerInterface;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Routing\RoutingConfig;
use DevWizard\Textify\Support\SafeLog;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;

/**
 * Textify Notification Channel
 *
 * This channel allows Laravel notifications to be sent as SMS messages through
 * the Textify package, integrating with all supported SMS providers.
 *
 * Usage:
 * - Add 'textify' to the via() method in your notification
 * - Implement toTextify() method in your notification
 * - Ensure the notifiable has one of these methods/attributes for phone number:
 *   1. routeNotificationForTextify() method (most specific)
 *   2. getTextifyPhoneNumber() method (custom dynamic method)
 *   3. Common attributes: phone_number, phone, phn, mobile, cell, mobile_number
 */
class TextifyChannel
{
    public function __construct(
        protected TextifyManagerInterface $textify
    ) {}

    /**
     * Send the given notification
     *
     * @param  mixed  $notifiable  The notifiable entity (User, etc.)
     * @param  Notification  $notification  The notification instance
     *
     * @throws TextifyException
     */
    public function send($notifiable, Notification $notification): ?TextifyResponse
    {
        // Get the SMS data from the notification first to avoid unnecessary phone number lookup
        if (! method_exists($notification, 'toTextify')) {
            throw new TextifyException(
                'Notification must implement toTextify() method to use the Textify channel.'
            );
        }

        /** @var mixed $textifyData */
        $textifyData = $notification->toTextify($notifiable);

        if (! $textifyData && $textifyData !== '0') {
            return null;
        }

        // Get the phone number from the notifiable
        $phoneNumber = $this->getPhoneNumber($notifiable, $notification);

        if (! $phoneNumber) {
            if ($this->hasRouteMethod($notifiable)) {
                return null;
            }

            throw new TextifyException(
                'Unable to determine phone number for notification. '.
                    'Implement routeNotificationForTextify() or getTextifyPhoneNumber() method, or ensure phone_number attribute exists.'
            );
        }

        // Prepare the SMS data
        $message = $this->getMessage($textifyData);
        if ($message === null || trim($message) === '') {
            throw new TextifyException('SMS message is required for Textify notifications.');
        }

        $from = $this->getFrom($textifyData);
        $driver = $this->getDriver($textifyData);

        // Send the SMS
        $textifyInstance = $this->textify;

        if (RoutingConfig::names($driver) !== []) {
            $textifyInstance = $textifyInstance->via($driver);
        } elseif (app()->environment('testing')) {
            // For testing, ensure we use the array driver if no driver is specified
            $textifyInstance = $textifyInstance->via('array');
        }

        if ($from) {
            $textifyInstance = $textifyInstance->from($from);
        }

        $metadata = $this->getMetadata($textifyData);

        $response = $metadata === []
            ? $textifyInstance->send($phoneNumber, $message)
            : $textifyInstance->send([['to' => $phoneNumber, 'message' => $message, 'metadata' => $metadata]])[0];

        if ($response->isFailed()) {
            $this->reportFailure($notifiable, $notification, $response);
        }

        return $response;
    }

    private function reportFailure(mixed $notifiable, Notification $notification, TextifyResponse $response): void
    {
        try {
            event(new NotificationFailed($notifiable, $notification, 'textify', ['response' => $response]));
        } catch (\Throwable $exception) {
            // A throw here would retry a queued notification and could send the SMS twice.
            SafeLog::write('error', 'Textify NotificationFailed listener threw', [
                'exception' => $exception::class,
            ]);
        }
    }

    /**
     * Get the phone number for the notifiable
     *
     * @param  mixed  $notifiable
     */
    protected function getPhoneNumber($notifiable, Notification $notification): ?string
    {
        if ($this->hasRouteMethod($notifiable)) {
            $phoneNumber = match (true) {
                $notifiable instanceof AnonymousNotifiable => $notifiable->routeNotificationFor('textify'),
                method_exists($notifiable, 'routeNotificationForTextify') => $notifiable->routeNotificationForTextify($notification),
                default => $notifiable->getTextifyPhoneNumber(),
            };

            return empty($phoneNumber) ? null : $this->stringify($phoneNumber);
        }

        // Try common phone number attributes (ordered by priority)
        $phoneAttributes = ['phone_number', 'phone', 'mobile', 'phn', 'mobile_number', 'cell'];

        foreach ($phoneAttributes as $attribute) {
            if (isset($notifiable->{$attribute}) && ! empty($notifiable->{$attribute})) {
                return $this->stringify($notifiable->{$attribute});
            }
        }

        return null;
    }

    private function hasRouteMethod(mixed $notifiable): bool
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return array_key_exists('textify', $notifiable->routes);
        }

        return method_exists($notifiable, 'routeNotificationForTextify') || method_exists($notifiable, 'getTextifyPhoneNumber');
    }

    private function stringify(mixed $phoneNumber): mixed
    {
        return is_scalar($phoneNumber) ? (string) $phoneNumber : $phoneNumber;
    }

    /**
     * Get the message from the notification data
     *
     * @param  mixed  $textifyData
     */
    protected function getMessage($textifyData): ?string
    {
        if (is_string($textifyData)) {
            return $textifyData;
        }

        if (is_array($textifyData)) {
            return $textifyData['message'] ?? $textifyData['body'] ?? $textifyData['content'] ?? null;
        }

        if (is_object($textifyData) && method_exists($textifyData, 'getMessage')) {
            return $textifyData->getMessage();
        }

        if (is_object($textifyData) && isset($textifyData->message)) {
            return $textifyData->message;
        }

        return null;
    }

    /**
     * Get the sender ID from the notification data
     *
     * @param  mixed  $textifyData
     */
    protected function getFrom($textifyData): string|array|null
    {
        if (is_array($textifyData)) {
            return $textifyData['from'] ?? $textifyData['sender'] ?? $textifyData['sender_id'] ?? null;
        }

        if (is_object($textifyData)) {
            if (method_exists($textifyData, 'getFrom')) {
                return $textifyData->getFrom();
            }

            return $textifyData->from ?? $textifyData->sender ?? $textifyData->sender_id ?? null;
        }

        return null;
    }

    /**
     * Get the SMS driver/provider from the notification data
     *
     * @param  mixed  $textifyData
     */
    protected function getDriver($textifyData): string|array|null
    {
        if (is_array($textifyData)) {
            return $textifyData['driver'] ?? $textifyData['provider'] ?? $textifyData['via'] ?? null;
        }

        if (is_object($textifyData)) {
            if (method_exists($textifyData, 'getDriver')) {
                return $textifyData->getDriver();
            }

            return $textifyData->driver ?? $textifyData->provider ?? $textifyData->via ?? null;
        }

        return null;
    }

    protected function getMetadata(mixed $textifyData): array
    {
        $metadata = match (true) {
            is_array($textifyData) => $textifyData['metadata'] ?? [],
            is_object($textifyData) && method_exists($textifyData, 'getMetadata')
                && (new \ReflectionMethod($textifyData, 'getMetadata'))->isPublic() => $textifyData->getMetadata(),
            is_object($textifyData) => $textifyData->metadata ?? [],
            default => [],
        };

        return is_array($metadata) ? $metadata : [];
    }
}
