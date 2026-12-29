<?php

return [
    'login' => [
        'source_per_minute' => (int) env('SECURITY_LOGIN_SOURCE_PER_MINUTE', 30),
        'email_per_hour' => (int) env('SECURITY_LOGIN_EMAIL_PER_HOUR', 20),
    ],
    'registration' => [
        'source_per_minute' => (int) env('SECURITY_REGISTRATION_SOURCE_PER_MINUTE', 10),
        'email_per_hour' => (int) env('SECURITY_REGISTRATION_EMAIL_PER_HOUR', 5),
    ],
    'verification' => [
        'source_per_minute' => (int) env('SECURITY_VERIFICATION_SOURCE_PER_MINUTE', 20),
        'email_per_hour' => (int) env('SECURITY_VERIFICATION_EMAIL_PER_HOUR', 10),
    ],
    'cart_share_email' => [
        'source_per_minute' => (int) env('SECURITY_CART_SHARE_EMAIL_SOURCE_PER_MINUTE', 10),
        'email_per_hour' => (int) env('SECURITY_CART_SHARE_EMAIL_RECIPIENT_PER_HOUR', 3),
    ],
    'price_alert' => [
        'source_per_minute' => (int) env('SECURITY_PRICE_ALERT_SOURCE_PER_MINUTE', 60),
    ],
    'email_unsubscribe' => [
        'source_per_minute' => (int) env('SECURITY_EMAIL_UNSUBSCRIBE_SOURCE_PER_MINUTE', 30),
    ],
    'password_reset_request' => [
        'source_per_minute' => (int) env('SECURITY_PASSWORD_RESET_SOURCE_PER_MINUTE', 10),
        'email_per_hour' => (int) env('SECURITY_PASSWORD_RESET_EMAIL_PER_HOUR', 3),
    ],
    'password_reset_completion' => [
        'source_per_minute' => (int) env('SECURITY_PASSWORD_RESET_COMPLETION_SOURCE_PER_MINUTE', 20),
        'email_per_hour' => (int) env('SECURITY_PASSWORD_RESET_COMPLETION_EMAIL_PER_HOUR', 10),
    ],
    'disposable_domain_feed' => [
        'url' => env(
            'SECURITY_DISPOSABLE_DOMAIN_FEED_URL',
            'https://raw.githubusercontent.com/disposable-email-domains/disposable-email-domains/master/disposable_email_blocklist.conf'
        ),
        'max_bytes' => 5 * 1024 * 1024,
        'max_domains' => 200000,
        'exempt_domains' => [
            'gmail.com', 'googlemail.com',
            'outlook.com', 'hotmail.com', 'live.com',
            'yahoo.com', 'icloud.com', 'me.com',
            'proton.me', 'protonmail.com', 'aol.com',
            'gmx.com', 'yandex.com', 'zoho.com',
        ],
    ],
    'alerts' => [
        'window_minutes' => (int) env('SECURITY_ALERT_WINDOW_MINUTES', 15),
        'failed_logins' => (int) env('SECURITY_ALERT_FAILED_LOGINS', 5),
        'blocked_events' => (int) env('SECURITY_ALERT_BLOCKED_EVENTS', 1),
    ],
];
