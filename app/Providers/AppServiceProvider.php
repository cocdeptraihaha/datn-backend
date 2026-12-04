<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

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
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('checkout', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Quoting is a read-only repricing step that legitimately runs several
        // times per order (initial quote, reprice, stale refresh). It gets its
        // own bounded limiter, scoped per tenant + cart/IP, so browsing does not
        // exhaust the stricter placement budget.
        RateLimiter::for('checkout-quote', function (Request $request) {
            $session = (string) ($request->input('session_id') ?? $request->header('X-Cart-Session') ?? '');

            return Limit::perMinute(30)->by(hash('sha256', ($request->user()?->id ?: $request->ip()).'|'.$session));
        });

        RateLimiter::for('bank-hub-simulate', function (Request $request) {
            $token = (string) $request->header('X-Payment-Token');

            return Limit::perMinute(5)->by(hash('sha256', $token.'|'.$request->ip()));
        });

        // Passwordless customer login: cap code emails and verification attempts
        // per email + IP so one address cannot be spammed or brute-forced.
        RateLimiter::for('customer-otp-send', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return Limit::perMinute(3)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('customer-otp-verify', function (Request $request) {
            $email = Str::lower((string) $request->input('email'));

            return Limit::perMinute(10)->by($email.'|'.$request->ip());
        });

        // Keep the tenant pool worker scheduled during `composer dev`.
        DevCommands::artisan('schedule:work', 'scheduler');
    }
}
