<?php

namespace App\Http\Controllers;

use App\Services\AzureMailService;
use App\Services\NewsletterNotificationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class NewsletterController extends Controller
{
    public function subscribe(Request $request)
    {
        if (!Schema::hasTable('newsletter_subscribers') || !Schema::hasTable('newsletter_subscription_confirmations')) {
            Log::error('Newsletter confirmation storage is unavailable.');
            return $this->subscriptionResponse($request, false, 'Newsletter signup is temporarily unavailable.', 503);
        }

        $data = $request->validate([
            'email' => ['required', 'email:filter', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
        ], [
            'email.required' => 'Please enter your email address.',
            'email.email' => 'Please enter a valid email address.',
        ]);

        if (!empty($data['website'])) {
            Log::notice('Newsletter signup rejected.', ['event' => 'newsletter.honeypot', 'ip' => $request->ip()]);
            return $this->subscriptionResponse($request, false, 'Unable to process this signup.');
        }

        $email = AzureMailService::normalizeEmail((string) $data['email']);
        if (!AzureMailService::isDeliverableEmail($email)) {
            return $this->subscriptionResponse($request, false, 'Please use a valid email address that can receive messages.');
        }

        $existing = DB::table('newsletter_subscribers')->where('email', $email)->first();
        $suppressed = Schema::hasTable('newsletter_notification_unsubscribes')
            && DB::table('newsletter_notification_unsubscribes')->where('email', $email)->exists();
        $message = 'If confirmation is needed, check your email to complete your subscription.';
        if ($existing && $existing->status === 'active' && !$suppressed) {
            return $this->subscriptionResponse($request, true, $message);
        }

        $fromEmail = AzureMailService::outboundFromEmail();
        if ($fromEmail === '') {
            Log::error('Newsletter confirmation sender is not configured.');
            return $this->subscriptionResponse($request, false, 'Newsletter signup is temporarily unavailable.', 503);
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        $urlParts = parse_url($baseUrl);
        $scheme = strtolower((string) ($urlParts['scheme'] ?? ''));
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !is_array($urlParts)
            || !in_array($scheme, ['http', 'https'], true)
            || (in_array(strtolower(trim((string) config('app.env'))), ['', 'production'], true) && $scheme !== 'https')
            || isset($urlParts['user']) || isset($urlParts['pass']) || isset($urlParts['query']) || isset($urlParts['fragment'])) {
            Log::error('Newsletter confirmation URL is not configured securely.');
            return $this->subscriptionResponse($request, false, 'Newsletter signup is temporarily unavailable.', 503);
        }

        $token = bin2hex(random_bytes(32));
        $expiryMinutes = max(1, (int) config('newsletter.confirmation_minutes', 1440));
        DB::transaction(function () use ($email, $data, $token, $expiryMinutes) {
            DB::table('newsletter_subscription_confirmations')->where('email', $email)
                ->where('expires_at', '<=', now())->delete();
            DB::table('newsletter_subscription_confirmations')->insert([
                'email' => $email,
                'name' => trim((string) ($data['name'] ?? '')),
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addMinutes($expiryMinutes),
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        });

        try {
            $sent = app(AzureMailService::class)->sendEmail(
                $fromEmail,
                $email,
                'Confirm your Armely newsletter subscription',
                view('emails.newsletter.confirm', [
                    'confirmationUrl' => $baseUrl.route('newsletter.confirm', [], false).'#'.$token,
                    'expiryMinutes' => $expiryMinutes,
                ])->render()
            );
        } catch (\Throwable $exception) {
            Log::error('Newsletter confirmation email failed.');
            return $this->subscriptionResponse($request, false, 'Newsletter signup is temporarily unavailable.', 503);
        }
        if (!$sent) {
            Log::error('Newsletter confirmation email was not sent.');
            return $this->subscriptionResponse($request, false, 'Newsletter signup is temporarily unavailable.', 503);
        }

        Log::notice('Newsletter confirmation requested.', ['event' => 'newsletter.confirmation_requested', 'ip' => $request->ip()]);
        return $this->subscriptionResponse($request, true, $message);
    }

    public function showConfirmation()
    {
        return response()->view('newsletter.confirm')
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function confirm(Request $request): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);
        $confirmed = DB::transaction(function () use ($data) {
            $pending = DB::table('newsletter_subscription_confirmations')
                ->where('token_hash', hash('sha256', $data['token']))
                ->lockForUpdate()->first();
            if (!$pending || now()->greaterThanOrEqualTo($pending->expires_at)) {
                return null;
            }

            $subscriber = DB::table('newsletter_subscribers')->where('email', $pending->email)->lockForUpdate()->first();
            $unsubscribeToken = $subscriber->unsubscribe_token ?? Str::random(48);
            $payload = [
                'name' => $pending->name,
                'source' => 'footer',
                'status' => 'active',
                'unsubscribe_token' => $unsubscribeToken,
                'subscribed_at' => now(),
                'unsubscribed_at' => null,
                'updated_at' => now(),
            ];
            if ($subscriber) {
                DB::table('newsletter_subscribers')->where('id', $subscriber->id)->update($payload);
            } else {
                DB::table('newsletter_subscribers')->insert($payload + [
                    'email' => $pending->email,
                    'created_at' => now(),
                ]);
            }
            if (Schema::hasTable('newsletter_notification_unsubscribes')) {
                DB::table('newsletter_notification_unsubscribes')->where('email', $pending->email)->delete();
            }
            DB::table('newsletter_subscription_confirmations')->where('email', $pending->email)->delete();

            return ['email' => $pending->email, 'name' => $pending->name, 'token' => $unsubscribeToken, 'new' => !$subscriber];
        }, 3);

        if (!$confirmed) {
            Log::notice('Newsletter confirmation rejected.', ['event' => 'newsletter.confirmation_rejected', 'ip' => $request->ip()]);
            return back()->withErrors(['token' => 'This confirmation link is invalid or has expired.']);
        }

        Log::notice('Newsletter subscription confirmed.', ['event' => 'newsletter.confirmed', 'ip' => $request->ip()]);
        $this->sendSignupEmails($confirmed['email'], $confirmed['name'], $confirmed['token'], $confirmed['new']);
        return redirect()->route('newsletter.confirm')->with('status', 'Your newsletter subscription is confirmed.');
    }

    public function showUnsubscribe(string $token)
    {
        return response()->view('newsletter.confirm-unsubscribe', [
            'action' => route('newsletter.unsubscribe.submit', ['token' => $token], false),
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function showAdminUnsubscribe(Request $request)
    {
        return response()->view('newsletter.confirm-unsubscribe', [
            'action' => $request->getRequestUri(),
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function unsubscribe(Request $request, string $token): RedirectResponse
    {
        $email = DB::transaction(function () use ($token) {
            if (!Schema::hasTable('newsletter_subscribers')) {
                return null;
            }
            $subscriber = DB::table('newsletter_subscribers')
                ->where('unsubscribe_token', $token)
                ->lockForUpdate()->first();

            if ($subscriber) {
                $email = (string) ($subscriber->email ?? '');
                DB::table('newsletter_subscribers')
                    ->where('email', $email)
                    ->update([
                        'status' => 'unsubscribed',
                        'unsubscribed_at' => now(),
                        'updated_at' => now(),
                    ]);
                if (Schema::hasTable('newsletter_notification_unsubscribes')) {
                    DB::table('newsletter_notification_unsubscribes')->updateOrInsert(
                        ['email' => $email],
                        [
                            'source' => 'newsletter',
                            'unsubscribed_at' => now(),
                            'updated_at' => now(),
                            'created_at' => now(),
                        ]
                    );
                }
                if (Schema::hasTable('newsletter_subscription_confirmations')) {
                    DB::table('newsletter_subscription_confirmations')->where('email', $email)->delete();
                }
                return $email;
            }

            return null;
        }, 3);

        Log::notice('Newsletter unsubscribe processed.', [
            'event' => 'newsletter.unsubscribe',
            'ip' => $request->ip(),
            'outcome' => $email !== null ? 'success' : 'invalid',
        ]);
        return redirect()->route('newsletter.unsubscribe.confirmation', [
            'source' => 'newsletter',
            'success' => $email !== null ? '1' : '0',
            'email' => $email,
        ]);
    }

    public function unsubscribeAdmin(Request $request): RedirectResponse
    {
        $email = AzureMailService::normalizeEmail((string) $request->query('email', ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()->route('newsletter.unsubscribe.confirmation', [
                'source' => 'admin',
                'success' => '0',
            ]);
        }

        $unsubscribed = DB::transaction(function () use ($email) {
            $updatedRows = 0;
            if (Schema::hasTable('newsletter_subscribers')) {
                $updatedRows = DB::table('newsletter_subscribers')
                    ->where('email', $email)
                    ->update([
                        'status' => 'unsubscribed',
                        'unsubscribed_at' => now(),
                        'updated_at' => now(),
                    ]);
            }
            $hasSuppressionTable = Schema::hasTable('newsletter_notification_unsubscribes');
            if ($hasSuppressionTable) {
                DB::table('newsletter_notification_unsubscribes')->updateOrInsert(
                    ['email' => $email],
                    [
                        'source' => 'admin',
                        'unsubscribed_at' => now(),
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );
            }
            if (Schema::hasTable('newsletter_subscription_confirmations')) {
                DB::table('newsletter_subscription_confirmations')->where('email', $email)->delete();
            }

            return $updatedRows > 0 || $hasSuppressionTable;
        }, 3);

        Log::notice('Newsletter admin unsubscribe processed.', [
            'event' => 'newsletter.admin_unsubscribe',
            'ip' => $request->ip(),
            'outcome' => $unsubscribed ? 'success' : 'invalid',
        ]);
        return redirect()->route('newsletter.unsubscribe.confirmation', [
            'source' => 'admin',
            'success' => $unsubscribed ? '1' : '0',
            'email' => $email,
        ]);
    }

    public function unsubscribeConfirmation(Request $request): View
    {
        $source = (string) $request->query('source', 'newsletter');
        $email = AzureMailService::normalizeEmail((string) $request->query('email', ''));
        $success = (string) $request->query('success', '1') === '1';

        return view('newsletter.unsubscribe-confirmation', [
            'source' => in_array($source, ['admin', 'newsletter'], true) ? $source : 'newsletter',
            'email' => $email,
            'success' => $success,
        ]);
    }

    private function subscriptionResponse(Request $request, bool $success, string $message, int $failureStatus = 422)
    {
        if ($request->expectsJson()) {
            return response()->json(['success' => $success, 'message' => $message], $success ? 200 : $failureStatus);
        }

        return back()->with($success ? 'status' : 'newsletter_error', $message);
    }

    private function sendSignupEmails(string $email, ?string $name, string $token, bool $isNewSubscriber): void
    {
        $fromEmail = AzureMailService::outboundFromEmail();

        if ($fromEmail === '') {
            Log::warning('Newsletter signup email skipped: missing outbound sender.');
            return;
        }

        $mail = app(AzureMailService::class);
        $unsubscribeUrl = route('newsletter.unsubscribe', ['token' => $token]);
        $unsubscribeHeaders = [
            [
                'name' => 'X-List-Unsubscribe',
                'value' => '<' . $unsubscribeUrl . '>',
            ],
            [
                'name' => 'X-List-Unsubscribe-Post',
                'value' => 'List-Unsubscribe=One-Click',
            ],
        ];

        try {
            $welcomeBody = view('emails.newsletter.welcome', [
                'name' => $name,
                'email' => $email,
                'unsubscribeUrl' => $unsubscribeUrl,
            ])->render();

            $sentToSubscriber = $mail->sendEmail(
                $fromEmail,
                $email,
                'You are subscribed to Armely updates',
                $welcomeBody,
                true,
                true,
                $unsubscribeHeaders
            );

            if (!$sentToSubscriber) {
                Log::warning('Newsletter welcome email was not sent.', ['email' => $email]);
            }
        } catch (\Throwable $e) {
            Log::error('Newsletter welcome email failed: ' . $e->getMessage(), ['email' => $email, 'exception' => $e]);
        }

        foreach ($this->newsletterAdminRecipients() as $adminEmail) {
            try {
                $adminBody = view('emails.newsletter.admin-subscription-notification', [
                    'name' => $name,
                    'email' => $email,
                    'statusLabel' => $isNewSubscriber ? 'New subscriber' : 'Subscriber reactivated',
                    'subscribedAt' => now(),
                ])->render();

                $sentToAdmin = $mail->sendEmail(
                    $fromEmail,
                    $adminEmail,
                    ($isNewSubscriber ? 'New' : 'Reactivated') . ' Armely newsletter subscriber',
                    $adminBody
                );

                if (!$sentToAdmin) {
                    Log::warning('Newsletter admin notification was not sent.', ['admin_email' => $adminEmail, 'subscriber_email' => $email]);
                }
            } catch (\Throwable $e) {
                Log::error('Newsletter admin notification failed: ' . $e->getMessage(), [
                    'admin_email' => $adminEmail,
                    'subscriber_email' => $email,
                    'exception' => $e,
                ]);
            }
        }
    }

    private function newsletterAdminRecipients(): array
    {
        return app(NewsletterNotificationService::class)->adminRecipientEmails();
    }
}
