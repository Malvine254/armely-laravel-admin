<?php

return [
    'enabled' => filter_var(env('STORE_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
];
