<?php

namespace App\Http\Middleware;

use App\Services\SecurityDomainPolicy;
use App\Services\SecurityEventRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ProtectPublicForm
{
    public function __construct(
        private SecurityEventRecorder $recorder,
        private SecurityDomainPolicy $domainPolicy
    ) {}

    public function handle(Request $request, Closure $next, string $form): Response
    {
        $email = $this->email($request, $form);
        $this->recorder->record($request, 'public_form.attempted', null, $email, $form);

        $settings = config('security.public_forms');
        $source = $request->ip();
        if (!\is_string($source) || !filter_var($source, FILTER_VALIDATE_IP)) {
            $this->recorder->record($request, 'public_form.throttled', null, $email, $form);
            return response()->json(['message' => 'Unable to verify request source.'], 403);
        }
        $sourceKey = 'public-form:source:'.hash_hmac('sha256', $source, (string) config('app.key'));
        $sourceLimit = max(1, (int) $settings['source_per_minute']);
        if (RateLimiter::tooManyAttempts($sourceKey, $sourceLimit)) {
            $this->recorder->record($request, 'public_form.throttled', null, $email, $form);
            return $this->limited($request);
        }
        RateLimiter::hit($sourceKey, 60);

        if ($email !== null) {
            $recipientKey = 'public-form:recipient:'.hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
            $recipientLimit = max(1, (int) $settings['recipient_per_hour']);
            if (RateLimiter::tooManyAttempts($recipientKey, $recipientLimit)) {
                $this->recorder->record($request, 'public_form.throttled', null, $email, $form);
                return $this->limited($request);
            }
            RateLimiter::hit($recipientKey, 3600);

            if ($this->domainPolicy->isBlocked($email)) {
                $this->recorder->record($request, 'public_form.email_domain_blocked', null, $email, $form);
                return $request->expectsJson()
                    ? response()->json(['message' => 'This email domain cannot be used for this form.'], 422)
                    : redirect()->back()->withErrors(['email' => 'This email domain cannot be used for this form.']);
            }
        }

        return $next($request);
    }

    private function email(Request $request, string $form): ?string
    {
        $email = $request->input($form === 'event-registration' ? 'work_email' : 'email');
        return \is_string($email) && \strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL)
            ? trim($email) : null;
    }

    private function limited(Request $request): Response
    {
        return $request->expectsJson()
            ? response()->json(['message' => 'Too many submissions. Please try again later.'], 429)
            : response('Too many submissions. Please try again later.', 429);
    }
}
