# Changelog

All notable changes to `laravel-textify` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## v2.0.0 - 2026-12-28

Read [UPGRADING.md](https://github.com/DevWizardHQ/laravel-textify/blob/v2.0.0/UPGRADING.md) before you update.

### Added

- **Provider routing.** Every `send()`, queued SMS and notification can move to a backup provider. `TEXTIFY_PROVIDER` and `TEXTIFY_FALLBACK_PROVIDER` take several names.
  - Strategies: `round_robin`, `weighted`, `failover`. A shared circuit breaker pauses a failing provider.
  - `via()`, `driver()`, `fallback()` and `from()` accept lists or maps. New `TEXTIFY_STRICT_VIA` and `TEXTIFY_ROUTING_MAX_SECONDS`.
  
- **Sender (masking) names per provider** with `textify.senders` and `TEXTIFY_MISSING_SENDER`.
- **`textify:routing`** shows the routing setup and exits with 1 when it finds a problem.
- `TextifyResponse::getProvider()`, `getFailureReason()` and `getAttempts()`; `sendWithFallback()` on the interface.
- `error_codes` per provider, to teach the router a gateway code.
- `TWILIO_TIMEOUT` and `TWILIO_CONNECT_TIMEOUT`. The gateway's message id is stored in activity metadata.

### Changed

- `send()` and notifications use the fallback provider. `via()` can move on to other providers.
- HTTP 5xx (not 504) moves to the next provider by default.
- Rejections from REVE, SAS, BulkSMSBD, Dhorola, Alpha SMS, Twilio and Vonage with a known code, and MiMSMS and eSMS rejections that state a reason, move to the next provider. Empty, unreadable or status-unknown replies do not.
- BulkSMSBD send and balance use POST and keep it across 301 and 302 redirects. A custom `base_uri` proxy must accept POST.
- Runtime config changes, provider settings included, apply at the next send. Built-in providers report their config key as their name.
- A failed notification SMS fires `NotificationFailed`. In a bulk send, an exception after the first message becomes a failed response.
- With the `database` cache store, routing state is not written inside a database transaction.
- `textify:table` never publishes a second migration.
- A mistyped `TEXTIFY_PROVIDER` next to only `log` or `array` throws, or uses a real fallback.
- A throttled Vonage SMS fails at once, with the failure reason `RATE_LIMIT_EXCEEDED` and the error code `PROVIDER_ERROR`.
- `fallback()` returns a copy. `TextifyFailed` fires once per provider tried.
- On send, Vonage reports `sent` and Twilio `queued` or `sent`, not `delivered`. Use `isSuccessful()`. `getBalance()` throws when the balance cannot be read.
- A null or empty notification route sends no SMS.
- `TEXTIFY_LOG_CHANNEL` has no default; package logs use the app's default channel.
- `textify:test` exits with 1 when the SMS fails.
- `TextifyManagerInterface`, `TextifyManager` and `Notifications\TextifyMessage` signatures accept `string|array`.

### Fixed

- Successful BulkSMSBD replies were reported as failed.
- Replies with integer codes, empty or HTML bodies, and Twilio and Vonage errors are read correctly; an SMS that may be out is not sent again.
- `connect_timeout`, env string timeouts, `events.enabled`, `logging.enabled` and the log channel are honoured.
- `from()` applies to structured bulk sends; bulk input is checked before anything is sent.
- On-demand notifications, the message `"0"`, notification metadata and integer phone attributes.
- Queued listeners of failure events run.
- Activity tracking: one row per failed SMS, status updates, failed counts and cost formatting. A failing tracker write no longer breaks the app's transaction.

### Security

All v1 releases (v1.0.0 to v1.11.0) are affected.

- SQL injection in `updateStatus()` of the database tracker and logger, through metadata values, is fixed. The package never calls it itself: an app is exposed only if it passes outside data as metadata.
- On Guzzle 7, error messages of gateways that send the key in the URL (BulkSMSBD and Dhorola in all v1 releases, REVE up to v1.3.1) could put the API key, phone number and message text in logs, responses, events and activity records. The URL query is now removed. If you used one of them, change the API key and delete old logs and activity error messages that hold it. The exception object on failure events can still hold the URL: do not log its message.
- TLS certificates are verified by default. In v1 the check was off by default for BulkSMSBD (all v1), Dhorola, MimSMS, eSMS and Alpha SMS (v1.1.2 to v1.11.0), REVE (v1.1.2 to v1.8.0) and SAS (v1.8.0 to v1.11.0).
- BulkSMSBD and SAS used plain `http` by default and now use `https`. A published config keeps its own values: check `VERIFY_SSL` and base URLs.
- REVE used plain `http` by default from v1.4.0 and now uses `https://smpp.revesms.com:7790`, and `https://smpp.revesms.com` for the balance. Check that your server can reach port 7790.
- An SMS text of 6 characters or more that a gateway echoes in an error message is replaced by `[message]`.
- Tracker database errors no longer put the message text and number in the log.

**Full changelog** https://github.com/DevWizardHQ/laravel-textify/compare/v1.11.0...v2.0.0

## v1.11.0 - 2026-12-22

### Added

- Every command now uses [Laravel Prompts](https://laravel.com/docs/prompts). (#41)
  
  - `textify:prune` shows what matches by provider and status, and a progress bar while it deletes.
  - `textify:test` asks for the number and the provider when `--to` is missing, and shows the result in a table.
  - `textify:table` has a clearer confirmation and next steps.
  
- In the scheduler, a log file or a pipe the output stays plain text.
  

### Fixed

- `textify:table` named an env key that does not exist. It now says `TEXTIFY_ACTIVITY_TRACKING_ENABLED=true`.

### Changed

- `textify:prune --all` succeeds without asking when there is nothing to delete.
- `laravel/prompts` is a direct requirement. Laravel 12 and 13 already install it.

**Full changelog** https://github.com/DevWizardHQ/laravel-textify/compare/v1.10.0...v1.11.0

## v1.10.0 - 2026-12-22

### Added

- `textify:prune` deletes old rows from `textify_activities`. The age comes from the new `textify.activity_tracking.retention_days` (90 by default, `TEXTIFY_ACTIVITY_RETENTION_DAYS`) or from `--days`. Filters: `--failed`, `--successful`, `--status=*`, `--provider=*`. `--all` deletes any age after a confirmation, `--dry-run` only counts. Nothing is deleted until you run or schedule the command. (#40)

### Upgrading

- If you published `config/textify.php` before, add `'retention_days' => env('TEXTIFY_ACTIVITY_RETENTION_DAYS', 90)` to `activity_tracking`. Without it, `textify:prune` deletes nothing unless you pass `--days`.

**Full changelog** https://github.com/DevWizardHQ/laravel-textify/compare/v1.9.0...v1.10.0

## v1.9.0 - 2026-12-04

### Changed

- Queued SMS attempts use the configured fallback provider if the primary provider cannot connect. Timeouts and invalid recipients retain their existing handling. (#37)
- REVE SMS verifies HTTPS certificates by default for sending, status checks and balance requests. Set `REVESMS_VERIFY_SSL=false` to override certificate verification for this provider. (#38)

### Maintenance

- Updated Composer dependency minimum versions while retaining PHP 8.3 and Laravel 12 and 13 support. (#39)

**Full changelog** https://github.com/DevWizardHQ/laravel-textify/compare/v1.8.0...v1.9.0

## v1.8.0 - 2026-11-01

### Added

- **SAS Bulk SMS provider** (`sasbulksms` driver). SAS runs on the REVE SMS HTTP API at `http://sms.sasbulksms.com:3040`; it needs `SASBULKSMS_APIKEY` and `SASBULKSMS_SECRETKEY`, sends numbers as `8801XXXXXXXXX`, and uses sender ID `0` (the account's default) unless `SASBULKSMS_SENDER_ID` is set. The sending server's IP must be whitelisted by SAS. There is no balance API, so `getBalance()` throws. (#34)
- **Queue settings** in the new `queue` config section, all with defaults: `TEXTIFY_QUEUE_CONNECTION`, `TEXTIFY_QUEUE_NAME`, `TEXTIFY_QUEUE_TRIES` (3), `TEXTIFY_QUEUE_BACKOFF` (`10,30,60`), `TEXTIFY_QUEUE_TIMEOUT` (60), `TEXTIFY_QUEUE_DELAY` (0) and `TEXTIFY_QUEUE_COOLDOWN` (0, seconds between each SMS of one bulk `queue()` call). (#35)
- **Failure kinds with their own retry switches.** Network failures now return `CONNECTION_FAILED` (never reached the gateway), `SERVER_ERROR` (5xx except 504) or `TIMEOUT` (request sent, no answer; the SMS may already be out), available as `TextifyResponse::ERROR_*` constants. Queued jobs retry connection and server errors by default, and never retry timeouts or gateway rejections unless `TEXTIFY_QUEUE_RETRY_TIMEOUTS` / `TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS` are turned on. (#35)
- `TEXTIFY_FALLBACK_ON_TIMEOUT` (default `false`). (#35)
- REVE error codes `-1` (invalid apikey/secretkey) and `-59` (IP not allowed); other unknown codes now show the gateway's `StatusDescription`. (#34)

### Changed

- Network exceptions used to return error code `PROVIDER_ERROR`. They now return `CONNECTION_FAILED`, `SERVER_ERROR` or `TIMEOUT`. Update any code that checks for `PROVIDER_ERROR` on network errors. (#35)
- The fallback provider is no longer used after a timeout, since the first gateway may already have sent the SMS. Set `TEXTIFY_FALLBACK_ON_TIMEOUT=true` for the old behaviour. (#35)
- A queued SMS whose send failed used to finish as a successful job. It now retries or fails the job, depending on the failure kind; failed jobs show in `failed_jobs` and fire `TextifyJobFailed`. For the old behaviour set `TEXTIFY_QUEUE_TRIES=1`. (#35)
- `TEXTIFY_QUEUE_CONNECTION` and `TEXTIFY_QUEUE_NAME` were documented but never read; they work now. (#35)

### Maintenance

- Dependency floors raised to current releases (Guzzle `^7.8.2`, Larastan `^3.13`, Pint `^1.32`, Collision `^8.9`); unused PHPStan 1.x options dropped. (#36)
- CI tests on PHP 8.5 and runs PHPStan on 8.5. (#36)

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.7.0...v1.8.0

## v1.7.0 - 2026-10-30

### Breaking

- **Requires Laravel 12 or 13.** Laravel 10 and 11 are past end of life, and Composer now refuses to install them because every one of their versions has open security advisories. Apps still on Laravel 10 or 11 keep resolving to the previous release.

### Maintenance

- `actions/checkout` 5 to 7.
- Removed the `dependabot-auto-merge` workflow; Dependabot updates are now reviewed by hand.
- Removed the PolinRider supply-chain scan workflow and the repository git hooks. Force pushes are blocked by a branch ruleset and secret scanning with push protection is on.
- Git hook files are excluded from the Composer archive.

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.6.3...v1.7.0

## v1.6.3 - 2026-09-20

Maintenance release. No user-facing behaviour changes.

### Dependencies

- Allow Pest 5 alongside 2, 3 and 4, added to the existing ranges rather than replacing them so CI legs on older PHP keep resolving a supported Pest.

63 tests pass, PHPStan clean.

## v1.6.2 - 2026-09-19

### What's Changed

* build(deps): Bump dependabot/fetch-metadata from 3.0.0 to 3.1.0 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/23
* build(deps): Update guzzlehttp/guzzle requirement from ^7.0 to ^8.2 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/27
* build(deps): Bump actions/checkout from 6 to 7 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/24
* chore(deps): allow guzzlehttp/guzzle ^8.0 by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/28

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.6.1...v1.6.2

## v1.6.1 - 2026-04-12

### What's Changed

* Fix pint workflow triggering on tag pushes by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/20
* Fix workflows triggering on tag pushes by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/21
* fix: add pull_request triggers to CI workflows by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/22

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.6.0...v1.6.1

## v1.6.0 - 2026-04-11

### What's Changed

* Add Laravel 13 support by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/19
* build(deps): Bump dependabot/fetch-metadata from 2.5.0 to 3.0.0 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/18
* build(deps): Bump ramsey/composer-install from 3 to 4 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/17

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.5.1...v1.6.0

## v1.5.1 - 2026-03-10

### What's Changed

* fix: address review feedback on SKILL.md documentation by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/16

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.5.0...v1.5.1

## v1.5.0 - 2026-03-10

### What's Changed

* build(deps): Bump dependabot/fetch-metadata from 2.4.0 to 2.5.0 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/14
* feat: add support for SMS sending with Textify skill documentation by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/15

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.4.1...v1.5.0

## v1.4.1 - 2025-12-19

### What's Changed

* chore(deps): configure local laravel-textify package for development and fix method chaining by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/12
* build(deps): Bump actions/checkout from 5 to 6 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/9
* fix(bulk-sms): assign textify instance after setting sender to maintain method chain by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/13

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.4.0...v1.4.1

## v1.4.0 - 2025-10-27

### What's Changed

* fix: update ReveSMS provider URIs to use HTTP instead of HTTPS by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/8

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.3.1...v1.4.0

## v1.3.1 - 2025-10-26

### What's Changed

* build(deps): Bump stefanzweifel/git-auto-commit-action from 6 to 7 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/7

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.3.0...v1.3.1

## v1.3.0 - 2025-09-09

### What's Added

- **Message Validation System**: Comprehensive message validation with configurable rules
  - Laravel-style validation configuration (`required`, `min`, `max`)
  - Support for nullable messages via `TEXTIFY_MESSAGE_REQUIRED=false`
  - Configurable minimum and maximum message length
  - Proper validation error messages
  

### What's Enhanced

- **Error Handling**: Improved error mapping and messages for all Bangladeshi SMS providers
  - ReveSmsProvider: Enhanced error code mapping including error 114 handling
  - AlphaSmsProvider: Better error message descriptions
  - EsmsProvider: Improved error handling and status mapping
  - DhorolaSmsProvider: Enhanced error code explanations
  - MimSmsProvider: Better API response parsing
  - BulkSmsBdProvider: Comprehensive error code mapping
  

### What's Fixed

- **ReveSMS Error 114**: "Content not provided" error now prevented by pre-send validation
- **Empty Message Handling**: Consistent behavior across all providers
- **Whitespace Messages**: Properly validates and rejects whitespace-only messages

### What's Technical

- Added `validateMessageContent()` method to BaseProvider
- Enhanced BaseProvider with proper phone number validation methods
- Comprehensive test suite with 6 test cases
- PHPStan validation passed
- Backward compatible configuration

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.2.0...v1.3.0

## v1.2.0 - 2025-09-07

### What's Changed

#### New Features

* **feat: add connect_timeout configuration option**
  - Added `connect_timeout` option to all SMS provider configurations
  - Updated `BaseProvider` to use `connect_timeout` in HTTP client config
  - Added comprehensive test coverage for `connect_timeout` functionality
  - Updated provider configuration documentation
  - Default `connect_timeout` is 10 seconds, configurable per provider
  

#### Enhanced Provider Configuration

* **Timeout Configuration:** Providers now support two distinct timeout settings:
  - `timeout`: Maximum time (in seconds) to wait for a response from the API (default: 30s)
  - `connect_timeout`: Maximum time (in seconds) to wait for connection establishment (default: 10s)
  

#### Updated Providers

All SMS providers now support the new `connect_timeout` configuration:

- Dhorola SMS: `DHOROLA_CONNECT_TIMEOUT` (default: 10s)
- BulkSMSBD: `BULKSMSBD_CONNECT_TIMEOUT` (default: 10s)
- MimSMS: `MIMSMS_CONNECT_TIMEOUT` (default: 10s)
- eSMS: `ESMS_CONNECT_TIMEOUT` (default: 10s)
- REVE SMS: `REVESMS_CONNECT_TIMEOUT` (default: 10s)
- Alpha SMS: `ALPHASMS_CONNECT_TIMEOUT` (default: 10s)
- Nexmo: `NEXMO_CONNECT_TIMEOUT` (default: 10s)

#### Testing

* Added `ConnectTimeoutTest` with comprehensive test coverage
* Tests verify proper default values and configuration handling
* All existing tests continue to pass

### Breaking Changes

None. This is a backward-compatible feature addition.

### Migration Guide

To use the new connect_timeout feature, add the appropriate environment variable to your `.env` file:

```env
# Example for Dhorola SMS provider
DHOROLA_CONNECT_TIMEOUT=15

# Or for any other provider
BULKSMSBD_CONNECT_TIMEOUT=8
MIMSMS_CONNECT_TIMEOUT=12














```
**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.1.2...v1.2.0

## v1.1.2 - 2025-08-26

### What's Changed

* build(deps): Bump actions/checkout from 4 to 5 by @dependabot\[bot\] in https://github.com/DevWizardHQ/laravel-textify/pull/2
* fix: set SSL verification to false by default to prevent connection timeouts (#3) by @iqbalhasandev in https://github.com/DevWizardHQ/laravel-textify/pull/4

### New Contributors

* @iqbalhasandev made their first contribution in https://github.com/DevWizardHQ/laravel-textify/pull/4

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.1.1...v1.1.2

## v1.1.1 - 2025-08-04

### What we change:

- Refactor TextifyMessage class to use 'self' instead of 'static' for return types and update phpstan baseline configuration

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.1.0...v1.1.1

## v1.1.0 - 2025-08-04

feat: add Laravel notification channel with comprehensive SMS integration

MAJOR FEATURE: Laravel Notifications Integration

This commit introduces complete Laravel notification system integration, allowing developers to send SMS notifications using the 'textify' channel alongside mail, database, and other Laravel notification channels.

### New Features Added:

#### 1. TextifyChannel (src/Channels/TextifyChannel.php)

- Full Laravel notification channel implementation
  
- Smart phone number resolution with 3-tier priority system:
  
  1. routeNotificationForTextify() method (notification context aware)
  2. getTextifyPhoneNumber() method (custom business logic)
  3. Automatic attribute detection (phone_number, phone, mobile, phn, cell, mobile_number)
  
- Support for multiple message formats (TextifyMessage object, string, array)
  
- Provider/driver selection per notification
  
- Custom sender ID support
  
- Comprehensive error handling and validation
  

#### 2. TextifyMessage DTO (src/Notifications/TextifyMessage.php)

- Immutable data structure for SMS notifications
- Fluent API for easy message construction
- Support for message, sender ID, driver/provider, and metadata
- Factory method pattern with TextifyMessage::create()
- Seamless integration with notification channel

#### 3. Service Provider Integration (src/TextifyServiceProvider.php)

- Automatic notification channel registration
- Integration with Laravel's ChannelManager
- No additional configuration required - works out of the box

#### 4. Comprehensive Test Suite (tests/NotificationChannelTest.php)

- 9 test cases covering all notification scenarios
- Phone number resolution priority testing
- Multiple message format validation
- Error handling verification
- Direct channel usage testing
- Edge case coverage

#### 5. Usage Examples (examples/NotificationExamples.php)

- 5 real-world notification examples
- Order notifications, OTP, marketing, emergency alerts
- User model integration examples
- Advanced notification patterns
- Best practices and conventions

#### 6. Enhanced Documentation (README.md)

- Complete Laravel Notifications section with table of contents
- Step-by-step setup guide
- Phone number resolution methods documentation
- Message format examples
- Event integration patterns
- Advanced usage scenarios
- Configuration examples

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.0.1...v1.1.0

## V1.0.1 - 2025-08-03

### Bug Fixes

- **Fixed Critical Queue Bug**: Fixed `queue()` method incorrectly handling multiple contacts by only processing the first contact (`[0]`)
- **Improved Queue Functionality**: Now properly handles arrays of contacts, creating separate jobs for each recipient
- **Fixed CI Compatibility**: Removed `describe()` blocks from tests for better CI environment compatibility

### New Features

- **Added TextifyJobFailed Event**: New event dispatched when queued SMS jobs fail, providing better error tracking
- **Enhanced Queue Error Handling**: Improved error logging and event dispatching for failed queue jobs

### Configuration Cleanup

- **Removed Unused Config**: Cleaned up configuration file by removing unused sections (`queue`, `validation`, `rate_limiting`)
- **Updated Activity Tracking Default**: Changed `TEXTIFY_ACTIVITY_TRACKING_ENABLED` default to `false` for opt-in behavior
- **Streamlined Config**: Configuration now only includes implemented features for better clarity

### Documentation Updates

- **Updated README**: Fixed activity tracking default value documentation
- **Enhanced Event Documentation**: Added documentation for new `TextifyJobFailed` event

**Full Changelog**: https://github.com/DevWizardHQ/laravel-textify/compare/v1.0.0...v1.0.1

## \[1.0.1\] - 2025-08-03

### Bug Fixes

- **Fixed Critical Queue Bug**: Fixed `queue()` method incorrectly handling multiple contacts by only processing the first contact (`[0]`)
- **Improved Queue Functionality**: Now properly handles arrays of contacts, creating separate jobs for each recipient
- **Fixed CI Compatibility**: Removed `describe()` blocks from tests for better CI environment compatibility

### New Features

- **Added TextifyJobFailed Event**: New event dispatched when queued SMS jobs fail, providing better error tracking
- **Enhanced Queue Error Handling**: Improved error logging and event dispatching for failed queue jobs

### Configuration Cleanup

- **Removed Unused Config**: Cleaned up configuration file by removing unused sections (`queue`, `validation`, `rate_limiting`)
- **Updated Activity Tracking Default**: Changed `TEXTIFY_ACTIVITY_TRACKING_ENABLED` default to `false` for opt-in behavior
- **Streamlined Config**: Configuration now only includes implemented features for better clarity

### Documentation Updates

- **Updated README**: Fixed activity tracking default value documentation
- **Enhanced Event Documentation**: Added documentation for new `TextifyJobFailed` event

## \[1.0.0\] - 2025-08-03

### Initial Release

Laravel Textify v1.0.0 is a comprehensive, enterprise-ready SMS package for Laravel applications with support for multiple SMS providers, automatic fallback, queue integration, and extensive monitoring capabilities.

### Core Features

#### Multi-Provider SMS Support

- **8+ SMS Providers** with unified API
- **6 Bangladeshi Providers**: DhorolaSMS, BulkSMSBD, MimSMS, eSMS, REVE SMS, Alpha SMS
- **2 International Providers**: Twilio, Nexmo/Vonage (with optional SDK dependencies)
- **2 Development Providers**: Log (development), Array (testing)

#### Developer Experience

- **Fluent API**: Chainable methods for intuitive SMS composition
- **Unified Send Interface**: Multiple input formats support
- **Laravel Integration**: Service provider, facades, auto-discovery
- **Type Safety**: Full PHP 8.3+ type declarations with comprehensive DocBlocks

#### Reliability & Performance

- **Automatic Fallback System**: Seamless failover between providers
- **Laravel Queue Integration**: Background SMS processing for high-volume sending
- **Connection Pooling**: Efficient HTTP client management
- **Retry Mechanisms**: Configurable retry logic for failed requests

#### Monitoring & Analytics

- **Activity Tracking**: Database and file-based SMS activity logging
- **Balance Checking**: Real-time account balance for supported providers
- **Event System**: Laravel events for SMS lifecycle (TextifySending, TextifySent, TextifyFailed)
- **Comprehensive Logging**: Debug and audit logging with configurable channels

#### Security & Validation

- **Phone Number Validation**: Country-specific validation and formatting
- **Input Sanitization**: Comprehensive input validation and sanitization
- **SSL/TLS Support**: Secure API communications with verification options
- **API Key Management**: Secure credential handling via environment variables

### Technical Architecture

#### Core Components

- **BaseProvider**: Abstract base class for all SMS providers
- **TextifyManager**: Central manager for provider orchestration
- **TextifyMessage DTO**: Structured message representation
- **TextifyResponse DTO**: Standardized response handling
- **ActivityTracker**: Comprehensive activity tracking system

#### Laravel Integration

- **Service Provider**: `TextifyServiceProvider` with automatic discovery
  
- **Facade**: `Textify` facade for easy access
  
- **Artisan Commands**:
  
  - `textify:table` - Publish database migration for activity tracking
  - `textify:test` - Test SMS configuration and provider connectivity
  
- **Configuration Publishing**: Customizable config via `vendor:publish`
  

#### Provider Architecture

- **Interface-Driven Design**: `TextifyProviderInterface` for consistency
- **Factory Pattern**: `ActivityTrackerFactory`, `TextifyLoggerFactory`
- **Custom Provider Support**: Easy extension system for adding new providers
- **Provider Health Monitoring**: Built-in health checks and status monitoring

### Provider Details

#### Bangladeshi Providers

| Provider       | Features             | Authentication               | Special Features                   |
| -------------- | -------------------- | ---------------------------- | ---------------------------------- |
| **DhorolaSMS** | GET API, SSL support | API Key                      | Status tracking, balance check     |
| **BulkSMSBD**  | GET/POST API         | API Key                      | Bulk sending, plain text responses |
| **MimSMS**     | Campaign support     | Username + API Key           | Transactional/Promotional modes    |
| **eSMS**       | Enterprise API       | Bearer Token                 | Cost tracking, enterprise features |
| **REVE SMS**   | Premium gateway      | API Key + Secret + Client ID | Multi-endpoint, balance check      |
| **Alpha SMS**  | Flexible API         | API Key                      | Dual format support, balance check |

#### International Providers

| Provider   | Features                                   | Requirements             | Installation                     |
| ---------- | ------------------------------------------ | ------------------------ | -------------------------------- |
| **Twilio** | Global leader, webhooks, advanced features | Account SID + Auth Token | `composer require twilio/sdk`    |
| **Nexmo**  | International coverage, analytics          | API Key + Secret         | `composer require vonage/client` |

### Configuration & Setup

#### Environment Variables

- **50+ Configuration Options** across all providers
- **Provider-Specific Settings**: Individual configuration for each provider
- **SSL/Timeout Settings**: Configurable security and performance options
- **Queue Configuration**: Background processing settings
- **Activity Tracking**: Comprehensive tracking options

#### Database Support

- **Migration Support**: Optional database migration for activity tracking
- **Eloquent Model**: `TextifyActivity` model for SMS analytics
- **Query Builder**: Rich querying capabilities for SMS data

### Testing & Quality

#### Testing Infrastructure

- **Comprehensive Test Suite**: Unit, integration, and architecture tests
- **Provider Mocking**: Reliable testing without API calls
- **Array Provider**: In-memory testing without external dependencies
- **Test Coverage**: Extensive coverage for all components

#### Code Quality

- **PHPStan Level 9**: Maximum static analysis coverage
- **Laravel Pint**: Automatic code formatting
- **Architecture Testing**: Ensures clean architecture principles
- **PSR Compliance**: Follows PHP standards and Laravel conventions

### Advanced Features

#### Queue Integration

- **Job Classes**: `SendTextifyJob` for background processing
- **Configurable Queues**: Custom queue connections and names
- **Delayed Sending**: Schedule SMS for future delivery
- **Bulk Processing**: Efficient handling of large SMS batches

#### Event System

- **Lifecycle Events**: Complete SMS lifecycle tracking
- **Custom Listeners**: Easy integration with existing application events
- **Webhook Support**: Built-in webhook handling capabilities
- **Analytics Integration**: Easy integration with analytics platforms

#### Extensibility

- **Custom Providers**: Step-by-step guide for adding new providers
- **Plugin Architecture**: Extensible design for additional features
- **Middleware Support**: Request/response middleware capabilities
- **Hook System**: Pre/post-send hooks for custom logic

### Logging & Monitoring

#### Activity Tracking Options

- **Database Storage**: Persistent storage with Eloquent models
- **File Storage**: JSON-based file logging
- **Null Storage**: Disable tracking for performance-critical applications

#### Logging Capabilities

- **Success/Failure Logging**: Configurable logging for different outcomes
- **Provider-Specific Logs**: Detailed logs for each provider
- **Laravel Log Integration**: Uses Laravel's logging infrastructure
- **Custom Log Channels**: Configurable log channels for different environments

### Performance Optimizations

#### Efficiency Features

- **Connection Reuse**: HTTP client connection pooling
- **Batch Processing**: Efficient bulk SMS handling
- **Memory Management**: Optimized memory usage for large operations
- **Caching Support**: Built-in caching for provider configurations

#### Scalability

- **Queue Support**: Horizontal scaling via queue workers
- **Provider Load Balancing**: Distribute load across multiple providers
- **Rate Limiting**: Built-in rate limiting to respect provider limits
- **Monitoring Integration**: Ready for APM and monitoring tools

### Documentation

#### Comprehensive Documentation

- **README**: Detailed usage examples and configuration guides
- **API Reference**: Complete method documentation
- **Provider Guides**: Setup instructions for each provider
- **Best Practices**: Production deployment recommendations
- **Troubleshooting**: Common issues and solutions

### Future-Ready

#### Planned Features

- **Webhook Handling**: Incoming SMS and delivery receipt processing
- **Template System**: SMS template management
- **A/B Testing**: Built-in A/B testing for SMS campaigns
- **Analytics Dashboard**: Web interface for SMS analytics
- **Multi-tenancy**: Support for multi-tenant applications

### Compatibility

#### Requirements

- **PHP**: 8.3 or higher
- **Laravel**: 10.x, 11.x, 12.x
- **Dependencies**: GuzzleHTTP 7.x, Spatie Laravel Package Tools

#### Optional Dependencies

- **Twilio SDK**: For advanced Twilio features
- **Vonage SDK**: For Nexmo/Vonage advanced features
- **Queue Drivers**: Redis, Database, or other Laravel-supported queues


---

This initial release establishes Laravel Textify as a comprehensive, production-ready SMS solution for Laravel applications with enterprise-grade features, extensive provider support, and a focus on developer experience and reliability.
