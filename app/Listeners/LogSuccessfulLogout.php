<?php

namespace App\Listeners;

use App\Models\Admin;
use App\Services\ActivityLogger;
use App\Services\AdminSessionRegistry;
use App\Services\SecurityEventRecorder;
use Illuminate\Auth\Events\Logout;

class LogSuccessfulLogout
{
    public function __construct(
        private SecurityEventRecorder $recorder,
        private AdminSessionRegistry $sessions
    ) {}

    /**
     * Handle the event.
     */
    public function handle(Logout $event): void
    {
        $guardType = $event->guard === 'admin' ? 'admin' : 'user';
        ActivityLogger::logAuth('logout', $event->user, $guardType);
        if ($event->guard === 'admin' && $event->user instanceof Admin) {
            $this->sessions->markLogout(request());
            $this->recorder->record(
                request(),
                'authentication.logged_out',
                (int) $event->user->getAuthIdentifier(),
                (string) $event->user->getAttribute('email')
            );
        }
    }
}
