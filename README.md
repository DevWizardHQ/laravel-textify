# Laravel Textify

Send SMS from Laravel through seven Bangladeshi gateways, Twilio and Vonage with one API, with backup providers, a
circuit breaker, sender names per provider, queues, notifications, events, activity tracking and your own gateways.

[![Latest Version on Packagist](https://img.shields.io/packagist/v/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/devwizardhq/laravel-textify/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/devwizardhq/laravel-textify/actions?query=workflow%3Arun-tests+branch%3Amain)
[![GitHub Code Style Action Status](https://img.shields.io/github/actions/workflow/status/devwizardhq/laravel-textify/fix-php-code-style-issues.yml?branch=main&label=code%20style&style=flat-square)](https://github.com/devwizardhq/laravel-textify/actions?query=workflow%3A"Fix+PHP+code+style+issues"+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)
[![License](https://img.shields.io/packagist/l/devwizardhq/laravel-textify.svg?style=flat-square)](https://packagist.org/packages/devwizardhq/laravel-textify)

## Table of contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Providers](#providers)
- [Configuration](#configuration)
- [Sending SMS](#sending-sms)
- [Provider routing](#provider-routing)
  - [via() and fallback()](#via-and-fallback)
  - [Sender names](#sender-names)
  - [Failures](#failures)
  - [Circuit breaker](#circuit-breaker)
- [Notifications](#notifications)
- [Queues](#queues)
- [Events](#events)
- [Activity tracking](#activity-tracking)
- [Custom providers](#custom-providers)
- [Testing your app](#testing-your-app)
- [API reference](#api-reference)
- [Troubleshooting](#troubleshooting)
- [Upgrading](#upgrading)

## Requirements

- PHP 8.3 or higher, with the cURL and JSON extensions
- Laravel 12 or 13
- Guzzle 7.17.2+ or 8.6.2+

## Installation

```bash
composer require devwizardhq/laravel-textify
```

Laravel discovers the service provider and the `Textify` facade on its own. You can set everything you usually need in
`.env`. Publish `config/textify.php` to add sender names, error codes or your own providers:

```bash
php artisan vendor:publish --provider="DevWizard\Textify\TextifyServiceProvider" --tag="textify-config"
```

## Quick start

Set a provider and a backup in `.env`:

```env
TEXTIFY_PROVIDER=mimsms
TEXTIFY_FALLBACK_PROVIDER=alphasms

MIMSMS_USERNAME=your_username
MIMSMS_APIKEY=your_api_key
MIMSMS_SENDER_ID=your_sender_id

ALPHASMS_API_KEY=your_api_key
ALPHASMS_SENDER_ID=your_sender_id
```

The default provider is `log`, which writes the SMS to your log and sends nothing.

Check the setup, then send one real test SMS:

```bash
php artisan textify:routing
php artisan textify:test --to=01712345678
```

`textify:routing` sends nothing. It shows the order, weights, breaker state, timeouts, sender names (with gaps marked)
and configuration mistakes, and prints no credentials. It exits with code 1 when it finds a problem, so you can run it
in a deploy. A provider in its `unused` group is not used by a default send, but `via()` or `fallback()` can still use it.

`textify:test` sends through your default providers. `--driver=` uses only that provider, without backups, and
`--message=` sets the text. Without `--to` it asks for the number and the provider. It exits with code 1 when the SMS
fails.

In your code, send and check the response:

```php
use DevWizard\Textify\Facades\Textify;

$response = Textify::send('01712345678', 'Your code is 123456');

if ($response->isFailed()) {
    logger()->warning('SMS failed', [
        'provider' => $response->getProvider(),
        'error' => $response->getErrorMessage(),
    ]);
}
```

A rejection or a connection error moves to `alphasms`. After a timeout it does not, because the SMS may already be out.
That is a working setup. Test the backup too:

```bash
php artisan textify:test --driver=alphasms --to=01712345678
```

Next: [sender names](#sender-names), [notifications](#notifications), [queues](#queues) and
[testing your app](#testing-your-app). The rest of this page is reference.

## Providers

| Provider | Driver | Country | Balance check | Delivery status | Extra package |
| --- | --- | --- | --- | --- | --- |
| [DhorolaSMS](#dhorolasms) | `dhorola` | Bangladesh | Yes | No | |
| [BulkSMSBD](#bulksmsbd) | `bulksmsbd` | Bangladesh | Yes | No | |
| [MiMSMS](#mimsms) | `mimsms` | Bangladesh | Yes | No | |
| [eSMS](#esms) | `esms` | Bangladesh | No | Yes | |
| [REVE SMS](#reve-sms) | `revesms` | Bangladesh | Yes | Yes | |
| [SAS Bulk SMS](#sas-bulk-sms) | `sasbulksms` | Bangladesh | No | Yes | |
| [Alpha SMS](#alpha-sms) | `alphasms` | Bangladesh | Yes | Yes | |
| [Twilio](#twilio) | `twilio` | International | Yes | Yes | `twilio/sdk` |
| [Vonage](#vonage) | `nexmo` | International | Yes | No | `vonage/client` |

The `log` provider writes the SMS to your log and `array` keeps it in memory for [tests](#testing-your-app). Neither
sends anything.

The Bangladeshi gateways accept `01712345678` and `8801712345678` and convert the number to the format they need. All but
DhorolaSMS and BulkSMSBD also accept 10 digits starting with 1.

Each section lists the required `.env` keys, then the optional ones with their defaults. Every provider also reads
`<PREFIX>_TIMEOUT` (30) and `<PREFIX>_CONNECT_TIMEOUT` (10): the longest wait for a reply and for a connection, in
seconds. All but Twilio and Vonage read `<PREFIX>_VERIFY_SSL` (`true`), which checks the TLS certificate; `false` keeps
HTTPS encryption but accepts any certificate, and a path to a CA bundle also works.

<details>
<summary>Required keys of all providers</summary>

```env
DHOROLA_API_KEY=
DHOROLA_SENDER_ID=

BULKSMSBD_API_KEY=
BULKSMSBD_SENDER_ID=

MIMSMS_USERNAME=
MIMSMS_APIKEY=

ESMS_API_TOKEN=
ESMS_SENDER_ID=

REVESMS_APIKEY=
REVESMS_SECRETKEY=
REVESMS_CLIENT_ID=

SASBULKSMS_APIKEY=
SASBULKSMS_SECRETKEY=

ALPHASMS_API_KEY=

TWILIO_ACCOUNT_SID=
TWILIO_AUTH_TOKEN=
TWILIO_FROM=

NEXMO_API_KEY=
NEXMO_API_SECRET=
```

</details>

### DhorolaSMS

Required: `DHOROLA_API_KEY`, `DHOROLA_SENDER_ID`. Optional: `DHOROLA_BASE_URI` (`https://api.dhorolasms.net`).

The API key, number and text are sent in the URL of a GET request. `api.dhorolasms.net` did not resolve on 2026-12-28:
confirm your address with the provider.

### BulkSMSBD

Required: `BULKSMSBD_API_KEY`, `BULKSMSBD_SENDER_ID`. Optional: `BULKSMSBD_BASE_URI` (`https://bulksmsbd.net`).

Send and balance requests are POST with form fields, so the key, number and text are not in the URL. POST is kept across
301 and 302 redirects. A proxy set in `BULKSMSBD_BASE_URI` must accept POST. A plain text reply with a negative word,
such as `failed` or `invalid`, is not read as success.

### MiMSMS

Required: `MIMSMS_USERNAME`, `MIMSMS_APIKEY`. Optional: `MIMSMS_SENDER_ID`, `MIMSMS_CAMPAIGN_ID`,
`MIMSMS_TRANSACTION_TYPE` (`T`), `MIMSMS_BASE_URI` (`https://api.mimsms.com`).

The transaction type is `T` (transactional), `P` (promotional) or `D` (dynamic), and applies to every SMS. The campaign ID
is sent only with type `P`. Without a sender ID, `MiMSMS` is used as the sender name.

### eSMS

Required: `ESMS_API_TOKEN`, `ESMS_SENDER_ID`. Optional: `ESMS_BASE_URI` (`https://login.esms.com.bd`).

`getCost()` on the response holds the cost when the gateway returns one. eSMS reports no error codes, so the failure
reason comes from the message text. Do not use `error_codes` for it: the key `unknown` covers every reply without a code,
unclear ones included.

### REVE SMS

Required: `REVESMS_APIKEY`, `REVESMS_SECRETKEY`, `REVESMS_CLIENT_ID`. Optional: `REVESMS_SENDER_ID`,
`REVESMS_BASE_URI` (`http://apismpp.revesms.com`), `REVESMS_BALANCE_URI` (`http://apismpp.revesms.com`).

The client ID is required, also if you never check the balance. Without a sender ID, `REVESMS` is used as the sender
name. `REVESMS_VERIFY_SSL` covers send, delivery status and balance requests.

> [!WARNING]
> The default address is plain `http`. Your API key, secret key, phone numbers and message texts travel unencrypted.
> On 2026-12-28 the send API at `https://smpp.revesms.com:7790` answered with a valid certificate; the balance API was
> not checked there. Set it in `REVESMS_BASE_URI` and test with `php artisan textify:test --driver=revesms`. Then set it in
> `REVESMS_BALANCE_URI` and call `Textify::getBalance('revesms')`. Or ask REVE for an `https` address.

### SAS Bulk SMS

Required: `SASBULKSMS_APIKEY`, `SASBULKSMS_SECRETKEY`. Optional: `SASBULKSMS_SENDER_ID` (`0`),
`SASBULKSMS_BASE_URI` (`https://sms.sasbulksms.com:3050`).

It uses the REVE HTTP API and sends numbers as `8801XXXXXXXXX`. Sender ID `0` uses the account's default sender. The
`https` address on port 3050 answered the API on 2026-12-28; check that your server can reach that port.

### Alpha SMS

Required: `ALPHASMS_API_KEY`. Optional: `ALPHASMS_SENDER_ID`, `ALPHASMS_BASE_URI` (`https://api.sms.net.bd`).

### Twilio

Install the SDK with `composer require twilio/sdk`.

Required: `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, `TWILIO_FROM`.

Numbers need `+` and the country code, such as `+8801712345678`. A local number such as `01712345678` never reaches
Twilio, so use the `+880` form when it backs up a Bangladeshi gateway. A successful send has the status `queued` or
`sent`, not `delivered`.

### Vonage

The provider name is `nexmo`.

Install the SDK with `composer require vonage/client`.

Required: `NEXMO_API_KEY`, `NEXMO_API_SECRET`. Optional: `NEXMO_CLIENT_REF`, `NEXMO_FROM` (`Vonage APIs`).

Numbers need `+` and the country code, as for Twilio. `vonage/client` does not install together with Guzzle 8.
`NEXMO_VERIFY_SSL` is not used: the SDK always verifies. A throttled SMS fails at once and is not resent:
`getFailureReason()` is `RATE_LIMIT_EXCEEDED` and `getErrorCode()` is `PROVIDER_ERROR`. A successful send has the status
`sent`, and its cost is the sum of all message parts.

## Configuration

Provider keys are under [Providers](#providers). An empty default means the value is not set.

A change to `config('textify...')` at runtime applies at the next send in the same process: a provider is built again when
its entry changes, and you can add providers. A queued job uses the worker's config. Activity tracking is read when a
provider is built, so set it before the first send. Restart your queue workers after you change `.env` or a config file.

If you published the config in v1, each top-level section in your file is used as it is, `providers` included. See
[UPGRADING.md](UPGRADING.md#1-a-published-config-keeps-its-old-values).

### Routing keys

| Key | Default | Meaning |
| --- | --- | --- |
| `TEXTIFY_PROVIDER` | `log` | Default provider, or a comma list that shares the traffic |
| `TEXTIFY_FALLBACK_PROVIDER` | | Backup providers, used after every default provider |
| `TEXTIFY_FALLBACK_ON_TIMEOUT` | `false` | Move on after a timeout or unreadable reply. Can send twice |
| `TEXTIFY_FALLBACK_ON_SERVER_ERROR` | `true` | Move on after HTTP 5xx (not 504) |
| `TEXTIFY_STRATEGY` | `round_robin` | `round_robin`, `weighted` or `failover` |
| `TEXTIFY_WEIGHTS` | | For `weighted`, such as `mimsms:70,revesms:30` |
| `TEXTIFY_STRICT_VIA` | `false` | `via()` uses only what you name |
| `TEXTIFY_ROUTING_MAX_SECONDS` | `55` | Time limit for trying providers for one SMS |
| `TEXTIFY_CACHE_STORE` | | Cache store for routing state. Empty uses the app default |
| `TEXTIFY_CIRCUIT_BREAKER` | `true` | Pause a failing provider |
| `TEXTIFY_CIRCUIT_BREAKER_THRESHOLD` | `3` | Failures before the pause |
| `TEXTIFY_CIRCUIT_BREAKER_COOLDOWN` | `60` | Seconds the pause lasts |
| `TEXTIFY_MISSING_SENDER` | `default` | `default` or `skip`, see [sender names](#sender-names) |

A mistake here never stops the app. It is logged as a warning when you send, and the setting uses its default. An unknown
provider name is dropped. `send()` throws if no provider is left, also when the unknown name stands next to only `log` or
`array`.

### Logging, events and message rules

| Key | Default | Meaning |
| --- | --- | --- |
| `TEXTIFY_LOGGING_ENABLED` | `true` | `false` silences per-message logs. Configuration and routing warnings stay |
| `TEXTIFY_LOG_SUCCESSFUL` | `false` | Log sent SMS |
| `TEXTIFY_LOG_FAILED` | `true` | Log failed SMS |
| `TEXTIFY_LOG_CHANNEL` | | Channel for package logs. Empty uses the app default (`single` for the `log` provider) |
| `TEXTIFY_EVENTS_ENABLED` | `true` | Dispatch the [events](#events) |
| `TEXTIFY_MESSAGE_REQUIRED` | `true` | Refuse an empty message |
| `TEXTIFY_MESSAGE_MIN_LENGTH` | `1` | Shortest message, in characters |
| `TEXTIFY_MESSAGE_MAX_LENGTH` | | Longest message, in characters. Empty means no limit |

> [!WARNING]
> The `log` provider writes the full message text, one-time codes included, to your log. The package's attempt log holds
> the phone number. In error messages, an echoed message text of 6 characters or more is replaced by `[message]`, but the
> raw gateway response is not filtered.

The keys for [activity tracking](#activity-tracking) and [queues](#queues) are in their sections.

## Sending SMS

```php
use DevWizard\Textify\Facades\Textify;

Textify::send('01712345678', 'Your code is 123456');

Textify::to('01712345678')
    ->message('Your code is 123456')
    ->from('MyApp')
    ->via('mimsms')
    ->send();
```

The third argument of `send()` is the [sender name](#sender-names). `to()`, `message()`, `from()`, `via()` (alias
`driver()`) and `fallback()` each return a copy, so chain them.

### Bulk sending

A list returns an array of responses.

```php
use DevWizard\Textify\Facades\Textify;

Textify::send(['01712345678', '01887654321'], 'Same text for all');

Textify::send([
    ['to' => '01712345678', 'message' => 'Hello John'],
    ['to' => '01887654321', 'message' => 'Hello Jane', 'from' => 'MyApp', 'metadata' => ['order' => 7]],
]);
```

Every item is checked before anything is sent, and a bad item throws a `TextifyException`. A single message with `to` and
`message` keys must still be wrapped in a list. If an exception happens after the first message, that message gets a
failed response and the rest are still sent, so check every response.

> [!WARNING]
> Do not send the whole list again after an error or a stopped process. Earlier messages are already out. Use `queue()`
> if you need to resume.

### Responses

A failed SMS usually returns a failed response. It throws when a bulk list is malformed or no provider can be used.
`isSuccessful()` means the gateway accepted the SMS, not that the phone received it. The other methods are in the
[API reference](#api-reference).

### Balance and delivery status

```php
use DevWizard\Textify\Exceptions\TextifyException;
use DevWizard\Textify\Facades\Textify;

try {
    $balance = Textify::getBalance('revesms');
} catch (TextifyException $e) {
    logger()->warning($e->getMessage());
}

$response = Textify::send('01712345678', 'Hello');

if ($response->isSuccessful()) {
    $status = Textify::getProvider($response->getProvider())->getDeliveryStatus($response->getMessageId());
}
```

[Providers](#providers) shows which support them. Without a name, `getBalance()` uses the first default provider. It
throws when the balance cannot be read. `getDeliveryStatus()` returns `unknown` when the status cannot be read or is not
supported; Twilio throws a `TextifyException` instead, and Vonage always returns `pending`. Sending through
`getProvider()` skips routing and fallback.

## Provider routing

Every SMS from `send()`, `queue()` and notifications goes through the router. It picks a provider and tries the next one
when that is safe.

- Active (`TEXTIFY_PROVIDER`): shares the normal traffic.
- Reserve (`TEXTIFY_FALLBACK_PROVIDER`): used after every active provider failed, in the order you list them.

| You want | Set in `.env` |
| --- | --- |
| One provider with backups | `TEXTIFY_PROVIDER=mimsms`, `TEXTIFY_FALLBACK_PROVIDER=revesms,bulksmsbd` |
| Equal load on two, one in reserve | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_FALLBACK_PROVIDER=bulksmsbd` |
| 70/30 load | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_STRATEGY=weighted`, `TEXTIFY_WEIGHTS=mimsms:70,revesms:30` |
| Always the first, others only on failure | `TEXTIFY_PROVIDER=mimsms,revesms`, `TEXTIFY_STRATEGY=failover` |
| Never show another brand name | `TEXTIFY_MISSING_SENDER=skip`, with [names in `senders`](#sender-names) |

`round_robin` (the default) takes turns, with a counter in the cache shared by all workers. `weighted` draws the first
provider by weight and keeps the listed order for the rest; a provider without a weight is never drawn first. `failover`
keeps the listed order.

If the active group (or `via()`) is only `log` or `array`, nothing else is used. Next to or behind a real provider they
are ignored, because they would report an unsent SMS as sent.

### via() and fallback()

With `TEXTIFY_PROVIDER=mimsms,revesms` and `TEXTIFY_FALLBACK_PROVIDER=bulksmsbd`:

| Code | Providers that can be used |
| --- | --- |
| `Textify::send(...)` | mimsms and revesms, then bulksmsbd |
| `Textify::via('revesms')` | revesms, then mimsms, then bulksmsbd |
| `Textify::via('revesms')` with `TEXTIFY_STRICT_VIA=true` | revesms only |
| `Textify::via('revesms')->fallback([])` | revesms only |
| `Textify::via('revesms')->fallback('esms')` | revesms, then esms |
| `Textify::fallback([])` | mimsms and revesms |

`fallback()` replaces the reserve for this call, also when `strict_via` is on. Unknown names are ignored with a warning.
If no name given to `fallback()` is known, the configured reserve stays. `via()` throws if no name is known.

### Sender names

Gateways approve sender (masking) names one by one. List yours in `config/textify.php`:

```php
'senders' => [
    'acme' => ['mimsms' => 'ACME', 'bulksmsbd' => '8809612345678', 'revesms' => 'ACME BD'],
],
```

| You write | Name used by provider P |
| --- | --- |
| no `from()`, or a blank one | P's own `sender_id` (`from` for Twilio and Vonage) |
| `from('ACME')`, not a key in `senders` | `ACME` for every provider |
| `from('acme')`, a key in `senders` | `senders.acme.P` |
| `from(['mimsms' => 'ACME', 'revesms' => 'ACME BD'])` | the entry for P |

Keys must match exactly; a mistyped key is sent as typed. A key may hold spaces, so if your code already calls
`from('My Shop')`, add a `'My Shop'` entry and change no code. If P has no entry, `TEXTIFY_MISSING_SENDER=default` sends
with P's own sender and logs a warning, and `skip` moves on. If all are skipped, the error code is
`SENDER_NOT_CONFIGURED` and nothing is sent. The same forms work in bulk lists, queued SMS and notifications.

### Failures

| Failure reason | Next provider? | Circuit breaker |
| --- | --- | --- |
| `CONNECTION_FAILED`, `NETWORK_ERROR`, `RATE_LIMIT_EXCEEDED` | Yes | Counts |
| `SERVER_ERROR` (5xx except 504) | Yes, unless `TEXTIFY_FALLBACK_ON_SERVER_ERROR=false` | Counts |
| `INSUFFICIENT_BALANCE`, `AUTHENTICATION_FAILED` (bad key, blocked IP) | Yes | Opens at once |
| `SENDER_REJECTED`, `PROVIDER_ERROR` (other rejection, HTTP 4xx) | Yes | No effect |
| `PROVIDER_UNAVAILABLE` (missing keys or SDK) | Yes | No effect |
| `TIMEOUT`, `UNCONFIRMED` (unreadable reply) | Only with `TEXTIFY_FALLBACK_ON_TIMEOUT=true` | Counts |
| `INVALID_PHONE_NUMBER` from the gateway, `INVALID_MESSAGE_CONTENT` | No | No effect |
| A gateway code the package does not know | No | No effect |

> [!WARNING]
> After a timeout the gateway may already have sent the SMS. `TEXTIFY_FALLBACK_ON_TIMEOUT=true` can deliver it twice,
> for example two one-time codes. A gateway can also rarely accept an SMS and still answer 5xx. Set
> `TEXTIFY_FALLBACK_ON_SERVER_ERROR=false` if a duplicate is worse than a lost SMS.

- A provider that cannot accept the number's format is passed over, since nothing was sent.
- `getErrorCode()` keeps the gateway's own code and `getFailureReason()` has the reason above. For `UNCONFIRMED` and
  `PROVIDER_UNAVAILABLE` the error code is `PROVIDER_ERROR`. So it is for `AUTHENTICATION_FAILED` and
  `RATE_LIMIT_EXCEEDED` when the gateway gave no code of its own or the SDK threw.
- If every provider fails, you get the last response. `getAttempts()` lists each provider tried.
- If no provider can be created (for example keys are missing), `send()` throws.
- A Twilio or Vonage entry without its SDK is still tried. Its install hint can become the final error message; the other
  failures are in `getAttempts()` and in the log.
- A further provider starts only if the time used plus its `timeout` fits in `TEXTIFY_ROUTING_MAX_SECONDS`. With
  `TEXTIFY_FALLBACK_ON_TIMEOUT=true`, set shorter timeouts such as `MIMSMS_TIMEOUT=15`: two 30 second waits do not fit.

### Gateway codes

| Gateway | What is recognised |
| --- | --- |
| DhorolaSMS, REVE, SAS, BulkSMSBD | Their common codes. REVE and SAS code `1` (request rejected) moves on. Other BulkSMSBD codes starting with 1 count as `PROVIDER_ERROR` |
| Alpha SMS | Its documented codes. Invalid number (416) and content (414, 415, 420) do not move on. Other codes stop |
| MiMSMS, eSMS | Balance, key, sender and other stated rejections move on. The reason is read from the reply |
| Twilio, Vonage | Errors from the SDK |

For MiMSMS and eSMS, an empty or unreadable reply, or one that says the status is unknown, does not move on.

To teach the router another code, add it to the provider's entry. Take it from your gateway's documentation:

```php
'alphasms' => [
    // ...
    'error_codes' => ['YOUR_CODE' => 'INSUFFICIENT_BALANCE'],
],
```

The values are the failure reasons above.

### Circuit breaker

It works when more than one provider can be used, and its state is shared through the cache under the provider name.

- After `TEXTIFY_CIRCUIT_BREAKER_THRESHOLD` counted failures within the cooldown, the provider moves to the end of the
  list. It is still tried if all others fail.
- After `TEXTIFY_CIRCUIT_BREAKER_COOLDOWN` seconds, one SMS tests it, and success brings it back. A changed account under
  the same name stays paused until then.
- With several servers, use a shared cache store (`TEXTIFY_CACHE_STORE`). If the cache fails, sending continues.
- With the `database` cache store, a send inside a database transaction does not write routing state: round robin starts
  at random, and the breaker is read but not updated. Reading an expired entry still deletes its row, which stays locked
  until the transaction ends. A store such as `redis` avoids this.

### Two accounts on one driver

```php
'providers' => [
    'mimsms' => [/* first account */],
    'mimsms_otp' => ['driver' => 'mimsms', /* second account */],
],
```

A built-in provider reports the config key as its name, in the response, events, logs and activity rows.

## Notifications

Add `textify` to `via()` and write `toTextify()`:

```php
<?php

namespace App\Notifications;

use DevWizard\Textify\Notifications\TextifyMessage;
use Illuminate\Notifications\Notification;

class OrderShipped extends Notification
{
    public function __construct(public readonly string $orderNumber) {}

    public function via(object $notifiable): array
    {
        return ['textify'];
    }

    public function toTextify(object $notifiable): TextifyMessage
    {
        return TextifyMessage::create("Order #{$this->orderNumber} has shipped.")
            ->driver(['mimsms', 'alphasms'])
            ->from(['mimsms' => 'MyStore', 'alphasms' => 'MyStore BD']);
    }
}
```

```php
use App\Notifications\OrderShipped;
use Illuminate\Support\Facades\Notification;

$user->notify(new OrderShipped('1001'));

Notification::route('textify', '01712345678')->notify(new OrderShipped('1001'));
```

`driver()` and `from()` are optional, take one value or several, and work as in [Provider routing](#provider-routing).
`toTextify()` can also return a string, an array with `message` and optionally `from`, `driver` and `metadata`, or `null`
or `''` to send nothing. `ShouldQueue` notifications work as usual.

### Phone number

```php
public function routeNotificationForTextify($notification): ?string
{
    return $this->sms_enabled ? $this->phone_number : null;
}
```

The channel reads the number from one place:

1. `routeNotificationForTextify($notification)`, if the model has it.
2. Otherwise `getTextifyPhoneNumber()`, if the model has it.
3. Otherwise the first filled attribute: `phone_number`, `phone`, `mobile`, `phn`, `mobile_number`, `cell`.

When method 1 or 2 exists, `null` or an empty string means no SMS, and so does `Notification::route('textify', null)`.
Without either method and without a filled attribute, the channel throws a `TextifyException`.

### Failed notifications

A failed SMS does not throw, so a queued notification counts as done and is not retried; the [queue](#queues) settings
of this package do not apply to it. The channel fires Laravel's `NotificationFailed`, and `NotificationSent` still fires:

```php
use DevWizard\Textify\DTOs\TextifyResponse;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Event;

Event::listen(NotificationFailed::class, function (NotificationFailed $event) {
    $response = $event->data['response'] ?? null;

    if ($event->channel === 'textify' && $response instanceof TextifyResponse) {
        logger()->warning('SMS notification failed', ['error' => $response->getErrorMessage()]);
    }
});
```

## Queues

```php
use DevWizard\Textify\Facades\Textify;

Textify::to('01712345678')->message('Your report is ready')->queue();

Textify::to('01712345678')->message('Your report is ready')->queue('sms');
```

Use `to()` and `message()` before `queue()`. Each SMS gets its own job, and it is routed like any other. Without `via()`,
the worker picks the provider when the job runs.

To queue different texts, pass a list:

```php
use DevWizard\Textify\Facades\Textify;

Textify::to([['to' => '01712345678', 'message' => 'Hello John']])->queue();
```

| Key | Default | Meaning |
| --- | --- | --- |
| `TEXTIFY_QUEUE_CONNECTION` | | Empty uses the app default connection |
| `TEXTIFY_QUEUE_NAME` | | Empty uses the connection's default queue |
| `TEXTIFY_QUEUE_TRIES` | `3` | Job attempts |
| `TEXTIFY_QUEUE_BACKOFF` | `10,30,60` | Seconds between retries, one number or a comma list |
| `TEXTIFY_QUEUE_TIMEOUT` | `60` | Longest job run time in seconds |
| `TEXTIFY_QUEUE_DELAY` | `0` | Seconds before a queued SMS is processed |
| `TEXTIFY_QUEUE_COOLDOWN` | `0` | Extra seconds between the SMS of one bulk `queue()` call (5 gives 0s, 5s, 10s) |
| `TEXTIFY_QUEUE_RETRY_CONNECTION_ERRORS` | `true` | Retry when the gateway was never reached (DNS, refused, SSL, connect timeout) |
| `TEXTIFY_QUEUE_RETRY_SERVER_ERRORS` | `true` | Retry after 5xx (not 504) |
| `TEXTIFY_QUEUE_RETRY_TIMEOUTS` | `false` | Retry after a timeout or unreadable reply. The SMS may be sent already |
| `TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS` | `false` | Retry after a rejection (bad key, IP not allowed, no balance) |

An invalid number or text is never retried. If any attempt may have sent the SMS, only the `TIMEOUTS` switch decides. A
job is also retried when an earlier provider could be retried (for example it was unreachable) and the last one rejected
the SMS with a known reason. A job that is not retried fails at once: it shows in `failed_jobs` and fires
`TextifyJobFailed`.

Keep `TEXTIFY_QUEUE_TIMEOUT` above `TEXTIFY_ROUTING_MAX_SECONDS` and above each provider's `timeout`, or the worker can
kill the job in the middle of a request.

> [!WARNING]
> Keep the queue connection's `retry_after` (on SQS, the visibility timeout) above `TEXTIFY_QUEUE_TIMEOUT`, or a second
> worker can send the same SMS again.

## Events

| Event (`DevWizard\Textify\Events`) | When | Properties |
| --- | --- | --- |
| `TextifySending` | Before a provider sends | `message`, `provider` |
| `TextifySent` | A provider accepted the SMS | `message`, `response`, `provider` |
| `TextifyFailed` | A provider failed. Once per provider tried, even if the next one succeeds | `message`, `response`, `provider`, `exception` (only when the send threw) |
| `TextifyJobFailed` | A queued job failed for good | `message`, `provider`, `exception` |

```php
use DevWizard\Textify\Events\TextifyFailed;
use Illuminate\Support\Facades\Event;

Event::listen(TextifyFailed::class, function (TextifyFailed $event) {
    logger()->warning('SMS attempt failed', [
        'provider' => $event->provider,
        'error' => $event->response->getErrorMessage(),
    ]);
});
```

> [!WARNING]
> Do not send the SMS again from a `TextifyFailed` listener. Routing already tries the next provider, and your resend can
> deliver the SMS twice.

> [!WARNING]
> Do not log `$event->exception->getMessage()`, or the message of `TextifyJobFailed::getException()`. On Guzzle 7 it can
> hold the request URL with your API key. Use `$event->response->getErrorMessage()`, or `getErrorMessage()` on
> `TextifyJobFailed`, which also has `getMetadata()`.

- No `TextifyFailed` fires when no provider was asked to send: an invalid number, no sender name with
  `TEXTIFY_MISSING_SENDER=skip`, or a provider that could not be created. Check the response too.
- A message refused by the [message rules](#logging-events-and-message-rules) fires no `TextifyFailed`.
- A queued listener of `TextifyFailed` or `TextifyJobFailed` receives a `TextifyException` copy of the exception.
- An error thrown by a `TextifySent` listener does not turn a sent SMS into a failure.

## Activity tracking

Tracking is off by default. To store SMS in your database, create the table:

```bash
php artisan textify:table
php artisan migrate
```

Then turn tracking on in `.env`:

```env
TEXTIFY_ACTIVITY_TRACKING_ENABLED=true
```

| Key | Default | Meaning |
| --- | --- | --- |
| `TEXTIFY_ACTIVITY_TRACKING_ENABLED` | `false` | Store each SMS |
| `TEXTIFY_ACTIVITY_DRIVER` | `database` | `database`, `file` or `null` |
| `TEXTIFY_ACTIVITY_RETENTION_DAYS` | `90` | Age at which `textify:prune` deletes rows |

A message refused by the message rules leaves no row. Otherwise there is one row per provider tried, with the status `sending`, `sent` or `failed`. The gateway's message ID is in
`metadata.provider_message_id`. The `file` driver writes JSON lines to `storage/logs/textify-activities.log`; queries and
pruning work with `database` only.

> [!WARNING]
> Activity rows store the full message text, one-time codes included. Limit who can read the table.

> [!WARNING]
> If `database/migrations` holds both `*_create_textify_table.php` and `*_create_textify_activities_table.php`, delete the
> duplicate file. Do not roll it back: rolling back the second one drops the table and its history.

```php
use DevWizard\Textify\Models\TextifyActivity;

$failed = TextifyActivity::failed()->byProvider('revesms')->lastDays(7)->latest()->get();

$history = TextifyActivity::whereIn('to', ['01712345678', '8801712345678', '+8801712345678'])->latest()->get();
```

Rows hold the number in the provider's format, so search every form. The scopes are `successful()`, `failed()`,
`byProvider()`, `byStatus()`, `byRecipient()`, `today()` and `lastDays()`. `failed()` includes rows still `sending`.

### Pruning

`textify:prune` deletes old rows. Nothing is deleted until you run or schedule it.

```bash
php artisan textify:prune --days=45
php artisan textify:prune --failed --days=7
php artisan textify:prune --provider=twilio --status=sent --dry-run
```

| Option | Effect |
| --- | --- |
| `--days=` | Age in days. Overrides `TEXTIFY_ACTIVITY_RETENTION_DAYS` |
| `--all` | Any age. Asks first. Cannot be combined with `--days` |
| `--failed`, `--successful` | Only one outcome. `--failed` includes rows stuck in `sending` |
| `--status=`, `--provider=` | Only these values. Repeat the option for more than one |
| `--chunk=` | Rows deleted per query, 1000 by default and 10000 at most |
| `--dry-run` | Count the rows and delete nothing |
| `--force` | Skip the question of `--all` |

Filters combine, so `--failed --provider=twilio` deletes only failed Twilio rows. In a terminal the command shows what
matches and a progress bar; in the scheduler it prints plain text. Schedule it in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('textify:prune')->daily()->withoutOverlapping();
```

## Custom providers

Extend `TextifyProvider`:

```php
<?php

namespace App\Services;

use DevWizard\Textify\DTOs\TextifyMessage;
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Providers\TextifyProvider;

class AcmeSmsProvider extends TextifyProvider
{
    public function getProviderName(): string
    {
        return 'acme';
    }

    protected function getRequiredConfigKeys(): array
    {
        return ['api_key', 'sender_id'];
    }

    protected function getClientConfig(): array
    {
        return ['base_uri' => 'https://api.example.com'] + parent::getClientConfig();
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
                rawResponse: $response,
            );
        }

        return TextifyResponse::failed(
            errorMessage: $response['error'] ?? 'Unknown error',
            errorCode: (string) ($response['code'] ?? 'UNKNOWN'),
            rawResponse: $response,
        );
    }
}
```

Register it in `config/textify.php`:

```php
'providers' => [
    'acme' => [
        'driver' => 'acme',
        'class' => App\Services\AcmeSmsProvider::class,
        'api_key' => env('ACME_SMS_API_KEY'),
        'sender_id' => env('ACME_SMS_SENDER_ID'),
        'timeout' => 15,
        'error_codes' => ['NO_CREDIT' => 'INSUFFICIENT_BALANCE'],
    ],
],
```

- List your gateway's codes in `error_codes`. A code the package does not know stops [routing](#failures).
- An exception that is not a recognised HTTP or connection error counts as "may have been sent", so no other provider is
  tried unless `TEXTIFY_FALLBACK_ON_TIMEOUT=true`.
- `$response->getProvider()` is the config key, while events, logs and activity rows use `getProviderName()`. Keep the two
  the same.
- By default any non-empty number is accepted, `getBalance()` returns `0.0` and `getDeliveryStatus()` returns `unknown`.
  Override them as needed.

A `class` can also replace a built-in driver; it must implement `TextifyProviderInterface`. You can register a provider at
runtime too: `Textify::extend('acme', fn () => new AcmeSmsProvider([...]))`.

## Testing your app

Use the `array` provider. It sends nothing. In `phpunit.xml`:

```xml
<env name="TEXTIFY_PROVIDER" value="array"/>
```

> [!WARNING]
> This does not cover an explicit `via()` or `driver()`. Leave the keys of real providers empty in the test environment,
> or a test can send a real SMS.

```php
<?php

use DevWizard\Textify\Facades\Textify;
use DevWizard\Textify\Providers\ArrayProvider;

beforeEach(fn () => ArrayProvider::clearMessages());

it('sends the code', function () {
    Textify::send('01712345678', 'Your code is 123456');

    $messages = ArrayProvider::getMessages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]['to'])->toBe('01712345678')
        ->and($messages[0]['message'])->toContain('123456');
});
```

Each entry has `id`, `to`, `from`, `message`, `metadata`, `status` and `sent_at`. The `array` provider always succeeds.
To test a failure, mock the facade:

```php
use DevWizard\Textify\DTOs\TextifyResponse;
use DevWizard\Textify\Facades\Textify;

Textify::shouldReceive('send')
    ->once()
    ->andReturn(TextifyResponse::failed('No balance', 'INSUFFICIENT_BALANCE'));
```

In the `testing` environment, a notification without a `driver` uses the `array` provider. Laravel's
`Notification::fake()` works as usual. For `queue()`, call `Queue::fake()` and assert that
`DevWizard\Textify\Jobs\SendTextifyJob` was pushed.

## API reference

<details>
<summary>Public methods of the facade, the response and the provider</summary>

| Method | Returns | What it does |
| --- | --- | --- |
| **`Textify` facade** | | |
| `send(string\|array\|null $to = null, ?string $message = null, string\|array\|null $from = null)` | `TextifyResponse` or array | Send now |
| `sendWithFallback(string $to, string $message, string\|array\|null $from = null)` | `TextifyResponse` | Same as `send()`, kept for v1 code |
| `to(string\|array $contacts)` | manager copy | Set the recipients |
| `message(string $message)` | manager copy | Set the text |
| `from(string\|array $from)` | manager copy | Set the sender name |
| `via(string\|array $driver)`, `driver(...)` | manager copy | Choose providers. Throws if none is known |
| `fallback(string\|array $driver)` | manager copy | Replace the backups. `[]` means none |
| `queue(?string $queueName = null)` | pending dispatch or array | Send on the queue |
| `getBalance(?string $provider = null)` | `float` | Account balance |
| `getProviders()` | `array` | Names of all providers |
| `hasProvider(string $name)` | `bool` | Whether the name is known |
| `getProvider(string $name)` | `TextifyProviderInterface` | The provider, without routing |
| `getDriver(?string $name = null)` | `TextifyProviderInterface` | No name means the first default |
| `extend(string $name, TextifyProviderInterface\|Closure $provider)` | manager | Register a provider |
| `manager()` | `TextifyManagerInterface` | The shared manager |
| **`DTOs\TextifyResponse`** | | |
| `isSuccessful()`, `isFailed()` | `bool` | Whether the gateway accepted the SMS |
| `getMessageId()` | `?string` | Gateway message ID |
| `getStatus()` | `?string` | Status such as `sent` or `queued` |
| `getCost()` | `?float` | Cost, when the gateway reports it |
| `getErrorCode()`, `getErrorMessage()` | `?string` | Error code and text |
| `getFailureReason()` | `?string` | [Failure reason](#failures) |
| `getProvider()` | `?string` | Provider that sent it, or the last one tried |
| `getAttempts()` | `array` | `provider`, `error_code`, `failure_reason` per provider tried |
| `getRawResponse()`, `getMetadata()` | `array` | Gateway reply |
| `toArray()` | `array` | All fields |
| `static success(?string $messageId = null, ?float $cost = null, ?string $status = null, array $rawResponse = [])` | `TextifyResponse` | For custom providers |
| `static failed(?string $errorMessage = null, ?string $errorCode = null, array $rawResponse = [], ?string $failureReason = null)` | `TextifyResponse` | For custom providers |
| **`DTOs\TextifyMessage`** (what a provider gets) | | |
| `static create(string $to, string $message, ?string $from = null, array $metadata = [])` | `TextifyMessage` | New message |
| **`Notifications\TextifyMessage`** | | |
| `static create(string $message, string\|array\|null $from = null, string\|array\|null $driver = null, array $metadata = [])` | message | New notification message |
| **`Contracts\TextifyProviderInterface`** | | |
| `send(TextifyMessage $message)` | `TextifyResponse` | Send one SMS without routing |
| `sendBulk(array $messages)` | `array` | Send each `TextifyMessage` without routing |
| `getDeliveryStatus(string $messageId)` | `string` | Delivery status |
| `getBalance()` | `float` | Account balance |
| `getName()` | `string` | Provider name |
| `supportsCountry(string $countryCode)` | `bool` | Whether the country is supported |
| `validatePhoneNumber(string $phoneNumber)` | `bool` | Whether the number is accepted |
| `formatPhoneNumber(string $phoneNumber)` | `string` | The number in the gateway's format |
| `getConfig()` | `array` | Settings, credentials included |
| `setConfig(array $config)` | `void` | Merge settings and rebuild the client |

</details>

## Troubleshooting

Start with `php artisan textify:routing` and your log.

| Problem | Look at |
| --- | --- |
| The response is successful but no SMS arrives | `TEXTIFY_PROVIDER` may still be `log` |
| `No usable SMS provider` | A misspelt provider name, or a reserve with only `log` or `array` |
| `Failed to create SMS provider` | A missing key in `.env` |
| The backup is not tried | The [failure table](#failures): timeouts and unknown codes stop |
| `CONNECTION_FAILED` after upgrading | The gateway's certificate, the address and the port |
| A `.env` change has no effect | Cached config, or queue workers that were not restarted |

## Upgrading

Coming from v1, read [UPGRADING.md](UPGRADING.md) before you update. Some changes can stop or redirect SMS.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Run the package's tests with `composer test`.

## Security

See [the security policy](../../security/policy) to report a vulnerability.

## Credits

- [IQBAL HASAN](https://github.com/devwizardhq)
- [All contributors](../../contributors)

## License

The MIT License (MIT). See [LICENSE.md](LICENSE.md).
