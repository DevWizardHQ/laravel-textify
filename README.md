# Laravel Textify 📱

[![Latest Version on Packagist](https://img.shields.io/packagist/v/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/devwizardhq/laravel-textify/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/devwizardhq/laravel-textify/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/devwizardhq/laravel-textify/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/devwizardhq/laravel-textify/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)
[![License](https://img.shields.io/packagist/l/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)

A powerful and enterprise-ready SMS package for Laravel applications supporting **8+ SMS providers** including Bangladeshi and international gateways. Built for PHP 8.3+ and Laravel 12 or 13, with queue integration, provider routing and fallback, comprehensive activity tracking, and an intuitive fluent API.

**Perfect for Laravel developers who need reliable SMS functionality with multiple provider support and enterprise-grade features.**

## ✨ Features

-   🚀 **Multiple SMS Providers**: Support for 8+ SMS gateways with unified API
-   🇧🇩 **Bangladeshi SMS Providers**: DhorolaSMS, BulkSMSBD, MimSMS, eSMS, REVE SMS, SAS Bulk SMS, Alpha SMS
-   🌍 **International SMS Providers**: Twilio, Nexmo (Vonage) with optional SDK installation
-   🔄 **Provider Routing**: Load balancing, several backup providers, a circuit breaker and per-provider sender names
-   📊 **Comprehensive Activity Tracking**: Database and file-based logging with audit trails
-   ⚡ **Laravel Queue Integration**: Background SMS processing for improved performance
-   🔔 **Laravel Notifications**: Native notification channel support with `toTextify()` method
-   🎯 **Fluent API**: Intuitive and chainable methods for developer-friendly experience
-   📱 **Smart Phone Number Validation**: Automatic formatting and validation for multiple countries
-   🎨 **Event-Driven Architecture**: Listen to SMS lifecycle events (sending, sent, failed)
-   ⚙️ **Highly Configurable**: Flexible configuration with environment variable support
-   🛡️ **Production Ready**: Built with enterprise-grade error handling and logging
-   🔧 **Extensible**: Easy custom provider integration

## Table of Contents

-   [📡 Supported SMS Providers](#-supported-sms-providers)
-   [📦 Installation](#-installation)
-   [Configuration](#configuration)
-   [🚀 Quick Start](#-quick-start)
-   [🔔 Laravel Notifications](#-laravel-notifications)
-   [📋 Provider-Specific Usage](#-provider-specific-usage)
-   [📚 API Reference](#-api-reference)
-   [🔧 Advanced Usage](#-advanced-usage)
-   [Provider Routing](#provider-routing)
-   [Testing](#testing)
-   [Upgrading from v1](UPGRADING.md)
-   [Contributing](#contributing)

## 📡 Supported SMS Providers

### 🇧🇩 Bangladeshi Providers

| Provider       | Features                                         | Status   | Methods                  |
| -------------- | ------------------------------------------------ | -------- | ------------------------ |
| **DhorolaSMS** | GET API, Status tracking, SSL support            | ✅ Ready | `send()`, `getBalance()` |
| **BulkSMSBD**  | GET/POST API, Bulk sending, Plain text response  | ✅ Ready | `send()`, `getBalance()` |
| **MimSMS**     | Transactional/Promotional, Campaign support      | ✅ Ready | `send()`, `getBalance()` |
| **eSMS**       | Enterprise API, Bearer token auth, Cost tracking | ✅ Ready | `send()`                 |
| **REVE SMS**   | Premium gateway, Balance check, Multi-endpoint   | ✅ Ready | `send()`, `getBalance()` |
| **SAS Bulk SMS** | REVE-based gateway, Delivery status | ✅ Ready | `send()`, `getDeliveryStatus()` |
| **Alpha SMS**  | Dual format support, Balance check, SSL/Non-SSL  | ✅ Ready | `send()`, `getBalance()` |

### 🌍 International Providers

| Provider           | Features                                   | Status   | Installation                     | Methods                 |
| ------------------ | ------------------------------------------ | -------- | -------------------------------- | ----------------------- |
| **Twilio**         | Global leader, Advanced features, Webhooks | ✅ Ready | `composer require twilio/sdk`    | `send()`, Advanced APIs |
| **Nexmo (Vonage)** | International coverage, Client tracking    | ✅ Ready | `composer require vonage/client` | `send()`, Analytics     |

### 🛠️ Development & Testing Providers

| Provider           | Purpose             | Features                   |
| ------------------ | ------------------- | -------------------------- |
| **Log Provider**   | Development testing | Logs SMS to Laravel logs   |
| **Array Provider** | Unit testing        | Stores SMS in memory array |

> **Note**: International providers require additional SDK installation for full functionality. Development providers are included for testing purposes.

## 📦 Installation

Install the package via Composer:

```bash
composer require devwizardhq/laravel-textify
```

### 🔧 Laravel Auto-Discovery

Laravel will automatically register the service provider and facade. No additional configuration required!

### 📄 Publish Configuration

Publish the configuration file:

```bash
php artisan vendor:publish --provider="DevWizard\Textify\TextifyServiceProvider" --tag="textify-config"
```

### 🗄️ Optional: Database Activity Tracking

If you want to track SMS activities in your database:

```bash
php artisan textify:table
php artisan migrate
```

### 📋 Requirements

-   **PHP**: 8.3 or higher
-   **Laravel**: 12.0 or 13.0
-   **Extensions**: cURL, JSON

## Configuration

### Timeout Configuration

Laravel Textify supports two types of timeout configurations for all SMS providers:

- **`timeout`**: Maximum time (in seconds) to wait for a response from the API (default: 30s)
- **`connect_timeout`**: Maximum time (in seconds) to wait for connection establishment (default: 10s)

These settings help ensure reliable SMS delivery by preventing indefinite waits when providers are slow or unreachable.

### Environment Variables

The smallest working setup is one provider and its keys:

```env
TEXTIFY_PROVIDER=mimsms
MIMSMS_USERNAME=your_username
MIMSMS_APIKEY=your_api_key
MIMSMS_SENDER_ID=your_sender_id
```

All keys are below. Where a value is shown after `=`, it is the default, except for `your_...` placeholders.
Copy only the lines you need.

```env
# ===== PROVIDER ROUTING (see "Provider Routing") =====
TEXTIFY_PROVIDER=log                      # one name, or a list: mimsms,revesms
# TEXTIFY_FALLBACK_PROVIDER=              # backups, used after every provider above
TEXTIFY_FALLBACK_ON_TIMEOUT=false         # true can send the SMS twice
TEXTIFY_FALLBACK_ON_SERVER_ERROR=true     # HTTP 5xx (not 504) moves to the next provider
TEXTIFY_STRATEGY=round_robin              # round_robin | weighted | failover
# TEXTIFY_WEIGHTS=                        # mimsms:70,revesms:30
TEXTIFY_STRICT_VIA=false
TEXTIFY_ROUTING_MAX_SECONDS=55
# TEXTIFY_CACHE_STORE=                    # empty = app default cache store
TEXTIFY_CIRCUIT_BREAKER=true
TEXTIFY_CIRCUIT_BREAKER_THRESHOLD=3
TEXTIFY_CIRCUIT_BREAKER_COOLDOWN=60
TEXTIFY_MISSING_SENDER=default            # default | skip

# ===== BANGLADESHI PROVIDERS =====

# DhorolaSMS
DHOROLA_API_KEY=your_api_key
DHOROLA_SENDER_ID=your_sender_id
DHOROLA_BASE_URI=https://api.dhorolasms.net
DHOROLA_TIMEOUT=30
DHOROLA_CONNECT_TIMEOUT=10
DHOROLA_VERIFY_SSL=true

# BulkSMSBD
BULKSMSBD_API_KEY=your_api_key
BULKSMSBD_SENDER_ID=your_sender_id
BULKSMSBD_BASE_URI=https://bulksmsbd.net
BULKSMSBD_TIMEOUT=30
BULKSMSBD_CONNECT_TIMEOUT=10
BULKSMSBD_VERIFY_SSL=true

# MimSMS
MIMSMS_USERNAME=your_username
MIMSMS_APIKEY=your_api_key
MIMSMS_SENDER_ID=your_sender_id
MIMSMS_TRANSACTION_TYPE=T                 # T=Transactional, P=Promotional, D=Dynamic
# MIMSMS_CAMPAIGN_ID=
MIMSMS_BASE_URI=https://api.mimsms.com
MIMSMS_TIMEOUT=30
MIMSMS_CONNECT_TIMEOUT=10
MIMSMS_VERIFY_SSL=true

# eSMS
ESMS_API_TOKEN=your_api_token
ESMS_SENDER_ID=your_sender_id
ESMS_BASE_URI=https://login.esms.com.bd
ESMS_TIMEOUT=30
ESMS_CONNECT_TIMEOUT=10
ESMS_VERIFY_SSL=true

# REVE SMS (the default address is plain http, see the warning below)
REVESMS_APIKEY=your_api_key
REVESMS_SECRETKEY=your_secret_key
REVESMS_CLIENT_ID=your_client_id
REVESMS_SENDER_ID=your_sender_id
REVESMS_BASE_URI=http://apismpp.revesms.com
REVESMS_BALANCE_URI=http://apismpp.revesms.com
REVESMS_TIMEOUT=30
REVESMS_CONNECT_TIMEOUT=10
REVESMS_VERIFY_SSL=true

# SAS Bulk SMS (https uses port 3050)
SASBULKSMS_APIKEY=your_api_key
SASBULKSMS_SECRETKEY=your_secret_key
SASBULKSMS_SENDER_ID=0
SASBULKSMS_BASE_URI=https://sms.sasbulksms.com:3050
SASBULKSMS_TIMEOUT=30
SASBULKSMS_CONNECT_TIMEOUT=10
SASBULKSMS_VERIFY_SSL=true

# Alpha SMS
ALPHASMS_API_KEY=your_api_key
ALPHASMS_SENDER_ID=your_sender_id
ALPHASMS_BASE_URI=https://api.sms.net.bd
ALPHASMS_TIMEOUT=30
ALPHASMS_CONNECT_TIMEOUT=10
ALPHASMS_VERIFY_SSL=true

# ===== INTERNATIONAL PROVIDERS =====

# Twilio
TWILIO_ACCOUNT_SID=your_account_sid
TWILIO_AUTH_TOKEN=your_auth_token
TWILIO_FROM=your_phone_number
TWILIO_TIMEOUT=30
TWILIO_CONNECT_TIMEOUT=10

# Nexmo (Vonage)
NEXMO_API_KEY=your_api_key
NEXMO_API_SECRET=your_api_secret
NEXMO_FROM="Vonage APIs"
# NEXMO_CLIENT_REF=
NEXMO_TIMEOUT=30
NEXMO_CONNECT_TIMEOUT=10
NEXMO_VERIFY_SSL=true                     # not used: the Vonage SDK always verifies

# ===== PACKAGE SETTINGS =====

# Activity tracking
TEXTIFY_ACTIVITY_TRACKING_ENABLED=false
TEXTIFY_ACTIVITY_DRIVER=database
TEXTIFY_ACTIVITY_RETENTION_DAYS=90        # used by textify:prune

# Logging
TEXTIFY_LOGGING_ENABLED=true
TEXTIFY_LOG_SUCCESSFUL=false
TEXTIFY_LOG_FAILED=true
# TEXTIFY_LOG_CHANNEL=                    # empty = app default channel (the log provider uses "single")

# Events
TEXTIFY_EVENTS_ENABLED=true

# Message rules
TEXTIFY_MESSAGE_REQUIRED=true
TEXTIFY_MESSAGE_MIN_LENGTH=1
# TEXTIFY_MESSAGE_MAX_LENGTH=             # empty = no limit

# Queue
# TEXTIFY_QUEUE_CONNECTION=               # empty = app default connection
# TEXTIFY_QUEUE_NAME=                     # empty = connection's default queue
TEXTIFY_QUEUE_TRIES=3
TEXTIFY_QUEUE_BACKOFF=10,30,60            # seconds between retries
TEXTIFY_QUEUE_TIMEOUT=60
TEXTIFY_QUEUE_DELAY=0                     # seconds before a queued SMS is processed
TEXTIFY_QUEUE_COOLDOWN=0                  # extra seconds between each SMS of one bulk queue() call
TEXTIFY_QUEUE_RETRY_CONNECTION_ERRORS=true   # never reached the provider
TEXTIFY_QUEUE_RETRY_SERVER_ERRORS=true       # provider returned 5xx
TEXTIFY_QUEUE_RETRY_TIMEOUTS=false           # may already be sent
TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS=false    # bad key, IP not allowed, rejected
```

> **REVE SMS:** the default address is plain `http`. Your API key, secret key, phone numbers and message texts travel
> unencrypted. Ask REVE for an `https` address and set it in `REVESMS_BASE_URI` and `REVESMS_BALANCE_URI`.

> **Published config:** if you published `config/textify.php` before, its `providers` section is used as it is. Compare it
> with the package file. See [UPGRADING.md](UPGRADING.md).

Provider settings (keys, sender IDs, URLs, timeouts) are read once per process. Changing
`config('textify.providers...')` at runtime has no effect. Restart queue workers after you change them.

## 🚀 Quick Start

### Basic SMS Sending

```php
use DevWizard\Textify\Facades\Textify;

// Send a simple SMS
Textify::send('01712345678', 'Hello, this is a test message!');

// Send using specific driver
Textify::via('revesms')->send('01712345678', 'Hello from REVE SMS!');
```

### Fluent API

```php
// Chain methods for more control
Textify::to('01712345678')
    ->message('Your OTP is: 123456')
    ->via('mimsms')
    ->send();

// Send to multiple recipients
Textify::to(['01712345678', '01887654321'])
    ->message('Bulk SMS message')
    ->send();
```

### Laravel Notifications

```php
// Create and send SMS notifications
$user->notify(new OrderShippedNotification('ORD-123', 'TRK-456'));

// Or send to any phone number
Notification::route('textify', '01712345678')
    ->notify(new WelcomeNotification());
```

## 🔔 Laravel Notifications

Laravel Textify provides seamless integration with Laravel's notification system, allowing you to send SMS notifications just like email or database notifications.

### Quick Setup

1. **Add `textify` to your notification channels:**

```php
public function via($notifiable): array
{
    return ['textify']; // or ['mail', 'textify'] for multiple channels
}
```

2. **Implement the `toTextify()` method:**

```php
public function toTextify($notifiable): TextifyMessage
{
    return TextifyMessage::create('Your order has been shipped!');
}
```

3. **Configure phone number resolution in your model:**

```php
public function routeNotificationForTextify($notification): ?string
{
    return $this->phone_number;
}
```

### Complete Notification Example

```php
<?php

namespace App\Notifications;

use DevWizard\Textify\Notifications\TextifyMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class OrderShippedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $orderNumber,
        public readonly string $trackingCode
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function via($notifiable): array
    {
        return ['textify'];
    }

    /**
     * Get the SMS representation of the notification.
     */
    public function toTextify($notifiable): TextifyMessage
    {
        return TextifyMessage::create(
            message: "🚚 Order #{$this->orderNumber} shipped! Track: {$this->trackingCode}",
            from: 'MyStore',
            driver: 'revesms'
        );
    }

    /**
     * Get the array representation for logging/database
     */
    public function toArray($notifiable): array
    {
        return [
            'order_number' => $this->orderNumber,
            'tracking_code' => $this->trackingCode,
        ];
    }
}
```

### Phone Number Resolution

The channel reads the number from one place, in this order:

1. `routeNotificationForTextify($notification)`, if the model has it.
2. Otherwise `getTextifyPhoneNumber()`, if the model has it.
3. Otherwise the first filled attribute: `phone_number`, `phone`, `mobile`, `phn`, `mobile_number`, `cell`.

When method 1 or 2 exists, its answer is final: **`null` or an empty string means no SMS**. No other method or attribute
is tried.
The same is true for `Notification::route('textify', null)`.

```php
class User extends Authenticatable
{
    use Notifiable;

    public function routeNotificationForTextify($notification): ?string
    {
        return $this->sms_notifications_enabled ? $this->phone_number : null;
    }
}
```

### Message Format Options

The `toTextify()` method accepts multiple formats:

```php
// 1. TextifyMessage object (recommended for full control)
public function toTextify($notifiable): TextifyMessage
{
    return TextifyMessage::create(
        message: 'Your order has shipped!',
        from: 'MyStore',
        driver: 'revesms',
        metadata: ['order_id' => $this->orderId]
    );
}

// 2. Simple string (quick and easy)
public function toTextify($notifiable): string
{
    return "Order #{$this->orderNumber} has shipped!";
}

// 3. Array format (flexible structure)
public function toTextify($notifiable): array
{
    return [
        'message' => 'Your order has shipped!',
        'from' => 'MyStore',
        'driver' => 'revesms',
    ];
}
```

`driver` and `from` also take several providers and a sender name per provider:

```php
return TextifyMessage::create('Your order has shipped!')
    ->driver(['mimsms', 'revesms'])
    ->from(['mimsms' => 'MyStore', 'revesms' => 'MyStore BD']);
```

Return `null` or `''` from `toTextify()` to send nothing.

### A failed SMS does not throw

The notification still counts as sent, and a queued notification counts as done. To see failures, listen to
`TextifyFailed`, or check the response:

```php
use DevWizard\Textify\DTOs\TextifyResponse;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;

Event::listen(NotificationSent::class, function (NotificationSent $event) {
    if ($event->response instanceof TextifyResponse && $event->response->isFailed()) {
        logger()->warning('SMS notification failed', ['error' => $event->response->getErrorMessage()]);
    }
});
```

### Sending Notifications

```php
use App\Notifications\OrderShippedNotification;
use Illuminate\Support\Facades\Notification;

// Send to a single user
$user->notify(new OrderShippedNotification('ORD-123', 'TRK-456'));

// Send to multiple users
$users = User::where('wants_sms', true)->get();
Notification::send($users, new OrderShippedNotification('ORD-123', 'TRK-456'));

// Send to any phone number without a model. A null or empty number sends no SMS.
Notification::route('textify', '01712345678')
    ->notify(new WelcomeNotification());

// Queue the notification for background processing
$user->notify(
    (new OrderShippedNotification('ORD-123', 'TRK-456'))
        ->delay(now()->addMinutes(5))
);
```

### Advanced Features

#### Provider Selection

```php
public function toTextify($notifiable): TextifyMessage
{
    // Use different providers based on user preferences
    $provider = $notifiable->preferred_sms_provider ?? 'revesms';

    return TextifyMessage::create(
        message: 'Your notification',
        driver: $provider
    );
}
```

#### Conditional Sending

```php
public function via($notifiable): array
{
    $channels = ['database']; // Always log to database

    // Add SMS for users who opted in
    if ($notifiable->sms_notifications_enabled) {
        $channels[] = 'textify';
    }

    return $channels;
}
```

#### Events

SMS from notifications fire the same events as other SMS. See [Event-Driven Architecture](#event-driven-architecture).

## 📋 Provider-Specific Usage

### 🇧🇩 Bangladeshi Providers

#### DhorolaSMS

```php
// Basic usage
Textify::via('dhorola')
    ->to('01712345678')
    ->message('Hello from DhorolaSMS!')
    ->send();

// Check balance
$balance = Textify::via('dhorola')->getBalance();
```

#### BulkSMSBD

```php
// Send SMS with custom sender ID
Textify::via('bulksmsbd')
    ->to('01712345678')
    ->from('CustomID')
    ->message('Hello from BulkSMSBD!')
    ->send();

// Check balance
$balance = Textify::via('bulksmsbd')->getBalance();
```

#### MimSMS

```php
// Transactional SMS
Textify::via('mimsms')
    ->to('01712345678')
    ->message('Your OTP: 123456')
    ->send();

// The transaction type is configured in .env (T=Transactional, P=Promotional)
```

#### eSMS

```php
// Enterprise SMS with cost tracking
$response = Textify::via('esms')
    ->to('01712345678')
    ->message('Enterprise message')
    ->send();

// Access cost information
$cost = $response->getCost();
```

#### REVE SMS

Set `REVESMS_VERIFY_SSL=true` to verify the HTTPS certificate on send, delivery status, and balance requests. Verification defaults to `true`. Setting it to `false` keeps HTTPS encryption but allows untrusted certificates. Legacy HTTP endpoints do not use TLS.

```php
// Premium SMS service
Textify::via('revesms')
    ->to('01712345678')
    ->message('Premium SMS via REVE')
    ->send();

// Check account balance
$balance = Textify::via('revesms')->getBalance();
echo "Balance: $balance";
```

#### SAS Bulk SMS

Uses the REVE SMS HTTP API. Numbers are sent as `8801XXXXXXXXX`. Sender ID `0` uses the account's default sender ID. No balance API is available.

```php
Textify::via('sasbulksms')
    ->to('01712345678')
    ->message('Hello from SAS Bulk SMS')
    ->send();

$status = Textify::getProvider('sasbulksms')->getDeliveryStatus($messageId);
```

#### Alpha SMS

```php
// Alpha SMS with SSL support
Textify::via('alphasms')
    ->to('01712345678')
    ->message('Hello from Alpha SMS!')
    ->send();

// Check balance
$balance = Textify::via('alphasms')->getBalance();
```

### 🌍 International Providers

Twilio and Vonage need numbers with `+` and the country code (`+8801712345678`). A local number such as `01712345678`
never reaches them. Use the `+880...` form when they are a backup for Bangladeshi numbers.

`vonage/client` does not install together with Guzzle 8. The Vonage SDK also retries throttled requests by itself.

#### Twilio

```php
// Requires: composer require twilio/sdk
Textify::via('twilio')
    ->to('+1234567890')
    ->message('Hello from Twilio!')
    ->send();
```

#### Nexmo (Vonage)

```php
// Requires: composer require vonage/client
Textify::via('nexmo')
    ->to('+1234567890')
    ->message('Hello from Vonage!')
    ->send();
```

### 🛠️ Development & Testing

#### Log Provider (Development)

```php
// Perfect for development - logs to Laravel logs
Textify::via('log')
    ->to('01712345678')
    ->message('This will be logged')
    ->send();
```

#### Array Provider (Testing)

```php
// Perfect for unit tests - stores in memory
Textify::via('array')
    ->to('01712345678')
    ->message('This will be stored in array')
    ->send();

// Access sent messages in tests.
// An explicit via() or ->driver() still uses that provider: keep real keys empty in the test environment.
use DevWizard\Textify\Providers\ArrayProvider;
$messages = ArrayProvider::getMessages();
```

### Unified Send Method

The package provides a powerful unified send method that accepts various input formats:

```php
// Array format with different messages
Textify::send([
    ['to' => '01712345678', 'message' => 'Hello John!'],
    ['to' => '01887654321', 'message' => 'Hello Jane!'],
]);

// Same message to multiple numbers
Textify::send(['01712345678', '01887654321'], 'Same message for all');

// Single SMS
Textify::send('01712345678', 'Single SMS message');
```

### Queue Support

```php
// Send SMS in background
Textify::to('01712345678')
    ->message('Queued message')
    ->queue();

// Queue to specific queue
Textify::to('01712345678')
    ->message('Priority message')
    ->queue('high-priority');
```

Queued jobs use the `queue` section of `config/textify.php`: connection, queue name, tries, backoff, timeout, initial
delay and a cooldown that spaces out bulk sends (with `TEXTIFY_QUEUE_COOLDOWN=5`, three numbers go out at 0s, 5s and 10s).

A queued SMS is routed like any other (see [Provider Routing](#provider-routing)). Without `via()`, the worker picks the
provider when the job runs. If every provider fails, the job decides whether to try again:

| Error code | What happened | Retried by default |
|---|---|---|
| `CONNECTION_FAILED` | DNS, refused, SSL or connect timeout; the provider never got the request | Yes |
| `SERVER_ERROR` | Provider answered 5xx (except 504) | Yes |
| `TIMEOUT`, or an unreadable reply | The request went out; the SMS may already be sent | No (`TEXTIFY_QUEUE_RETRY_TIMEOUTS`) |
| `PROVIDER_ERROR` / provider codes | Provider rejected it (bad key, IP not allowed, no balance) | No (`TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS`) |
| `INVALID_PHONE_NUMBER`, `INVALID_MESSAGE_CONTENT` | Bad number or text | Never |

-   If any attempt may have sent the SMS, only the `TIMEOUTS` switch decides.
-   If an earlier provider could be retried (for example it was unreachable) and the last one rejected the SMS with a
    known reason, the job is retried.
-   A job that is not retried fails at once. It shows in `failed_jobs` and fires `TextifyJobFailed`.

Keep `TEXTIFY_QUEUE_TIMEOUT` above `TEXTIFY_ROUTING_MAX_SECONDS` and above each provider's `timeout`, or the worker can
kill the job in the middle of a request.

Keep the queue connection's `retry_after` (on SQS, the visibility timeout) above `TEXTIFY_QUEUE_TIMEOUT`, or a second
worker can send the same SMS again.

### Balance Checking

`getBalance()` works for `revesms`, `dhorola`, `bulksmsbd`, `alphasms`, `mimsms`, `twilio` and `nexmo`. eSMS and SAS
have no balance API. When the balance cannot be read, it throws a `TextifyException`.

```php
use DevWizard\Textify\Exceptions\TextifyException;

try {
    $balance = Textify::getBalance('revesms');
} catch (TextifyException $e) {
    logger()->warning($e->getMessage());
}
```

## 📚 API Reference

### Core Methods

#### `send(string|array|null $to = null, ?string $message = null, string|array|null $from = null): mixed`

Send SMS to one or multiple recipients. One number returns a `TextifyResponse`. A list returns an array of them.
The third argument is the sender name, in the same forms as `from()`.

Every item of a list is checked before anything is sent. If a bulk send throws part-way, earlier messages are already
out and their responses are lost. **Do not send the whole list again.** Queue bulk SMS, or send one at a time, if you
need to resume.

```php
// Single recipient
Textify::send('01712345678', 'Hello World!');

// Multiple recipients with same message
Textify::send(['01712345678', '01887654321'], 'Same message');

// Multiple recipients with different messages
Textify::send([
    ['to' => '01712345678', 'message' => 'Hello John!'],
    ['to' => '01887654321', 'message' => 'Hello Jane!'],
]);
```

#### `via(string|array $driver): self` / `driver(string|array $driver): self`

Choose the provider, or several. `driver()` is an alias. Other providers can still be used as backup, see
[via(), strict_via and fallback()](#via-strict_via-and-fallback). If no name is known, it throws.

```php
Textify::via('revesms')->send('01712345678', 'Hello!');
Textify::via(['mimsms', 'revesms'])->send('01712345678', 'Hello!');
```

#### `to(string|array $recipients): self`

Set recipient(s) using fluent API.

```php
Textify::to('01712345678')->message('Hello!')->send();
Textify::to(['01712345678', '01887654321'])->message('Bulk SMS')->send();
```

#### `message(string $message): self`

Set SMS message using fluent API.

```php
Textify::to('01712345678')->message('Your OTP: 123456')->send();
```

#### `from(string|array $from): self`

Set the sender name: one name, a key from `senders`, or a list per provider. See [Sender names](#sender-masking-names).

```php
Textify::via('bulksmsbd')
    ->to('01712345678')
    ->from('MyApp')
    ->message('Hello!')
    ->send();
```

#### `fallback(string|array $driver): self`

Replace the backup providers for this call. It returns a new instance, so chain it. `fallback([])` means no backup.

```php
Textify::via('revesms')
    ->fallback(['dhorola', 'bulksmsbd'])
    ->send('01712345678', 'Message with fallback');
```

#### `sendWithFallback(string $to, string $message, string|array|null $from = null): TextifyResponse`

Same as `send()` for one number. `send()` already uses the backups; this method is kept for v1 code.

### Provider-Specific Methods

#### `getBalance(?string $provider = null): float`

Check account balance (see [Balance Checking](#balance-checking)). With no name, the first provider of
`TEXTIFY_PROVIDER` is used.

```php
$balance = Textify::via('revesms')->getBalance();
echo "Current balance: $balance";
```

### Queue Methods

#### `queue(?string $queueName = null): mixed`

Send SMS via queue system.

```php
// Send immediately via queue
Textify::to('01712345678')->message('Queued SMS')->queue();

// Send to specific queue
Textify::to('01712345678')
    ->message('Priority SMS')
    ->queue('high-priority');
```

### Response Object

The `TextifyResponse` object provides access to sending results:

```php
$response = Textify::send('01712345678', 'Hello!');

// Check if SMS was sent successfully
if ($response->isSuccessful()) {
    echo "SMS sent! Message ID: " . $response->getMessageId();
} else {
    echo "Failed: " . $response->getErrorMessage();
}

// Available methods
$response->isSuccessful();        // bool - Check if SMS was sent successfully
$response->isFailed();            // bool - Check if SMS failed
$response->getMessageId();        // string|null - Get provider message ID
$response->getStatus();           // string|null - Get status ("sent", ...)
$response->getCost();             // float|null - Get SMS cost (if supported)
$response->getErrorCode();        // string|null - Get error code
$response->getErrorMessage();     // string|null - Get error message
$response->getRawResponse();      // array - Get raw provider response
$response->getProvider();         // string|null - Provider that sent it, or the last one tried
$response->getFailureReason();    // string|null - Normalised reason, for example INSUFFICIENT_BALANCE
$response->getAttempts();         // array - One ['provider', 'error_code', 'failure_reason'] per provider tried
```

### Management Methods

#### `getProviders(): array`

Get list of all registered providers.

```php
$providers = Textify::getProviders();
// Returns: ['dhorola', 'bulksmsbd', 'mimsms', 'esms', 'revesms', 'alphasms', ...]
```

#### `hasProvider(string $name): bool`

Check if a provider is registered.

```php
if (Textify::hasProvider('revesms')) {
    // Provider is available
}
```

#### `getProvider(string $name): TextifyProviderInterface`

Get the provider instance directly. Sending through it skips routing and fallback.

```php
$provider = Textify::getProvider('revesms');
$balance = $provider->getBalance();
```

#### `reset(): self`

Clear prepared data from fluent interface.

```php
Textify::to('01712345678')->message('Test')->reset(); // Clears prepared data
```

### Configuration Methods

#### Available Providers

-   `dhorola` - DhorolaSMS
-   `bulksmsbd` - BulkSMSBD
-   `mimsms` - MimSMS
-   `esms` - eSMS
-   `revesms` - REVE SMS
-   `sasbulksms` - SAS Bulk SMS
-   `alphasms` - Alpha SMS
-   `twilio` - Twilio (requires SDK)
-   `nexmo` - Nexmo/Vonage (requires SDK)
-   `log` - Log provider (development)
-   `array` - Array provider (testing)

## 🔧 Advanced Usage

### Custom Providers

Extend `TextifyProvider`:

```php
<?php

namespace App\Services;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\TextifyProvider;

class CustomSmsProvider extends TextifyProvider
{
    public function getProviderName(): string
    {
        return 'custom';
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['api_key', 'sender_id'];
    }

    protected function getClientConfig(): array
    {
        return ['base_uri' => 'https://api.customsms.com'] + parent::getClientConfig();
    }

    protected function sendSms(TextifyMessage $message): array
    {
        $response = $this->client->post('/send', [
            'json' => [
                'api_key' => $this->config['api_key'],
                'to' => $message->getTo(),
                'from' => $message->getFrom() ?? $this->config['sender_id'],
                'message' => $message->getMessage(),
            ],
        ]);

        return $this->decodeReply($response->getBody()->getContents());
    }

    protected function parseApiResponse(array $response): TextifyResponse
    {
        if (($response['status'] ?? null) === 'success') {
            return TextifyResponse::success(
                messageId: (string) $response['message_id'],
                status: 'sent',
                cost: isset($response['cost']) ? (float) $response['cost'] : null
            );
        }

        return TextifyResponse::failed(
            errorMessage: $response['error_message'] ?? 'Unknown error',
            errorCode: (string) ($response['error_code'] ?? 'UNKNOWN')
        );
    }
}
```

Then register it in your `config/textify.php`:

```php
'providers' => [
    'custom' => [
        'driver' => 'custom',
        'class' => App\Services\CustomSmsProvider::class,
        'api_key' => env('CUSTOM_SMS_API_KEY'),
        'sender_id' => env('CUSTOM_SMS_SENDER_ID'),
        'timeout' => 15,
        'error_codes' => ['YOUR_CODE' => 'INSUFFICIENT_BALANCE'],
    ],
],
```

-   List your gateway's codes in `error_codes`. A code the package does not know **stops** routing: no other provider is
    tried.
-   An exception that is not a recognised HTTP or connection error counts as "may have been sent". No other provider is
    tried, unless `TEXTIFY_FALLBACK_ON_TIMEOUT=true`.

### Activity Tracking & Analytics

Track SMS activities with detailed logging. Activity rows and the `log` provider store the full message text, OTPs
included.

```php
use DevWizard\Textify\Models\TextifyActivity;

// Activities are automatically tracked when enabled in config
$activities = TextifyActivity::latest()->get();

foreach ($activities as $activity) {
    echo "SMS to {$activity->to}: {$activity->status} at {$activity->created_at}";
}

// Filter by status
$failedSms = TextifyActivity::where('status', 'failed')->get();
$successfulSms = TextifyActivity::where('status', 'sent')->get();

// Filter by provider
$reveSms = TextifyActivity::where('provider', 'revesms')->get();

// Filter by date range
$todaySms = TextifyActivity::whereDate('created_at', today())->get();
```

#### Pruning old activities

`textify:prune` deletes old rows from `textify_activities`. Nothing is deleted until you run or schedule it.

```bash
php artisan textify:prune                                # older than retention_days (90 by default)
php artisan textify:prune --days=45                      # older than 45 days
php artisan textify:prune --failed --days=7              # only SMS that were not sent successfully
php artisan textify:prune --provider=twilio --status=sent
php artisan textify:prune --dry-run                      # count only
php artisan textify:prune --all                          # any age, asks first; --force skips the question
```

| Option | Effect |
| --- | --- |
| `--days=` | Age in days. Overrides `textify.activity_tracking.retention_days` |
| `--all` | Any age. Cannot be combined with `--days` |
| `--failed` / `--successful` | Only one outcome. `--failed` includes rows stuck in `sending` |
| `--status=` / `--provider=` | Only these values. Repeat the option for more than one |
| `--chunk=` | Rows deleted per query, 1000 by default and 10000 at most |
| `--dry-run` | Counts the rows and deletes nothing |
| `--force` | Skips the confirmation of `--all` |

Filters combine, so `--failed --provider=twilio` deletes only failed Twilio rows. Set the default age with
`TEXTIFY_ACTIVITY_RETENTION_DAYS`, and schedule the command in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('textify:prune')->daily()->withoutOverlapping();
```

In a terminal the command first shows what matches by provider and status, then a progress bar while it deletes. In the
scheduler, or when the output goes to a file, it prints plain text without colours or a progress bar.

If you published `config/textify.php` before v1.10, add the key yourself. Without it the command deletes nothing unless you
pass `--days`:

```php
'activity_tracking' => [
    // ...
    'retention_days' => env('TEXTIFY_ACTIVITY_RETENTION_DAYS', 90),
],
```

The command works on the `database` driver only; it does not touch the log file of the `file` driver.

### Event-Driven Architecture

| Event | When |
| --- | --- |
| `TextifySending` | Before a provider sends |
| `TextifySent` | A provider accepted the SMS |
| `TextifyFailed` | A provider failed. It fires **once per provider tried**, even if the next one succeeds |
| `TextifyJobFailed` | A queued job failed for good |

```php
use DevWizard\Textify\Events\TextifyFailed;
use DevWizard\Textify\Events\TextifyJobFailed;
use DevWizard\Textify\Events\TextifySent;
use Illuminate\Support\Facades\Event;

Event::listen(TextifySent::class, function (TextifySent $event) {
    logger('SMS sent', [
        'to' => $event->message->getTo(),
        'provider' => $event->provider,
        'message_id' => $event->response->getMessageId(),
        'cost' => $event->response->getCost(),
    ]);
});

Event::listen(TextifyFailed::class, function (TextifyFailed $event) {
    logger('SMS attempt failed', [
        'to' => $event->message->getTo(),
        'provider' => $event->provider,
        'error' => $event->response->getErrorMessage(),
    ]);
});

Event::listen(TextifyJobFailed::class, function (TextifyJobFailed $event) {
    logger('SMS job failed', $event->getMetadata());
});
```

-   **Do not send the SMS again from a `TextifyFailed` listener.** Routing already tries the next provider. Your resend
    can deliver the SMS twice.
-   **Do not log `$event->exception->getMessage()`** (or the message of `$event->getException()`). On Guzzle 7 it can
    hold the request URL with your API key. Use `$event->response->getErrorMessage()` or `$event->getErrorMessage()`.
-   No `TextifyFailed` fires when no provider was asked to send: for example an invalid number, no sender name with
    `missing_sender=skip`, or a provider that could not be created. Check the response too.
-   A queued listener of `TextifyFailed` or `TextifyJobFailed` receives a `TextifyException` copy of the exception.
-   `TEXTIFY_EVENTS_ENABLED=false` turns these events off.

## Provider Routing

Every SMS (`send()`, `queue()` and notifications) goes through the router. It picks a provider, and tries the next one
when that is safe.

The simplest setup with a backup:

```env
TEXTIFY_PROVIDER=mimsms
TEXTIFY_FALLBACK_PROVIDER=revesms
```

> **Note:** network failures and HTTP 5xx move to the backup here. MimSMS rejection codes (for example no balance) are not
> mapped, so a rejection stops at MimSMS until you [add the code](#teaching-the-router-a-provider-code).

### Active and reserve groups

-   **Active** (`TEXTIFY_PROVIDER`): shares the normal traffic.
-   **Reserve** (`TEXTIFY_FALLBACK_PROVIDER`): used after every active provider failed, in the order you list them.

| I want | Set in `.env` |
| --- | --- |
| One provider with backups | `TEXTIFY_PROVIDER=mimsms`, `TEXTIFY_FALLBACK_PROVIDER=revesms,bulksmsbd` |
| Equal load on two, one in reserve | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_FALLBACK_PROVIDER=bulksmsbd` |
| 70/30 load | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_STRATEGY=weighted`, `TEXTIFY_WEIGHTS=mimsms:70,revesms:30` |
| Always the first, others only on failure | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_STRATEGY=failover` |
| `via()` pinned to what you name | `TEXTIFY_STRICT_VIA=true` |
| Never show another brand name | `TEXTIFY_MISSING_SENDER=skip` |

`log` and `array` never mix with real providers. If the active group (or `via()`) is only `log` or `array`, nothing else
is used. Next to or behind a real provider they are ignored, because they would report an unsent SMS as sent.

### Strategies

| `TEXTIFY_STRATEGY` | Order of the active group |
| --- | --- |
| `round_robin` (default) | Takes turns. The counter is in the cache, shared by all workers |
| `weighted` | The first one is drawn by weight, the rest follow in listed order. A provider without a weight is never drawn first |
| `failover` | Listed order |

### via(), strict_via and fallback()

With `TEXTIFY_PROVIDER=mimsms,revesms` and `TEXTIFY_FALLBACK_PROVIDER=bulksmsbd`:

| Code | Providers that can be used |
| --- | --- |
| `Textify::send(...)` | mimsms and revesms, then bulksmsbd |
| `Textify::via('revesms')` | revesms, then mimsms, then bulksmsbd |
| `Textify::via('revesms')` with `TEXTIFY_STRICT_VIA=true` | revesms only |
| `Textify::via('revesms')->fallback([])` | revesms only |
| `Textify::via('revesms')->fallback('esms')` | revesms, then esms |
| `Textify::fallback([])` | mimsms and revesms |

```php
Textify::via('revesms')->fallback([])->send('01712345678', 'Only REVE');
```

`fallback()` also applies when `strict_via` is on. Unknown names are ignored with a warning.

### Sender (masking) names

Each gateway approves its own sender names. List them once in `config/textify.php`:

```php
'senders' => [
    'acme' => ['mimsms' => 'ACME', 'bulksmsbd' => '8809612345678', 'revesms' => 'ACME BD'],
],
```

```php
Textify::from('acme')->send('01712345678', 'Hello');
```

| You write | Name used by provider P |
| --- | --- |
| no `from()` | P's own `sender_id` (`from` for Twilio and Vonage) |
| `from('ACME')`, not a key in `senders` | `ACME` for every provider |
| `from('acme')`, a key in `senders` | `senders.acme.P` |
| `from(['mimsms' => 'ACME', 'revesms' => 'ACME BD'])` | the entry for P |

-   Keys must match exactly. A mistyped key is sent as typed.
-   A key may hold spaces. If your code already calls `from('My Shop')`, add a `'My Shop'` entry and change no code.
-   If P has no entry, `TEXTIFY_MISSING_SENDER=default` sends with P's own sender and logs a warning. `skip` moves on to
    the next provider. If all are skipped, the error code is `SENDER_NOT_CONFIGURED` and nothing is sent.
-   The same forms work in bulk arrays (`'from'` per item), queued SMS and notifications.

### What happens on a failure

| Failure reason | Next provider? | Circuit breaker |
| --- | --- | --- |
| `CONNECTION_FAILED`, `RATE_LIMIT_EXCEEDED`, `NETWORK_ERROR` | Yes | Counts |
| `SERVER_ERROR` (HTTP 5xx except 504) | Yes, unless `TEXTIFY_FALLBACK_ON_SERVER_ERROR=false` | Counts |
| `INSUFFICIENT_BALANCE`, `AUTHENTICATION_FAILED` (bad key, blocked IP), when the package knows the code | Yes | Opens at once |
| `SENDER_REJECTED`, `PROVIDER_ERROR` (HTTP 4xx) | Yes | No effect |
| `PROVIDER_UNAVAILABLE` (missing keys or SDK) | Yes | No effect |
| `TIMEOUT`, `UNCONFIRMED` (unreadable reply) | Only with `TEXTIFY_FALLBACK_ON_TIMEOUT=true` | Counts |
| `INVALID_PHONE_NUMBER` from the gateway, `INVALID_MESSAGE_CONTENT` | No | No effect |
| A provider code the package does not know | No | No effect |

-   **Why is an SMS not sent again after a timeout?** The gateway got the request but did not answer in time. It may
    already have sent the SMS. Trying another provider could deliver it twice, for example two OTP messages.
-   HTTP 5xx moves on. A gateway can rarely accept an SMS and still answer 5xx. Turn
    `TEXTIFY_FALLBACK_ON_SERVER_ERROR` off if a duplicate is worse than a lost SMS.
-   A provider that cannot accept the number's format is passed over, since nothing was sent.
-   `$response->getErrorCode()` keeps the gateway's own code. `getFailureReason()` has the reason from the table.
    For `UNCONFIRMED` and `PROVIDER_UNAVAILABLE` the error code is `PROVIDER_ERROR`. The same is true for
    `AUTHENTICATION_FAILED` and `RATE_LIMIT_EXCEEDED` when they come from an HTTP status.
-   If every provider fails, you get the last response. `getAttempts()` shows each provider tried.
-   If no provider can be created (for example keys are missing), `send()` throws. If at least one could be created, you
    get a response, for example `INVALID_PHONE_NUMBER`.
-   **A reserve without its SDK is still tried.** If Twilio or Vonage is listed and its package is not installed, its
    "please install" hint becomes the final error message. The main gateway's failure is in `$response->getAttempts()`
    and in the log. `php artisan textify:routing` reports the missing SDK.
-   With `TEXTIFY_FALLBACK_ON_TIMEOUT=true`, set shorter provider timeouts (for example `MIMSMS_TIMEOUT=15`). Two 30
    second waits do not fit in one job.
-   `TEXTIFY_ROUTING_MAX_SECONDS` (55) limits the chain. A further provider starts only if the time used plus its
    `timeout` fits.

### Teaching the router a provider code

The common REVE, SAS, BulkSMSBD and Dhorola codes are known. Any other code stops routing. No MimSMS, Alpha SMS or eSMS
code is known. Add codes to the provider's entry in `config/textify.php`, and take each code from your gateway's
documentation:

```php
'mimsms' => [
    // ...
    'error_codes' => ['YOUR_CODE' => 'INSUFFICIENT_BALANCE'],
],
```

The values are the failure reasons in the table above.

### Circuit breaker

It works when more than one provider can be used, and its state is shared through the cache.

-   After `TEXTIFY_CIRCUIT_BREAKER_THRESHOLD` (3) counted failures within the cooldown, the provider is paused: it moves
    to the end of the list. It is still tried if all others fail.
-   After `TEXTIFY_CIRCUIT_BREAKER_COOLDOWN` (60) seconds, one SMS tests it. Success brings it back.
-   With several servers, use a shared cache store (`TEXTIFY_CACHE_STORE`). If the cache fails, sending continues.
-   With several providers and the `database` cache store on your app's own connection, a send inside a database
    transaction keeps the counter row locked until the commit, so other senders wait. If you send inside transactions,
    set `TEXTIFY_CACHE_STORE` to a store that is not the database, for example `redis`.

### Two accounts on one driver

You can configure the same driver twice under two names. `TextifySending`, `TextifySent`,
`TextifyFailed`, the per-message logs and activity rows show the driver's name. `$response->getProvider()` and the
routing logs give the config key.

### Check your setup

```bash
php artisan textify:routing
```

It shows the order, weights, breaker state, timeouts, sender names (with gaps marked) and configuration mistakes. It
sends nothing and prints no credentials. It exits with code 1 when it finds a problem, so you can run it in a deploy.

A provider in the `unused` group is not used by a default send. An explicit `via()` or `fallback()` can still use it.

A configuration mistake is logged as a warning when you send. A wrong setting (such as the strategy) uses its default. An
unknown provider name is dropped, and `send()` throws if no provider is left.

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

-   [IQBAL HASAN](https://github.com/devwizardhq)
-   [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
