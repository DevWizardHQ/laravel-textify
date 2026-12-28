# Upgrading from v1 to v2

## Security

Every v1 release (v1.0.0 to v1.11.0) has some of these problems. v2 fixes them, except where noted.

-   **SQL injection in `updateStatus()`** of the database tracker and logger. The package never calls it itself. You are
    exposed only if your app passes outside data to it as metadata.
-   **API keys in logs on Guzzle 7.** For gateways that send the key in the URL, a failed request could put the URL, with
    the key, phone number and message text, in logs, `errorMessage`, events and activity rows. This affects BulkSMSBD and
    Dhorola in every v1 release, and REVE (key and secret) up to v1.3.1.
    **If you used one of them: change the API key, and delete old logs and activity error messages that hold it.**
-   **Certificate checks were off by default** for BulkSMSBD (all v1), Dhorola, MimSMS, eSMS and Alpha SMS (v1.1.2 to
    v1.11.0), REVE (v1.1.2 to v1.8.0) and SAS (v1.8.0 to v1.11.0).
-   **Plain `http` by default:** BulkSMSBD (all v1), SAS (v1.8.0 to v1.11.0) and REVE (from v1.4.0).

A published config keeps its own values, so also read sections 1, 5 and 6.

## Checklist

1. `composer require devwizardhq/laravel-textify:^2.0`
2. If you published `config/textify.php`, compare it with the package file.
3. In that file and in `.env`, check every `VERIFY_SSL` value and base URL.
4. Restart your queue workers.
5. Run `php artisan textify:routing` and fix what it reports.
6. Send one real test SMS from each provider you use: `php artisan textify:test --driver=NAME`.

The changes below are ordered by how likely they are to affect your app.

## 1. A published config keeps its old values

**Who:** you published `config/textify.php` in v1.
**What:** your `providers` and `logging` sections are used as they are. New top-level settings (`routing`, `senders`,
`missing_sender`, `fallback_on_server_error`) come from the package.
**Do:**

-   Remove `verify_ssl => env(..., false)` defaults (use `true`).
-   Change `http://bulksmsbd.net` to `https://bulksmsbd.net`, and `http://sms.sasbulksms.com:3040` to
    `https://sms.sasbulksms.com:3050`.
-   For REVE, change `http://apismpp.revesms.com` to `https://smpp.revesms.com:7790` in `base_uri` and to
    `https://smpp.revesms.com` in `balance_uri`.
-   Change `'log_channel' => env('TEXTIFY_LOG_CHANNEL', 'stack')` to `env('TEXTIFY_LOG_CHANNEL')`, or logs go to `stack`.
-   Add `timeout` and `connect_timeout` to the `twilio` entry, or `TWILIO_TIMEOUT` and `TWILIO_CONNECT_TIMEOUT` do nothing.
-   Copy the new `routing`, `senders` and `missing_sender` sections if you want to edit them.
-   A config published before v1.10 has no `retention_days` in `activity_tracking`. Add
    `'retention_days' => env('TEXTIFY_ACTIVITY_RETENTION_DAYS', 90),` or `textify:prune` deletes nothing unless you pass
    `--days`.

## 2. `send()` and notifications now use the fallback

**What:** in v1 only `sendWithFallback()` and part of the queue used `TEXTIFY_FALLBACK_PROVIDER`. Now every SMS does.
`sendWithFallback()` is the same as `send()`.
**Who:** you set a fallback provider.
**Do:** check that the fallback provider may send all your SMS. Use `->fallback([])` for a message that must not move.
Remove your own retry loops, and do not resend from a `TextifyFailed` listener.

## 3. More failures move to the next provider, some no longer do

**Who:** you have more than one provider.
**What:**

-   HTTP 5xx (not 504) moves to the next provider. A gateway can rarely accept an SMS and still answer 5xx. Set
    `TEXTIFY_FALLBACK_ON_SERVER_ERROR=false` to stop this.
-   Rejections from REVE, SAS, BulkSMSBD, Dhorola, Alpha SMS, Twilio and Vonage with a known code now move on. So do
    MiMSMS and eSMS rejections that state a reason (balance, key, sender and others). REVE and SAS code `1` (request
    rejected) moves on. A provider is paused at once only for a balance or authentication problem.
-   Empty or unreadable replies, and replies that say the status is unknown, do not move on.
-   A timeout or an unreadable reply does not move on, because the SMS may be out.
-   A custom provider that throws an unrecognised exception no longer triggers the fallback.
-   A gateway code the package does not know stops the chain.
-   Several default providers share the traffic. A circuit breaker pauses a failing provider.

