<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Services\AdminSessionRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class TrackAdminSession
{
    public function __construct(private AdminSessionRegistry $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $admin = $request->user('admin');
        if (! $admin instanceof Admin) {
            return $next($request);
        }

        if ($this->sessions->touch($request, $admin)) {
            return $next($request);
        }

        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login')->withErrors([
            'email' => 'This administrator session was revoked. Please sign in again.',
        ]);
    }
}
