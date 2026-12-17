<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ThrottleAdminAuthentication
{
    public function handle(Request $request, Closure $next, string $flow): Response
    {
        $email = $request->input('email');
        $email = is_string($email) ? Str::lower(trim($email)) : '';
        $request->merge(['email' => $email]);

        $accountKey = 'admin-auth:'.$flow.':account:'.hash('sha256', $email);
        $ipKey = 'admin-auth:'.$flow.':ip:'.hash('sha256', (string) $request->ip());
        $store = Cache::store(config('cache.limiter'));
        $settings = config('admin_security.'.$flow);

        try {
            $response = $store->lock($ipKey.':lock', 60)->block(5, function () use ($store, $ipKey, $accountKey, $settings, $request, $next, $flow) {
                return $store->lock($accountKey.':lock', 60)->block(5, function () use ($ipKey, $accountKey, $settings, $request, $next, $flow) {
                    foreach ([$ipKey => $settings['ip_attempts'], $accountKey => $settings['account_attempts']] as $key => $limit) {
                        if (RateLimiter::tooManyAttempts($key, $limit)) {
                            return response('Too many attempts. Please try again later.', 429)
                                ->header('Retry-After', max(1, RateLimiter::availableIn($key)));
                        }
                    }

                    RateLimiter::hit($ipKey, $settings['decay_seconds']);
                    if ($flow === 'reset') {
                        RateLimiter::hit($accountKey, $settings['decay_seconds']);
                        return null;
                    }

                    $response = $next($request);
                    if ($request->attributes->get('admin_auth_succeeded') === true && Auth::guard('admin')->check()) {
                        RateLimiter::clear($accountKey);
                    } elseif ($request->attributes->get('admin_auth_attempted') === true) {
                        RateLimiter::hit($accountKey, $settings['decay_seconds']);
                    }

                    return $response;
                });
            });
        } catch (LockTimeoutException $exception) {
            Log::warning('Admin authentication rate-limit lock timed out', ['flow' => $flow]);
            return response('Authentication is temporarily busy. Please try again.', 503)
                ->header('Retry-After', 5);
        }

        return $response ?? $next($request);
    }
}
