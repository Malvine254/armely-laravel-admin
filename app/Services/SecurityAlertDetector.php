<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SecurityAlertDetector
{
    public function settings(): array
    {
        $stored = DB::table('security_alert_settings')->where('id', 1)->first();
        $minutes = (int) ($stored->window_minutes ?? config('security.alerts.window_minutes'));
        $failures = (int) ($stored->failed_logins ?? config('security.alerts.failed_logins'));
        $blocks = (int) ($stored->blocked_events ?? config('security.alerts.blocked_events'));

        if ($minutes < 1 || $minutes > 1440 || $failures < 1 || $failures > 10000 || $blocks < 1 || $blocks > 10000) {
            throw new InvalidArgumentException('Invalid security alert thresholds.');
        }

        return [
            'window_minutes' => $minutes,
            'failed_logins' => $failures,
            'blocked_events' => $blocks,
        ];
    }

    public function detect(): int
    {
        $settings = $this->settings();
        $minutes = $settings['window_minutes'];
        $end = now();
        $start = $end->copy()->subMinutes($minutes);
        $bucket = $end->copy()->setTimestamp(intdiv($end->timestamp, $minutes * 60) * $minutes * 60);
        $blockedTypes = [
            'public_form.throttled',
            'public_form.captcha_failed',
            'public_form.email_domain_blocked',
            'security.ip_request_blocked',
        ];
        $detected = 0;

        DB::table('security_events')
            ->where('application', 'corporate')
            ->whereNotNull('source_ip')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('event_type', ['authentication.failed', ...$blockedTypes])
            ->selectRaw('source_ip')
            ->selectRaw("SUM(CASE WHEN event_type = 'authentication.failed' THEN 1 ELSE 0 END) AS failed_logins")
            ->selectRaw("SUM(CASE WHEN event_type <> 'authentication.failed' THEN 1 ELSE 0 END) AS blocked_events")
            ->selectRaw('MAX(id) AS last_event_id')
            ->groupBy('source_ip')
            ->havingRaw('failed_logins >= ? AND blocked_events >= ?', [
                $settings['failed_logins'],
                $settings['blocked_events'],
            ])
            ->orderBy('source_ip')
            ->chunk(200, function ($sources) use ($bucket, $end, &$detected): void {
                foreach ($sources as $source) {
                    DB::table('security_alerts')->upsert([[
                        'rule' => 'repeated_authentication_failures_and_blocks',
                        'source_ip' => $source->source_ip,
                        'bucket_start' => $bucket,
                        'failed_logins' => (int) $source->failed_logins,
                        'blocked_events' => (int) $source->blocked_events,
                        'last_event_id' => (int) $source->last_event_id,
                        'detected_at' => $end,
                        'last_detected_at' => $end,
                    ]], ['rule', 'source_ip', 'bucket_start'], [
                        'failed_logins',
                        'blocked_events',
                        'last_detected_at',
                        'last_event_id' => DB::raw('GREATEST(last_event_id, VALUES(last_event_id))'),
                    ]);
                    $detected++;
                }
            });

        return $detected;
    }
}
