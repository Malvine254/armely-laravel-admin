<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SecurityEventRecorder
{
    private const EVENTS = [
        'authentication.succeeded' => 'success',
        'authentication.failed' => 'failure',
        'authentication.logged_out' => 'success',
        'password_reset.requested' => 'attempt',
        'password_reset.completed' => 'success',
        'public_form.attempted' => 'attempt',
        'public_form.throttled' => 'blocked',
        'public_form.captcha_failed' => 'blocked',
        'public_form.email_domain_blocked' => 'blocked',
        'security.history_viewed' => 'success',
        'security.sessions_viewed' => 'success',
        'security.session_revoked' => 'success',
        'security.domain_policies_viewed' => 'success',
        'security.domain_policy_changed' => 'success',
        'security.ip_restrictions_viewed' => 'success',
        'security.ip_restriction_created' => 'success',
        'security.ip_restriction_revoked' => 'success',
        'security.ip_request_blocked' => 'blocked',
        'security.alerts_viewed' => 'success',
        'security.alert_acknowledged' => 'success',
        'security.alert_settings_updated' => 'success',
        'security.incidents_viewed' => 'success',
        'security.incident_opened' => 'success',
        'security.incident_updated' => 'success',
    ];

    public function record(
        Request $request,
        string $event,
        ?int $actorId = null,
        ?string $email = null,
        ?string $formName = null,
        ?int $subjectId = null,
        ?int $sessionId = null
    ): void {
        if (! isset(self::EVENTS[$event])) {
            throw new InvalidArgumentException('Unsupported security event.');
        }

        if ($formName !== null && ! preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $formName)) {
            throw new InvalidArgumentException('Invalid security event form name.');
        }

        $requestId = $request->attributes->get('security_request_id');
        if (! \is_string($requestId)) {
            $requestId = (string) Str::uuid();
            $request->attributes->set('security_request_id', $requestId);
        }

        $ip = $request->ip();
        DB::table('security_events')->insert([
            'event_type' => $event,
            'outcome' => self::EVENTS[$event],
            'application' => 'corporate',
            'request_id' => $requestId,
            'actor_id' => $actorId,
            'subject_id' => $subjectId,
            'session_id' => $sessionId,
            'account_hash' => $email === null ? null : $this->accountHash($email),
            'source_ip' => \is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $this->normalizeAddress($ip) : null,
            'browser' => $this->browser($request->userAgent() ?? ''),
            'form_name' => $formName,
            'created_at' => now(),
        ]);
    }

    public function recordCaptchaFailure(Request $request, ?string $email, string $formName): void
    {
        $this->record($request, 'public_form.captcha_failed', null, $email, $formName);
    }

    public function accountHash(string $email): string
    {
        return hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
    }

    private function normalizeAddress(string $address): string
    {
        $packed = inet_pton($address);

        return $packed === false ? $address : (string) inet_ntop($packed);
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
