<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use App\Services\AzureMailService;
use Illuminate\Support\Str;
use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\QueryException;
use App\Services\SecurityEventRecorder;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::guard('admin')->check()) {
            // Keep redirects host-relative to avoid localhost/127.0.0.1 session cookie mismatches.
            return redirect('/admin/dashboard');
        }
        return view('admin.auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => 'required|email:rfc,filter',
            'password' => 'required',
        ], [
            'email.required' => 'Email is required',
            'email.email' => 'Please enter a valid email',
            'password.required' => 'Password is required',
        ]);

        $request->attributes->set('admin_auth_attempted', true);
        if (Auth::guard('admin')->attemptWhen($credentials, fn (Admin $admin) => $admin->isActive(), $request->filled('remember'))) {
            $request->session()->regenerate();
            $request->attributes->set('admin_auth_succeeded', true);
            return redirect('/admin/dashboard');
        }

        Log::warning('Admin login failed.');
        return back()->withErrors([
            'email' => 'Unable to sign in with the provided credentials.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/admin/login');
    }

    public function showReset()
    {
        return view('admin.auth.reset');
    }

    public function sendResetLink(Request $request, SecurityEventRecorder $recorder)
    {
        $request->validate([
            'email' => 'required|email:rfc,dns,filter|exists:admin,email',
        ], [
            'email.exists' => 'We could not find an admin account with that email address.',
        ]);

        $email = AzureMailService::normalizeEmail((string) $request->email);
        $recorder->record($request, 'password_reset.requested', null, $email);
        if (!AzureMailService::isDeliverableEmail($email)) {
            return back()->withErrors(['email' => 'Please provide a valid email that can receive messages.'])->withInput();
        }

        // Generate reset token
        $token = Str::random(64);

        // Store token in database (use configured table name)
        $resetTable = config('auth.passwords.admins.table');
        try {
            DB::table($resetTable)->updateOrInsert(
                ['email' => $email],
                [
                    'token' => Hash::make($token),
                    'created_at' => now()
                ]
            );
        } catch (QueryException $e) {
            // If the underlying table doesn't exist, log and return a helpful error
            Log::error('Password reset storage error: ' . $e->getMessage());
            return back()->withErrors(['email' => 'Password reset is currently unavailable. Please contact the site administrator.']);
        }

        // Send email with reset link
        $resetLink = route('admin.password.reset', ['token' => $token, 'email' => $email]);
        
        $mailer = new AzureMailService();
        $sent = $mailer->sendResetEmail($email, $resetLink);

        if ($sent) {
            return back()->with('success', 'Password reset link has been sent to your email!');
        }

        return back()->withErrors(['email' => 'Failed to send reset email. Please try again.']);
    }

    public function showResetForm(Request $request, $token)
    {
        return view('admin.auth.reset-password', [
            'token' => $token,
            'email' => $request->email
        ]);
    }

    public function resetPassword(Request $request, SecurityEventRecorder $recorder)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email:rfc,filter|exists:admin,email',
            'password' => 'required|min:8|confirmed',
        ]);

        $resetTable = config('auth.passwords.admins.table');
        $reset = DB::transaction(function () use ($resetTable, $request, $recorder) {
            $passwordReset = DB::table($resetTable)
                ->where('email', $request->email)
                ->lockForUpdate()
                ->first();

            if (!$passwordReset || !$passwordReset->created_at
                || !\Illuminate\Support\Carbon::parse($passwordReset->created_at)->addMinutes(config('auth.passwords.admins.expire'))->isFuture()
                || !Hash::check($request->token, $passwordReset->token)) {
                return false;
            }

            $admin = Admin::where('email', $request->email)->lockForUpdate()->firstOrFail();
            $admin->password = Hash::make($request->password);
            $admin->setRememberToken(Str::random(60));
            $admin->save();
            DB::table($resetTable)->where('email', $request->email)->delete();
            $recorder->record($request, 'password_reset.completed', null, (string) $request->email);

            return true;
        });

        if (!$reset) {
            return back()->withErrors(['email' => 'Invalid or expired reset token.']);
        }

        return redirect()->route('admin.login')->with('success', 'Your password has been reset successfully!');
    }
}
