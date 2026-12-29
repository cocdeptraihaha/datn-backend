<?php

namespace App\Providers;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\OrderServiceRequest;
use App\Models\PersonalAccessToken;
use App\Models\Plan;
use App\Models\PlatformInvoice;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserTenant;
use App\Observers\CategoryObserver;
use App\Observers\OrderNotificationObserver;
use App\Observers\OrderRefundNotificationObserver;
use App\Observers\OrderServiceRequestNotificationObserver;
use App\Observers\ProductObserver;
use App\Observers\ProductVariantObserver;
use App\Observers\UserPlatformGuardObserver;
use App\Policies\PlanPolicy;
use App\Policies\PlatformInvoicePolicy;
use App\Policies\TenantPolicy;
use App\Policies\UserPolicy;
use App\Services\MerchantRealtime;
use App\Services\Platform\Contracts\DnsLookup;
use App\Services\Platform\Contracts\SslProbe;
use App\Services\Platform\SystemDnsLookup;
use App\Services\Platform\SystemProbe;
use App\Services\Platform\SystemSslProbe;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            DnsLookup::class,
            SystemDnsLookup::class,
        );
        $this->app->bind(
            SslProbe::class,
            SystemSslProbe::class,
        );
        $this->app->singleton(SystemProbe::class);
    }

    public function boot(): void
    {
        Order::created(function ($order) {
            $tenantId = tenant('id');

            if (empty($tenantId) || config('broadcasting.default') !== 'reverb') {
                return;
            }

            $order->getConnection()->afterCommit(fn () => MerchantRealtime::send('orders', [$tenantId]));
        });

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
        Sanctum::authenticateAccessTokensUsing(
            static fn ($accessToken, bool $isValid): bool => $isValid
                && (! $accessToken instanceof PersonalAccessToken || ! $accessToken->isExpired()),
        );

        $trustedProxies = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('app.trusted_proxies', '')),
        )));

        if ($trustedProxies !== []) {
            TrustProxies::at($trustedProxies);
        }

        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Plan::class, PlanPolicy::class);
        Gate::policy(PlatformInvoice::class, PlatformInvoicePolicy::class);

        User::observe(UserPlatformGuardObserver::class);
        Product::observe(ProductObserver::class);
        ProductVariant::observe(ProductVariantObserver::class);
        Category::observe(CategoryObserver::class);
        Order::observe(OrderNotificationObserver::class);
        OrderRefund::observe(OrderRefundNotificationObserver::class);
        OrderServiceRequest::observe(OrderServiceRequestNotificationObserver::class);

        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('product-search', static function (Request $request) {
            if (! $request->filled('search')) {
                return Limit::none();
            }

            return Limit::perMinute(60)->by('tenant:'.(tenant('id') ?? 'central').'|ip:'.$request->ip());
        });

        // One named limiter shared by every AI endpoint so the per-shop daily
        // counter is combined across storefront chat, admin chat, description
        // and layout calls. Throttle middleware runs before InitializeTenancyForAdmin,
        // so the admin store key is resolved from the same membership rule.
        RateLimiter::for('ai', static function (Request $request) {
            $isStorefront = $request->is('api/ai/storefront/*');
            $user = $request->user();
            $tenant = null;

            if ($isStorefront) {
                $tenant = tenant('id');
            } elseif ($user) {
                $query = UserTenant::query()->where('user_id', $user->id);
                $header = $request->header('X-Tenant-Id');

                if (is_string($header) && $header !== '') {
                    $query->where('tenant_id', $header);
                }

                $tenant = $query->orderBy('created_at')->value('tenant_id');
            }

            $tenant = (string) ($tenant ?? tenant('id') ?? 'central');
            $scope = $isStorefront ? 'storefront' : 'admin';
            $perMinute = $isStorefront
                ? (int) config('services.gemini.storefront_per_minute', 10)
                : (int) config('services.gemini.admin_per_minute', 20);
            $actor = $user?->id ? 'user:'.$user->id : 'ip:'.$request->ip();

            return [
                Limit::perMinute($perMinute)->by('ai-actor|'.$scope.'|'.$tenant.'|'.$actor),
                Limit::perDay((int) config('services.gemini.tenant_daily_limit', 30))
                    ->by('ai-tenant-daily|'.$tenant),
            ];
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

        RateLimiter::for('refund-recipient', static fn (Request $request) => Limit::perMinute(20)
            ->by('refund-recipient:'.tenant('id').':'.$request->ip()));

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
