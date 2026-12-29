<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Failed;
use App\Listeners\LogSuccessfulLogin;
use App\Listeners\LogSuccessfulLogout;
use App\Listeners\LogFailedLogin;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\URL;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Cache;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (in_array(strtolower(trim((string) config('app.env'))), ['', 'production'], true)
            && (config('app.debug') || config('app.debug_requested'))) {
            config(['app.debug' => false]);
            Log::critical('Production debug mode was requested and has been disabled.');
        }

        RateLimiter::for('newsletter-subscribe', function (Request $request) {
            $key = (string) config('app.key');
            $onLimit = function (Request $limitedRequest, array $headers) use ($key) {
                $source = (string) $limitedRequest->ip();
                if (Cache::add('newsletter:throttle-log:'.hash_hmac('sha256', $source, $key), true, 60)) {
                    Log::notice('Newsletter signup rate limited.', ['event' => 'newsletter.rate_limited', 'ip' => $source]);
                }

                return $limitedRequest->expectsJson()
                    ? response()->json(['message' => 'Too Many Attempts.'], 429, $headers)
                    : response('Too Many Attempts.', 429, $headers);
            };
            $limits = [
                Limit::perMinute(max(1, (int) config('newsletter.source_per_minute', 10)))
                    ->by('newsletter:source:'.hash_hmac('sha256', (string) $request->ip(), $key))->response($onLimit),
            ];
            $email = $request->input('email');
            if (is_string($email) && strlen($email) <= 255 && str_contains($email, '@')) {
                $limits[] = Limit::perHour(max(1, (int) config('newsletter.email_per_hour', 3)))
                    ->by('newsletter:recipient:'.hash_hmac('sha256', strtolower(trim($email)), $key))->response($onLimit);
            }

            return $limits;
        });

        // Keep generated URLs and assets on the same host as the incoming request.
        // If a canonical host is configured, generated URLs and assets follow it;
        // otherwise they stay on the incoming request host to avoid asset drift.
        if (!$this->app->runningInConsole()) {
            $requestHost = strtolower((string) request()->getHost());
            $canonicalHost = strtolower(trim((string) config('app.canonical_host', '')));
            $requestRoot = $canonicalHost !== '' && !in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
                ? 'https://' . $canonicalHost
                : request()->getSchemeAndHttpHost();
            $assetUrl = (string) config('app.asset_url', '');
            $assetHost = strtolower((string) (parse_url($assetUrl, PHP_URL_HOST) ?? ''));
            $assetPath = (string) (parse_url($assetUrl, PHP_URL_PATH) ?? '');
            $isStoreRequest = request()->is('store*');

            if (!$isStoreRequest) {
                URL::forceRootUrl($requestRoot);

                // If ASSET_URL is empty, points to a different host, or points into /store,
                // force it to the current request origin for consistent asset loading.
                if (
                    $assetUrl === ''
                    || ($assetHost !== '' && $assetHost !== $requestHost)
                    || ($assetUrl !== '' && str_contains($assetPath, '/store'))
                ) {
                    config(['app.asset_url' => $requestRoot]);
                }
            }

            if ($assetUrl !== '' && str_contains($assetPath, '/store') && !$isStoreRequest) {
                config(['app.asset_url' => $requestRoot]);
            }
        }

        // Register login/logout listeners
        Event::listen(Login::class, LogSuccessfulLogin::class);
        Event::listen(Logout::class, LogSuccessfulLogout::class);
        Event::listen(Failed::class, LogFailedLogin::class);

        View::composer('layouts.public', function ($view) {
            $siteAnnouncementBanner = null;

            try {
                if (Schema::hasTable('website_ad_banners')) {
                    $banner = DB::table('website_ad_banners')
                        ->where('is_active', true)
                        ->where('page', 'global')
                        ->where(function ($query) {
                            $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
                        })
                        ->where(function ($query) {
                            $query->whereNull('ends_at')->orWhere('ends_at', '>=', now());
                        })
                        ->orderBy('display_order')
                        ->orderByDesc('id')
                        ->first();

                    if ($banner) {
                        $updatedAt = !empty($banner->updated_at) ? strtotime((string) $banner->updated_at) : time();

                        $siteAnnouncementBanner = (object) [
                            'id' => $banner->id,
                            'headline' => $banner->headline,
                            'message' => $banner->message,
                            'button_label' => $banner->button_label,
                            'button_url' => $banner->button_url,
                            'background_style' => $banner->background_style,
                            'image_url' => !empty($banner->image_path) ? asset('storage/' . ltrim((string) $banner->image_path, '/')) : null,
                            'banner_key' => 'announcement-banner-' . $banner->id . '-' . $updatedAt,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to load site announcement banner', ['error' => $e->getMessage()]);
            }

            $view->with('siteAnnouncementBanner', $siteAnnouncementBanner);
        });

        // Auto-clear compiled Blade views when view sources change.
        // This avoids having to run `php artisan view:clear` after pushing updated views
        // (useful for hosts like GoDaddy where manual cache clearing is inconvenient).
        try {
            $viewsPath = resource_path('views');
            $hashFile = storage_path('framework/cache/views_hash.txt');

            if (File::exists($viewsPath)) {
                $files = File::allFiles($viewsPath);
                $acc = '';
                foreach ($files as $f) {
                    $acc .= $f->getRealPath() . '|' . $f->getMTime();
                }
                $hash = md5($acc);

                if (!File::exists($hashFile) || File::get($hashFile) !== $hash) {
                    // Clear compiled views so Blade recompiles with the new templates
                    Artisan::call('view:clear');
                    File::put($hashFile, $hash);
                    Log::info('Blade view cache cleared automatically due to view changes.');
                }
            }
        } catch (\Throwable $e) {
            // Don't break the app if this check fails; log for diagnostics.
            Log::warning('Automatic view cache check failed: ' . $e->getMessage());
        }
    }
}