**Do:** list your custom or unmapped codes in the provider's `error_codes`, but not for eSMS: it reports no codes, and
the key `unknown` covers every reply without one. See [Provider routing](https://github.com/DevWizardHQ/laravel-textify/blob/main/README.md#provider-routing).

A reserve whose SDK is missing (Twilio, Vonage) is still tried. Its install hint becomes the final error message. The
main gateway's failure is in `$response->getAttempts()`. `php artisan textify:routing` reports the missing SDK.

A mistyped `TEXTIFY_PROVIDER` next to only `log` or `array` now throws, or uses a real fallback provider. It no longer
sends through `log` or `array`.

A throttled Vonage SMS fails at once and is not resent. Its failure reason is `RATE_LIMIT_EXCEEDED` and its error code is
`PROVIDER_ERROR`.

## 4. `via()` may move on to another provider

**Who:** you use `via()` or `driver()`, also in notifications.
**What:** `via('revesms')` tries REVE first, then your other default providers, then the fallback.
**Do:** for one provider only, use `->via('revesms')->fallback([])`, or set `TEXTIFY_STRICT_VIA=true` (an explicit
`fallback()` still applies). `via()` with only unknown names now throws at once.

## 5. TLS certificates are verified by default

**Who:** you did not publish the config, or removed the `verify_ssl` defaults.
**What:** a gateway with a bad certificate fails with `CONNECTION_FAILED`. A custom provider or a config entry without
`verify_ssl` is now verified too.
**Do:** fix the certificate or the server's CA bundle. `*_VERIFY_SSL=false` turns the check off and is not safe.
Vonage always verifies.

## 6. BulkSMSBD uses POST, and `https` is the default for BulkSMSBD, SAS and REVE

**Who:** you use these providers.
**What:** BulkSMSBD send and balance requests are POST with form fields, so the key, number and text are no longer in the
URL. POST is kept across 301 and 302 redirects. A text reply with a negative word is no longer read as success. SAS uses
port 3050. REVE uses `https://smpp.revesms.com:7790`, and `https://smpp.revesms.com` for the balance: the old balance
address answered 404 on 2026-12-28.
**Do:** if you set a `base_uri` proxy for BulkSMSBD, let it accept POST. Without your own base URL, check that your server
can reach the `https` address and port. An `http` value in `.env` or in a published config stays `http`.

## 7. Notification routing

-   When your model has `routeNotificationForTextify()` or `getTextifyPhoneNumber()`, a `null` or empty result means no
    SMS. The other method and the phone attributes are not tried. `send()` returns `null`.
-   `Notification::route('textify', ...)` now works. A `null` or empty number sends no SMS.
-   Metadata from the notification is now passed on. A protected `getMetadata()` on your data object is ignored.
-   The message `"0"` is now sent.
-   A failed SMS still does not throw. It now fires Laravel's `NotificationFailed` (channel `textify`, data
    `response`). `NotificationSent` still fires.
-   On Laravel 12, when a non-queued notification uses `['textify', 'mail']` and the SMS fails, a mail failure right
    after it fires no `NotificationFailed` of its own. The mail exception is still thrown.

## 8. `fallback()` returns a copy

**Who:** you call `fallback()` and then send from the old object.
**What:** `fallback()` no longer changes the shared instance.
**Do:** chain it: `Textify::fallback('dhorola')->send(...)`.

## 9. `TextifyFailed` fires once per provider tried

**Who:** you listen to it.
**Do:** never resend from it. For the final result use the response or `TextifyJobFailed`. Do not log the exception's
message: on Guzzle 7 it can hold your API key.

## 10. Twilio and Vonage no longer report `delivered` on send

**Who:** you read `getStatus()`.
**What:** Vonage returns `sent`. Twilio returns `queued` or `sent`. A Twilio `failed` or `undelivered` reply is a failure.
**Do:** use `isSuccessful()` to check that the SMS was accepted.

## 11. `getBalance()` throws when it cannot read the balance

**Who:** you check balances.
**What:** it returned `0.0` or a wrong number before. eSMS now always throws.
**Do:** catch `TextifyException`.

## 12. Queued SMS

-   Jobs queued by v2 with several providers cannot run on a v1 worker. **Restart all workers when you deploy.**
-   Jobs queued by v1 still run. A job queued for one provider can now move on to your other providers under a v2
    worker.
-   Without `via()`, the worker chooses the provider when the job runs.
-   An SMS that may be out (timeout, unreadable reply) is retried only with `TEXTIFY_QUEUE_RETRY_TIMEOUTS=true`, even if
    `TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS=true`.
