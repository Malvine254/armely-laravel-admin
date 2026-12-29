<?php

namespace App\Listeners;

use App\Services\SecurityEventRecorder;
use Illuminate\Auth\Events\Failed;

class LogFailedLogin
{
    public function __construct(private SecurityEventRecorder $recorder) {}

    public function handle(Failed $event): void
    {
        if ($event->guard !== 'admin') {
            return;
        }

        $email = $event->credentials['email'] ?? null;
        $this->recorder->record(
            request(),
            'authentication.failed',
            null,
            \is_string($email) ? $email : null
        );
    }
}
