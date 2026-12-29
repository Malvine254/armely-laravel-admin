<?php

use App\Models\AppSetting;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active.user' => \App\Http\Middleware\EnsureUserIsActive::class,
            'admin.role' => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'security.ip' => \App\Http\Middleware\RestrictSecurityIp::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\KickOffDuePriceSync::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\KickOffDuePriceSync::class,
            \App\Http\Middleware\KickOffDueLifecycleEmails::class,
        ]);

        // API routes are token-based and should never redirect to a web login route.
        $middleware->redirectGuestsTo(function ($request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return '/login';
        });

        // Allow admin routes to bypass maintenance mode
        $middleware->preventRequestsDuringMaintenance(except: [
            'api/v1/auth/login',
            'api/v1/admin/*',
            'admin/*',
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('security:detect-suspicious-activity')
            ->everyFiveMinutes()
            ->name('detect-security-activity')
            ->withoutOverlapping();

        $schedule->job(\App\Jobs\CheckExpiringQuotesJob::class)
            ->hourly()
            ->name('check-expiring-quotes')
            ->withoutOverlapping();

        // Evaluate schedule every minute and dispatch only on exact configured
        // HH:MM in the configured timezone.
        $priceSyncTime = '18:00';
        $priceSyncTimezone = 'America/Chicago';

        try {
            $configuredTime = (string) AppSetting::getValue('price_sync.time', '18:00');
            if (preg_match('/^\d{2}:\d{2}$/', $configuredTime)) {
                $priceSyncTime = $configuredTime;
            }

            $configuredTimezone = (string) AppSetting::getValue('price_sync.timezone', 'America/Chicago');
            if (in_array($configuredTimezone, timezone_identifiers_list(), true)) {
                $priceSyncTimezone = $configuredTimezone;
            }
        } catch (\Throwable) {
            // Use defaults when app settings are not available.
        }

        $schedule->command('price-sync:dispatch-scheduled')
            ->dailyAt($priceSyncTime)
            ->timezone($priceSyncTimezone)
            ->name('dispatch-scheduled-price-sync')
            ->withoutOverlapping();

        $schedule->command('price-sync:dispatch-scheduled')
            ->everyMinute()
            ->name('dispatch-scheduled-price-sync-fallback')
            ->withoutOverlapping();

        $schedule->call(function () {
            $orders = \App\Models\Order::whereIn('status', ['pending', 'processing', 'shipped'])
                ->get();

            foreach ($orders as $order) {
                \App\Jobs\UpdateOrderStatusJob::dispatch($order);
            }
        })
            ->everyThirtyMinutes()
            ->name('update-order-statuses')
            ->withoutOverlapping();

        // Lifecycle mail must execute even when a dedicated database queue
        // worker is unavailable. Running the orchestrator synchronously keeps
        // the scheduler as the single reliable clock; each campaign still has
        // its own database idempotency and frequency guards.
        $schedule->call(function (): void {
            \App\Jobs\ProcessReminderSubscriptionsJob::dispatchSync();
        })
            ->everyThirtyMinutes()
            ->name('process-reminder-subscriptions')
            ->withoutOverlapping(20);

        // A small number of reassurance messages for orders whose carrier
        // status has not changed: days 3, 7, and 12 after shipment, then stop.
        $schedule->call(function (): void {
            \App\Jobs\ProcessOrderJourneyRemindersJob::dispatchSync();
        })
            ->dailyAt('10:00')
            ->timezone('America/Chicago')
            ->name('process-order-journey-reminders')
            ->withoutOverlapping();

        $schedule->call(function (): void {
            \App\Jobs\ProcessPriceDropAlertsJob::dispatchSync();
        })
            ->hourly()
            ->name('process-price-drop-alerts')
            ->withoutOverlapping();

        $schedule->job(\App\Jobs\ProcessInvoicePaymentRemindersJob::class, 'default', 'database')
            ->everySixHours()
            ->name('process-invoice-payment-reminders')
            ->withoutOverlapping();

        // Import flat file then sync Excel catalog files against TD SYNNEX API daily.
        $schedule->command('tdsynnex:sync-catalog')
            ->daily()
            ->name('tdsynnex-sync-catalog')
            ->withoutOverlapping();

        // Find broken supplier photos before customers do; resumes nightly
        // until the whole in-stock catalog has been checked.
        $schedule->command('products:verify-images --limit=1500 --seconds=900')
            ->dailyAt('02:30')
            ->timezone('America/Chicago')
            ->name('verify-product-images')
            ->withoutOverlapping(60);

        $schedule->command('ai-marketing:evaluate')
            ->everyThirtyMinutes()
            ->name('ai-marketing-evaluate')
            ->when(fn (): bool => (bool) config('ai_marketing.enabled')
                && (bool) config('ai_marketing.customer_intelligence_enabled'))
            ->withoutOverlapping();

        $schedule->job(new \App\Jobs\QueueMissingProductContentJob(100))
            ->hourly()
            ->name('enrich-missing-product-content')
            ->when(fn (): bool => app(\App\Services\AzureOpenAiChatService::class)->isConfigured())
            ->withoutOverlapping();

        // Advances admin-started AI content runs while the admin page is closed.
        // Kept last so its time budget never delays the other per-minute tasks.
        $schedule->command('products:content-run-work --seconds=45')
            ->everyMinute()
            ->name('product-content-run-work')
            ->when(fn (): bool => rescue(fn (): bool => \Illuminate\Support\Facades\Schema::hasTable('product_content_runs')
                && \App\Models\ProductContentRun::query()->where('status', \App\Models\ProductContentRun::ACTIVE)->exists(), false, false))
            ->withoutOverlapping(5);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Throwable $e, $request) {
            // Handle unauthenticated requests
            if ($e instanceof \Illuminate\Auth\AuthenticationException) {
                if ($request->is('api/*') || $request->expectsJson()) {
                    return response()->json([
                        'message' => 'Unauthenticated',
                        'success' => false,
                    ], 401);
                }
            }
        });
    })->create();
