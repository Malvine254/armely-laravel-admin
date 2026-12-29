<?php

return [
    'source_per_minute' => (int) env('NEWSLETTER_SOURCE_PER_MINUTE', 10),
    'email_per_hour' => (int) env('NEWSLETTER_EMAIL_PER_HOUR', 3),
    'confirmation_minutes' => (int) env('NEWSLETTER_CONFIRMATION_MINUTES', 1440),
];
