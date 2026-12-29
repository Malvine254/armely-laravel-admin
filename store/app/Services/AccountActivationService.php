<?php

namespace App\Services;

use App\Models\User;
use App\Support\FrontendUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AccountActivationService
{
    public function __construct(private AzureGraphMailService $mailer)
    {
    }

    public function issueToken(User $user): string
    {
        DB::table('email_activation_tokens')->where('email', $user->email)->delete();

        $token = Str::random(64);
        DB::table('email_activation_tokens')->insert([
            'email' => $user->email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        return $token;
    }

    public function send(User $user, string $token): bool
    {
        $url = FrontendUrl::base() . '/activate-account?token=' . urlencode($token) . '&email=' . urlencode($user->email);
        $sent = $this->mailer->sendActivationEmail($user->email, $user->name, $url);

        if (!$sent) {
            Log::warning('Azure Graph activation email was not sent; SMTP fallback is disabled for this flow.', [
                'user_id' => $user->id,
            ]);
        }

        return $sent;
    }
}
