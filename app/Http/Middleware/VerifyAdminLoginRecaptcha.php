<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyAdminLoginRecaptcha
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->validate([
            'g-recaptcha-response' => ['required', 'string'],
        ], [
            'g-recaptcha-response.required' => 'Please verify that you are not a robot.',
        ]);

        $siteKey = trim((string) config('services.recaptcha.site_key'));
        $secret = trim((string) config('services.recaptcha.secret_key'));
        if ($siteKey === '' || $secret === '') {
            Log::error('Administrator login reCAPTCHA is not configured.');

            return response('Sign-in verification is temporarily unavailable. Please contact support.', 503);
        }

        try {
            $response = Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $secret,
                'response' => $request->input('g-recaptcha-response'),
            ]);
        } catch (ConnectionException $exception) {
            Log::warning('Administrator login reCAPTCHA service is unavailable.');

            return response('Sign-in verification is temporarily unavailable. Please try again later.', 503);
        }

        if (!$response->ok()) {
            Log::warning('Administrator login reCAPTCHA service returned an error.', ['status' => $response->status()]);

            return response('Sign-in verification is temporarily unavailable. Please try again later.', 503);
        }

        if ($response->json('success') !== true) {
            return back()->withErrors(['captcha' => 'reCAPTCHA verification failed. Please try again.'])->onlyInput('email');
        }

        return $next($request);
    }
}
