<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Default SMS Provider
    |--------------------------------------------------------------------------
    |
    | This option controls the default SMS "provider" that will be used on
    | requests. You may set this to any of the providers defined in the
    | "providers" array below. Several providers ("mimsms,revesms" or an
    | array) share the traffic.
    |
    | Supported: "log", "array", "dhorola", "bulksmsbd", "mimsms", "esms",
    | "revesms", "sasbulksms", "alphasms", "twilio", "nexmo",
    |
    */

    'default' => env('TEXTIFY_PROVIDER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Fallback SMS Provider
    |--------------------------------------------------------------------------
    |
    | This option controls the reserve "providers", used when every "default"
    | provider has failed. Set to null to disable fallback. Takes the same
    | forms as "default".
    |
    */

    'fallback' => env('TEXTIFY_FALLBACK_PROVIDER'),

    // A timed-out request may already have been sent; falling back could deliver the SMS twice.
    'fallback_on_timeout' => env('TEXTIFY_FALLBACK_ON_TIMEOUT', false),

    'fallback_on_server_error' => env('TEXTIFY_FALLBACK_ON_SERVER_ERROR', true),

    /*
    |--------------------------------------------------------------------------
    | Routing
    |--------------------------------------------------------------------------
    |
    | - strategy: round_robin | weighted | failover
    | - weights: "mimsms:50,revesms:30" or ['mimsms' => 50, 'revesms' => 30]
    | - strict_via: true makes via('x') use only x (and any fallback() call)
    | - max_seconds: time limit for trying providers for one message
    | - cache_store: null uses the app default
    | - circuit_breaker: after "threshold" failures a provider is tried last
    |   for "cooldown" seconds
    |
    */

    'routing' => [
        'strategy' => env('TEXTIFY_STRATEGY', 'round_robin'),
        'weights' => env('TEXTIFY_WEIGHTS'),
        'strict_via' => env('TEXTIFY_STRICT_VIA', false),
        'max_seconds' => env('TEXTIFY_ROUTING_MAX_SECONDS', 55),
        'cache_store' => env('TEXTIFY_CACHE_STORE'),
        'circuit_breaker' => [
            'enabled' => env('TEXTIFY_CIRCUIT_BREAKER', true),
            'threshold' => env('TEXTIFY_CIRCUIT_BREAKER_THRESHOLD', 3),
            'cooldown' => env('TEXTIFY_CIRCUIT_BREAKER_COOLDOWN', 60),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sender (Masking) Names
    |--------------------------------------------------------------------------
    |
    | A sender name listed here is translated per provider when passed to
    | from(). "missing_sender" decides what happens when a provider has no
    | entry: "default" uses the provider's own sender and logs a warning,
    | "skip" tries the next.
    |
    */

    'senders' => [
        // 'acme' => ['mimsms' => 'ACME', 'bulksmsbd' => '8809612345678', 'revesms' => 'ACME BD'],
    ],

    'missing_sender' => env('TEXTIFY_MISSING_SENDER', 'default'),

    /*
    |--------------------------------------------------------------------------
    | SMS Providers
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the SMS "providers" for your application
    | plus their respective settings. Several examples have been configured
    | for you and you are free to add your own as needed.
    |
    | Timeout Configuration:
    | - timeout: Maximum time (in seconds) to wait for a response from the API
    | - connect_timeout: Maximum time (in seconds) to wait for connection establishment
    |
    | To add a custom provider, create a class extending TextifyProvider and
    | add it to this array:
    |
    | 'my-custom' => [
    |     'driver' => 'my-custom',
    |     'class' => App\Services\MySmsProvider::class,
    |     'api_key' => env('MY_CUSTOM_API_KEY'),
    |     'api_secret' => env('MY_CUSTOM_API_SECRET'),
    |     'timeout' => env('MY_CUSTOM_TIMEOUT', 30),
    |     'connect_timeout' => env('MY_CUSTOM_CONNECT_TIMEOUT', 10),
    |     // other configuration...
    | ],
    |
    | See https://github.com/DevWizardHQ/laravel-textify/blob/main/README.md#custom-providers
    |
    */

    'providers' => [
        'log' => [
            'driver' => 'log',
            'channel' => env('TEXTIFY_LOG_CHANNEL', 'single'),
        ],

        'array' => [
            'driver' => 'array',
        ],

        'dhorola' => [
            'driver' => 'dhorola',
            'api_key' => env('DHOROLA_API_KEY'),
            'sender_id' => env('DHOROLA_SENDER_ID'),
            'base_uri' => env('DHOROLA_BASE_URI', 'https://api.dhorolasms.net'),
            'timeout' => env('DHOROLA_TIMEOUT', 30),
            'connect_timeout' => env('DHOROLA_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('DHOROLA_VERIFY_SSL', true),
        ],

        'bulksmsbd' => [
            'driver' => 'bulksmsbd',
            'api_key' => env('BULKSMSBD_API_KEY'),
            'sender_id' => env('BULKSMSBD_SENDER_ID'),
            'base_uri' => env('BULKSMSBD_BASE_URI', 'https://bulksmsbd.net'),
            'timeout' => env('BULKSMSBD_TIMEOUT', 30),
            'connect_timeout' => env('BULKSMSBD_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('BULKSMSBD_VERIFY_SSL', true),
        ],

        'mimsms' => [
            'driver' => 'mimsms',
            'username' => env('MIMSMS_USERNAME'),
            'apikey' => env('MIMSMS_APIKEY'),
            'sender_id' => env('MIMSMS_SENDER_ID'),
            'transaction_type' => env('MIMSMS_TRANSACTION_TYPE', 'T'), // T=Transactional, P=Promotional, D=Dynamic
            'campaign_id' => env('MIMSMS_CAMPAIGN_ID'),
            'base_uri' => env('MIMSMS_BASE_URI', 'https://api.mimsms.com'),
            'timeout' => env('MIMSMS_TIMEOUT', 30),
            'connect_timeout' => env('MIMSMS_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('MIMSMS_VERIFY_SSL', true),
        ],

        'esms' => [
            'driver' => 'esms',
            'api_token' => env('ESMS_API_TOKEN'),
            'sender_id' => env('ESMS_SENDER_ID'),
            'base_uri' => env('ESMS_BASE_URI', 'https://login.esms.com.bd'),
            'timeout' => env('ESMS_TIMEOUT', 30),
            'connect_timeout' => env('ESMS_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('ESMS_VERIFY_SSL', true),
        ],

        'revesms' => [
            'driver' => 'revesms',
            'apikey' => env('REVESMS_APIKEY'),
            'secretkey' => env('REVESMS_SECRETKEY'),
            'client_id' => env('REVESMS_CLIENT_ID'),
            'sender_id' => env('REVESMS_SENDER_ID'),
            'base_uri' => env('REVESMS_BASE_URI', 'https://smpp.revesms.com:7790'),
            'balance_uri' => env('REVESMS_BALANCE_URI', 'https://smpp.revesms.com'),
            'timeout' => env('REVESMS_TIMEOUT', 30),
            'connect_timeout' => env('REVESMS_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('REVESMS_VERIFY_SSL', true),
        ],

        'sasbulksms' => [
            'driver' => 'sasbulksms',
            'apikey' => env('SASBULKSMS_APIKEY'),
            'secretkey' => env('SASBULKSMS_SECRETKEY'),
            'sender_id' => env('SASBULKSMS_SENDER_ID', '0'),
            'base_uri' => env('SASBULKSMS_BASE_URI', 'https://sms.sasbulksms.com:3050'),
            'timeout' => env('SASBULKSMS_TIMEOUT', 30),
            'connect_timeout' => env('SASBULKSMS_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('SASBULKSMS_VERIFY_SSL', true),
        ],

        'alphasms' => [
            'driver' => 'alphasms',
            'api_key' => env('ALPHASMS_API_KEY'),
            'sender_id' => env('ALPHASMS_SENDER_ID'),
            'base_uri' => env('ALPHASMS_BASE_URI', 'https://api.sms.net.bd'),
            'timeout' => env('ALPHASMS_TIMEOUT', 30),
            'connect_timeout' => env('ALPHASMS_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('ALPHASMS_VERIFY_SSL', true),
        ],

        // Global SMS Providers

        'twilio' => [
            'driver' => 'twilio',
            'account_sid' => env('TWILIO_ACCOUNT_SID'),
            'auth_token' => env('TWILIO_AUTH_TOKEN'),
            'from' => env('TWILIO_FROM'),
            'timeout' => env('TWILIO_TIMEOUT', 30),
            'connect_timeout' => env('TWILIO_CONNECT_TIMEOUT', 10),
        ],

        'nexmo' => [
            'driver' => 'nexmo',
            'api_key' => env('NEXMO_API_KEY'),
            'api_secret' => env('NEXMO_API_SECRET'),
            'from' => env('NEXMO_FROM', 'Vonage APIs'),
            'client_ref' => env('NEXMO_CLIENT_REF'), // Optional: Custom reference for tracking
            'timeout' => env('NEXMO_TIMEOUT', 30),
            'connect_timeout' => env('NEXMO_CONNECT_TIMEOUT', 10),
            'verify_ssl' => env('NEXMO_VERIFY_SSL', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS Activity Tracking
    |--------------------------------------------------------------------------
    |
    | Configure how SMS activities are tracked for audit, reporting, and analytics.
    | This is separate from logging which is used for debugging.
    |
    | Supported trackers: "database", "file", "null"
    | - database: Store activities in textify_activities table (recommended for production)
    | - file: Store activities in JSON format in storage/logs/textify-activities.log
    | - null: Disable activity tracking
    |
    | "retention_days" is the age, in days, after which "textify:prune" deletes
    | rows from the database. Nothing is deleted until you run or schedule it.
    |
    */

    'activity_tracking' => [
        'enabled' => env('TEXTIFY_ACTIVITY_TRACKING_ENABLED', false),
        'driver' => env('TEXTIFY_ACTIVITY_DRIVER', 'database'),
        'retention_days' => env('TEXTIFY_ACTIVITY_RETENTION_DAYS', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS Logging (Debug)
    |--------------------------------------------------------------------------
    |
    | Configure logging for debugging SMS issues. This uses Laravel's logging system.
    | Activities (above) are for audit/reporting, logging is for debugging.
    |
    | "enabled" false silences the per-message logs; configuration and routing
    | warnings are still logged. "log_channel" null uses the app default.
    |
    */

    'logging' => [
        'enabled' => env('TEXTIFY_LOGGING_ENABLED', true),
        'log_successful' => env('TEXTIFY_LOG_SUCCESSFUL', false),
        'log_failed' => env('TEXTIFY_LOG_FAILED', true),
        'log_channel' => env('TEXTIFY_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    |
    | Configure event dispatching for SMS lifecycle events
    |
    */

    'events' => [
        'enabled' => env('TEXTIFY_EVENTS_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Applies to messages sent with ->queue().
    | - connection / name: queue connection and queue name (null = app default)
    | - tries, backoff, timeout: job retry attempts, seconds between retries
    |   (single number or comma list like "10,30,60"), max job run time
    | - delay: seconds before a queued message is processed
    | - cooldown: extra seconds between each message of one bulk queue() call
    | - retry: which failures retry the job. Others fail the job at once.
    |   connection_errors: the request never reached the provider (safe)
    |   server_errors: the provider answered 5xx without processing it
    |   timeouts: the request was sent but no answer came back; the SMS
    |     may already be sent, so retrying can deliver it twice
    |   provider_errors: the provider rejected it (bad key, IP not allowed,
    |     invalid number); retrying rarely helps
    |
    */

    'queue' => [
        'connection' => env('TEXTIFY_QUEUE_CONNECTION'),
        'name' => env('TEXTIFY_QUEUE_NAME'),
        'tries' => (int) env('TEXTIFY_QUEUE_TRIES', 3),
        'backoff' => env('TEXTIFY_QUEUE_BACKOFF', '10,30,60'),
        'timeout' => (int) env('TEXTIFY_QUEUE_TIMEOUT', 60),
        'delay' => (int) env('TEXTIFY_QUEUE_DELAY', 0),
        'cooldown' => (int) env('TEXTIFY_QUEUE_COOLDOWN', 0),
        'retry' => [
            'connection_errors' => (bool) env('TEXTIFY_QUEUE_RETRY_CONNECTION_ERRORS', true),
            'server_errors' => (bool) env('TEXTIFY_QUEUE_RETRY_SERVER_ERRORS', true),
            'timeouts' => (bool) env('TEXTIFY_QUEUE_RETRY_TIMEOUTS', false),
            'provider_errors' => (bool) env('TEXTIFY_QUEUE_RETRY_PROVIDER_ERRORS', false),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Message Validation
    |--------------------------------------------------------------------------
    |
    | Configure validation rules for SMS messages before sending.
    | Uses Laravel-style validation rules for consistency.
    |
    */

    'validation' => [
        'message' => [
            // Set to false to allow empty messages
            'required' => env('TEXTIFY_MESSAGE_REQUIRED', true),

            // Minimum message length
            'min' => env('TEXTIFY_MESSAGE_MIN_LENGTH', 1),

            // Maximum message length (null = no limit)
            'max' => env('TEXTIFY_MESSAGE_MAX_LENGTH', null),
        ],
    ],
];