-   A job is also retried when an earlier provider could be retried and the last one rejected it.
-   A manager you build yourself with `new TextifyManager([...])` queues its own provider names. Other runtime overrides
    of its config do not follow the job.

## 13. Bulk sends and sender names

-   Every item is checked before anything is sent. A bad item throws `TextifyException`. Numbers given as integers are
    cast to strings. A single `['to' => ..., 'message' => ...]` without an outer list throws.
-   `from()` now applies to bulk arrays with `to`/`message`, where v1 ignored it.
-   A blank `from()` means the provider's default.
-   If `from()` text matches a key in `senders`, it is replaced per provider.
-   An exception after the first message now becomes a failed response for that message, and the rest are sent. Check
    every response. Do not send the whole list again.

## 14. Logging and events settings now work

-   `TEXTIFY_LOGGING_ENABLED=false` and `TEXTIFY_EVENTS_ENABLED=false` are now honoured.
-   Package logs follow `TEXTIFY_LOG_CHANNEL`. It also sets the `log` provider's channel. The default is now your app's
    default channel.
-   Tracker and logger database errors log the SQLSTATE, not the SQL with the message text.

## 15. `textify:test` exits with 1 when the SMS fails

It also uses only the provider you name with `--driver`, without fallback.

## 16. Activity tracking

-   If your app has both `*_create_textify_table.php` and `*_create_textify_activities_table.php` in
    `database/migrations`, delete the duplicate file. **Do not roll it back:** rolling back the second one drops the table
    and its history.
-   `updateStatus()` now works on SQLite and PostgreSQL. Model events fire when it saves.
-   Rows may have `metadata.provider_message_id`.
-   One failed request leaves one row.
-   `getStats()['failed']` no longer counts `sending` rows.
-   `textify:prune` refuses a boolean `retention_days`.
-   `textify:table` publishes `*_create_textify_table.php` and never adds a second migration. `vendor:publish` reuses a
    `*_create_textify_activities_table.php` file.

## 17. Other behaviour changes

-   BulkSMSBD replies with `response_code` 202 are now successful. A plain text reply is judged by its first number.
-   An error thrown by a listener after a successful send no longer turns it into a failure.
-   Runtime changes to `config('textify...')`, provider settings included, take effect at the next send in the same
    process. Providers added at runtime work. Queued jobs use the worker's config. A changed account keeps an open circuit
    breaker until the cooldown ends.
-   A built-in provider reports its config key as its name, in events, logs, activity rows and `rawResponse`. Update
    filters that used the driver name for a second account.
-   With the `database` cache store, a send inside a database transaction does not write routing state: round robin
    starts at random, and the breaker is read but not updated.
-   An SMS text of 6 characters or more that a gateway echoes in an error message is replaced by `[message]`. The raw
    response is not filtered.
-   `getBalance()`, `getDriver()` and `getProvider()` use the first default provider when several are set.
-   Timeouts and `verify_ssl` given as `.env` strings work. All HTTP providers honour `connect_timeout`.
-   Twilio and Vonage accept spaces, dashes, dots and brackets in numbers. Bangla goes to Vonage as unicode. The Vonage
    cost is the sum of all parts.
-   Alpha, MimSMS, eSMS and REVE accept 10 digit numbers starting with 1. A blank REVE or MimSMS sender uses the default.
-   Message length counts characters, not bytes.
-   Without its SDK, Twilio or Vonage returns, for any number, a failed response with `getFailureReason()`
    `PROVIDER_UNAVAILABLE`.
-   `TextifyFailed` now carries the number in the provider's format, also when the send threw.
-   REVE and SAS delivery codes `101`, `108`, `109` and `-42` give `unknown`.
-   A `class` set on a built-in driver is now used. It must implement `TextifyProviderInterface`.
-   Queued listeners of failure events now run. They get a `TextifyException` copy of the exception.

## 18. If you extend or implement package classes

-   `TextifyManagerInterface`: `send`, `from`, `via`, `driver` and `fallback` accept `string|array`, and
    `sendWithFallback()` is new. Update your implementation or your `TextifyManager` subclass.
-   `TextifyManager`: the properties `$defaultProvider` and `$fallbackProvider` are removed. Protected methods such as
    `processSend`, `sendStructuredArray`, `sendToMultiple` and `dispatchQueuedMessage` changed.
-   `Notifications\TextifyMessage`: a subclass that overrides `from()`, `driver()` or `create()`, or declares `$from` or
    `$driver` as `?string`, fails when the class loads.
-   `BaseProvider::setConfig()` rebuilds the HTTP client. A client your provider made itself is replaced.
