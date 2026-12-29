<?php

return [
    'public_forms' => [
        'source_per_minute' => (int) env('SECURITY_PUBLIC_FORM_SOURCE_PER_MINUTE', 10),
        'recipient_per_hour' => (int) env('SECURITY_PUBLIC_FORM_RECIPIENT_PER_HOUR', 3),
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
    'audit_retention_days' => (int) env('SECURITY_AUDIT_RETENTION_DAYS', 365),
    'alerts' => [
        'window_minutes' => (int) env('SECURITY_ALERT_WINDOW_MINUTES', 15),
        'failed_logins' => (int) env('SECURITY_ALERT_FAILED_LOGINS', 5),
        'blocked_events' => (int) env('SECURITY_ALERT_BLOCKED_EVENTS', 1),
    ],
];
