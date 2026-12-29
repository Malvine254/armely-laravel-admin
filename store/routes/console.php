<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('security:detect-suspicious-activity', function (\App\Services\SecurityAlertDetector $detector) {
    $count = $detector->detect();
    $this->info("Processed {$count} matching source(s).");
})->purpose('Detect combined Store authentication failures and blocked events');

Artisan::command('security:refresh-disposable-domains', function (\App\Services\DisposableDomainFeedUpdater $updater) {
    $count = $updater->refresh();
    $this->info("Updated {$count} disposable email domains.");
})->purpose('Refresh the validated disposable email domain blocklist');

Schedule::command('security:refresh-disposable-domains')->weeklyOn(1, '04:20');
