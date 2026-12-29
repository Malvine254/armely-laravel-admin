<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsurePaymentsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $enabled = config('payments.enabled');
        if ($enabled !== true) {
            if ($enabled === null) {
                Log::error('Invalid Store payment configuration; online payments are disabled.');
            }

            return response()->json([
                'success' => false,
                'message' => 'Online payments are temporarily unavailable. Please contact us to coordinate payment.',
            ], 503);
        }

        return $next($request);
    }
}
