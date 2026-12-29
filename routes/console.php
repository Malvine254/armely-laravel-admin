<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('newsletter:prune-confirmations', function () {
    $deleted = DB::table('newsletter_subscription_confirmations')->where('expires_at', '<=', now())->delete();
    $this->info("Removed {$deleted} expired newsletter confirmations.");
})->purpose('Remove expired newsletter confirmation requests');

// The admin recurring schedule and deployed page changes share one index runner.

Schedule::command('mela:index-scheduled')->everyMinute()->withoutOverlapping(30);
Schedule::command('mela:prune')->dailyAt('03:45');
Schedule::command('storage:cleanup')->hourly()->withoutOverlapping(30);
Schedule::command('newsletter:prune-confirmations')->daily()->withoutOverlapping();

Artisan::command('security:prune-events', function () {
    $retentionDays = (int) config('security.audit_retention_days');
    if ($retentionDays < 30 || $retentionDays > 3650) {
        $this->error('SECURITY_AUDIT_RETENTION_DAYS must be between 30 and 3650.');
        return 1;
    }

    $cutoff = now()->subDays($retentionDays);
    $deleted = 0;
    DB::table('security_events')->where('created_at', '<', $cutoff)
        ->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('security_incidents')
                ->whereColumn('security_incidents.event_id', 'security_events.id');
        })
        ->orderBy('id')->chunkById(1000, function ($events) use (&$deleted) {
            $deleted += DB::table('security_events')
                ->whereIn('id', $events->pluck('id'))->delete();
        });

    $this->info("Removed {$deleted} expired security events.");
    return 0;
})->purpose('Prune corporate security events past the configured retention period');

Schedule::command('security:prune-events')->dailyAt('04:15')->withoutOverlapping();

Artisan::command('security:detect-suspicious-activity', function (\App\Services\SecurityAlertDetector $detector) {
    $count = $detector->detect();
    $this->info("Processed {$count} matching source(s).");
})->purpose('Detect combined corporate authentication failures and blocked events');

Schedule::command('security:detect-suspicious-activity')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('security:refresh-disposable-domains', function (\App\Services\DisposableDomainFeedUpdater $updater) {
    $count = $updater->refresh();
    $this->info("Refreshed {$count} disposable email domains.");
    return 0;
})->purpose('Refresh the maintained disposable email domain blocklist');

Schedule::command('security:refresh-disposable-domains')->dailyAt('04:30')->withoutOverlapping();
