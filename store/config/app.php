<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => trim((string) env('APP_ENV', 'production')) !== ''
        && strtolower(trim((string) env('APP_ENV', 'production'))) !== 'production'
        && (bool) env('APP_DEBUG', false),
    'debug_requested' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    // Frontend store URL used in all customer-facing email links (activation, reset,
    // quotes, orders, invoices, cart share, Stripe/QuickBooks redirects).
    // Set FRONTEND_URL in your .env — required in production.
    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),

    // Optional frontend base path appended to frontend_url when needed
    // (for subpath deployments such as /store).
    'frontend_base_path' => env('VITE_APP_BASE_PATH', '/'),

    'frontend_api_url' => env('VITE_API_URL', ''),

    // Base URL for static assets (set this in production .env when the app lives
    // in a subdirectory, e.g. ASSET_URL=https://armely.com/store).
    // Leave empty in local .env so relative /images/... paths work with artisan serve.
    'asset_url' => env('ASSET_URL', ''),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => env('APP_TIMEZONE', 'UTC'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    // Shared secret for the browser-based maintenance page (public/fix_storage.php).
    // Leave empty to keep that page locked. Use a long random value (32+ chars).
    'maintenance_token' => env('MAINTENANCE_TOOL_TOKEN', ''),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Commerce Lifecycle Settings
    |--------------------------------------------------------------------------
    */

    'quote_expiry_days' => (int) env('QUOTE_EXPIRY_DAYS', 30),
    'order_payment_expiry_hours' => (int) env('ORDER_PAYMENT_EXPIRY_HOURS', 72),

];
