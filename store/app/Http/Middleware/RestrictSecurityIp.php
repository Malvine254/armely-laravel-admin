<?php

namespace App\Http\Middleware;

use App\Services\SecurityEventRecorder;
use App\Services\SecurityIpRestrictions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class RestrictSecurityIp
{
    public function __construct(
        private SecurityIpRestrictions $restrictions,
        private SecurityEventRecorder $recorder,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();
        if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return response()->json(['message' => 'Unable to verify request source.'], 403);
        }
        $restriction = $this->restrictions->matchingRestriction($ip);
        if ($restriction === null) {
            return $next($request);
        }

        $key = 'security-ip-block:'.$restriction->id.':'.hash_hmac('sha256', $this->restrictions->normalizeAddress($ip), (string) config('app.key'));
        if (Cache::add($key, true, 60)) {
            try {
                $this->recorder->record($request, 'security.ip_request_blocked');
            } catch (\Throwable $exception) {
                Cache::forget($key);
                throw $exception;
            }
        }

        return response()->json(['message' => 'This request is temporarily restricted. Please contact support.'], 403);
    }
}
