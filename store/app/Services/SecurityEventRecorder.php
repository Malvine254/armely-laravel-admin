<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SecurityEventRecorder
{
    public function __construct(private SecurityIpRestrictions $ipAddresses) {}

    private const EVENTS = [
        'authentication.succeeded' => 'success',
        'authentication.failed' => 'failure',
        'authentication.captcha_failed' => 'blocked',
        'authentication.denied' => 'blocked',
        'registration.captcha_failed' => 'blocked',
        'registration.attempted' => 'attempt',
        'registration.created' => 'success',
        'registration.domain_blocked' => 'blocked',
        'throttle.login' => 'blocked',
        'throttle.registration' => 'blocked',
        'throttle.verification' => 'blocked',
        'throttle.cart_share_email' => 'blocked',
        'throttle.price_alert' => 'blocked',
        'throttle.email_unsubscribe' => 'blocked',
        'throttle.password_reset_request' => 'blocked',
        'throttle.password_reset_completion' => 'blocked',
        'email_share.attempted' => 'attempt',
        'email_share.succeeded' => 'success',
        'email_share.failed' => 'failure',
        'email_share.invalid_link' => 'blocked',
        'email_unsubscribe.attempted' => 'attempt',
        'email_unsubscribe.succeeded' => 'success',
        'email_unsubscribe.failed' => 'failure',
        'password_reset.requested' => 'attempt',
        'password_reset.link_sent' => 'success',
        'password_reset.delivery_failed' => 'failure',
        'password_reset.completion_attempted' => 'attempt',
        'password_reset.completed' => 'success',
        'password_reset.failed' => 'failure',
        'security.overview_viewed' => 'success',
        'security.history_viewed' => 'success',
        'security.sessions_viewed' => 'success',
        'security.session_revoked' => 'success',
        'security.account_tokens_revoked' => 'success',
        'security.incidents_viewed' => 'success',
        'security.incident_opened' => 'success',
        'security.incident_updated' => 'success',
        'security.domain_policies_viewed' => 'success',
        'security.domain_policy_changed' => 'success',
        'security.ip_restrictions_viewed' => 'success',
        'security.ip_restriction_created' => 'success',
        'security.ip_restriction_revoked' => 'success',
        'security.ip_request_blocked' => 'blocked',
        'security.alerts_viewed' => 'success',
        'security.alert_acknowledged' => 'success',
        'security.alert_settings_viewed' => 'success',
        'security.alert_settings_updated' => 'success',
    ];

    public function record(Request $request, string $event, ?int $actorId = null, ?string $email = null, ?int $subjectId = null, ?int $sessionId = null): void
    {
        if (!isset(self::EVENTS[$event])) {
            throw new InvalidArgumentException('Unsupported security event.');
        }

        $requestId = $request->attributes->get('security_request_id');
        if (!is_string($requestId)) {
            $requestId = (string) Str::uuid();
            $request->attributes->set('security_request_id', $requestId);
        }

        $ip = $request->ip();
        DB::table('security_events')->insert([
            'event_type' => $event,
            'outcome' => self::EVENTS[$event],
            'application' => 'store',
            'request_id' => $requestId,
            'actor_id' => $actorId,
            'subject_id' => $subjectId,
            'session_id' => $sessionId,
            'account_hash' => $email === null ? null : $this->accountHash($email),
            'source_ip' => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP)
                ? $this->ipAddresses->normalizeAddress($ip) : null,
            'browser' => $this->browser($request->userAgent() ?? ''),
            'created_at' => now(),
        ]);
    }

    public function accountHash(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
    }

    private function browser(string $agent): string
    {
        foreach (['Edg/' => 'Edge', 'Firefox/' => 'Firefox', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari'] as $marker => $name) {
            if (str_contains($agent, $marker)) {
                return $name;
            }
        }

        return 'Other';
    }
}
