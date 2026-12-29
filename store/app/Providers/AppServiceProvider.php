<?php

namespace App\Providers;

use App\Services\SecurityEventRecorder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Vite;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (in_array(strtolower(trim((string) config('app.env'))), ['', 'production'], true)
            && (config('app.debug') || config('app.debug_requested'))) {
            config(['app.debug' => false]);
            Log::critical('Production debug mode was requested and has been disabled.');
        }

        foreach ([
            'login',
            'registration',
            'verification',
            'cart_share_email',
            'price_alert',
            'email_unsubscribe',
            'password_reset_request',
            'password_reset_completion',
        ] as $purpose) {
            RateLimiter::for('security-'.$purpose, function (Request $request) use ($purpose) {
                $emailField = match ($purpose) {
                    'cart_share_email' => 'to_email',
                    'price_alert', 'email_unsubscribe' => null,
                    default => 'email',
                };
                $onLimit = function (Request $limitedRequest, array $headers) use ($purpose, $emailField) {
                    $sourceKey = hash_hmac('sha256', (string) ($limitedRequest->ip() ?? 'unknown'), (string) config('app.key'));
                    $deduplicationKey = "security-throttle-event:{$purpose}:{$sourceKey}";
                    if (Cache::add($deduplicationKey, true, 60)) {
                        try {
                            $email = $emailField === null ? null : $limitedRequest->input($emailField);
                            app(SecurityEventRecorder::class)->record(
                                $limitedRequest,
                                'throttle.'.$purpose,
                                null,
                                is_string($email) && strlen($email) <= 255 && str_contains($email, '@') ? $email : null
                            );
                        } catch (\Throwable $exception) {
                            Cache::forget($deduplicationKey);
                            throw $exception;
                        }
                    }

                    return response()->json(['message' => 'Too Many Attempts.'], 429, $headers);
                };
                $limits = [
                    Limit::perMinute((int) config("security.{$purpose}.source_per_minute"))
                        ->by($purpose.':source:'.($request->ip() ?? 'unknown'))->response($onLimit),
                ];

                $email = $emailField === null ? null : $request->input($emailField);
                if ($emailField !== null && is_string($email) && strlen($email) <= 255 && str_contains($email, '@')) {
                    $emailKey = hash_hmac('sha256', strtolower(trim($email)), (string) config('app.key'));
                    $limits[] = Limit::perHour((int) config("security.{$purpose}.email_per_hour"))
                        ->by($purpose.':email:'.$emailKey)->response($onLimit);
                }

                return $limits;
            });
        }

        // The browser URL prefix (/store/) is independent from the physical
        // manifest location inside this Laravel application's public folder.
        Vite::useBuildDirectory((string) env('VITE_BUILD_DIRECTORY', 'build'));
    }
}
