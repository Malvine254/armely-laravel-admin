<?php

return [
    'login' => [
        'account_attempts' => (int) env('ADMIN_LOGIN_ACCOUNT_ATTEMPTS', 5),
        'ip_attempts' => (int) env('ADMIN_LOGIN_IP_ATTEMPTS', 20),
        'decay_seconds' => (int) env('ADMIN_LOGIN_DECAY_SECONDS', 900),
    ],
    'reset' => [
        'account_attempts' => (int) env('ADMIN_RESET_ACCOUNT_ATTEMPTS', 3),
        'ip_attempts' => (int) env('ADMIN_RESET_IP_ATTEMPTS', 20),
        'decay_seconds' => (int) env('ADMIN_RESET_DECAY_SECONDS', 3600),
    ],
];
