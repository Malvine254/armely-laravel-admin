<?php

namespace App\Listeners;

use App\Services\ActivityLogger;
use App\Services\SecurityEventRecorder;
use Illuminate\Auth\Events\Login;

class LogSuccessfulLogin
{
    public function __construct(private SecurityEventRecorder $recorder) {}

    /**
     * Handle the event.
     */
    public function handle(Login $event): void
    {
        $guardType = $event->guard === 'admin' ? 'admin' : 'user';
        ActivityLogger::logAuth('login', $event->user, $guardType);
        if ($event->guard === 'admin') {
            $this->recorder->record(request(), 'authentication.succeeded', (int) $event->user->getAuthIdentifier(), $event->user->email);
        }
    }
}
