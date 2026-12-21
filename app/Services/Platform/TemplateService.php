<?php

namespace App\Services\Platform;

use App\Models\Plan;
use App\Models\PuckComponent;
use App\Models\PuckTemplate;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\SitePage\SitePageService;
use App\Services\Subscription\SubscriptionManager;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TemplateService
{
    public function __construct(
        private readonly FeatureFlagService $flags,
        private readonly SubscriptionManager $subscriptions,
    ) {}

    public function assertPageComponentsAllowed(?Tenant $tenant, array $data, bool $enforcePremium = true): void
    {
        $types = $this->collectBlockTypes($data);

        if ($types === []) {
            return;
        }

        $registry = PuckComponent::query()->whereIn('key', $types)->get();

        if ($registry->isEmpty()) {
            return;
        }

        foreach ($registry as $component) {
            if (! $component->is_enabled) {
                throw ValidationException::withMessages([
                    'data' => ["Component [{$component->key}] đang bị tắt."],
                ]);
            }

            if (! $enforcePremium || ! $component->is_premium || $tenant === null) {
                continue;
            }

            if (! $this->tenantHasComponentAccess($tenant, $component)) {
                throw ValidationException::withMessages([
                    'data' => ["Gói hiện tại không có quyền dùng component premium [{$component->key}]."],
                ]);
            }
        }
    }

    public function seedDefaultForTenant(Tenant $tenant): bool
    {
        $template = PuckTemplate::query()
            ->where('is_default', true)
            ->where('status', 'published')
            ->orderByDesc('id')
            ->first();

        if ($template === null) {
            return false;
        }

        return $this->applyTemplateToTenant($template, $tenant, true);
    }

    public function applyDefaultTemplate(Tenant $tenant, bool $overwrite = false): bool
    {
        $template = PuckTemplate::query()
            ->where('is_default', true)
            ->where('status', 'published')
            ->orderByDesc('id')
            ->first();

        if ($template === null) {
            return false;
        }

        return $this->applyTemplateToTenant($template, $tenant, $overwrite);
    }

    public function applyTemplateToTenant(PuckTemplate $template, Tenant $tenant, bool $overwrite = false): bool
    {
        $pages = $this->pagesFromTemplate($template->data);

        if ($pages === []) {
            return false;
        }

        if (! $this->isTemplateEligibleForTenant($template, $tenant)) {
            return false;
        }

        foreach ($pages as $page) {
            try {
                $this->assertPageComponentsAllowed($tenant, $page['data'], true);
            } catch (ValidationException) {
                return false;
            }
        }

        $apply = function () use ($pages, $overwrite) {
            if (! Schema::hasTable('site_pages')) {
                return false;
            }

            foreach ($pages as $page) {
                $existing = SitePage::query()->where('slug', $page['slug'])->first();

                if ($existing !== null && ! $overwrite) {
                    continue;
                }

                SitePage::query()->updateOrCreate(
                    ['slug' => $page['slug']],
                    [
                        'title' => $page['title'],
                        'published_title' => $page['title'],
                        'page_type' => $page['page_type'],
                        'draft_data' => $page['data'],
                        'published_data' => $page['data'],
                        'draft_version' => 1,
                        'published_version' => 1,
                        'published_at' => now(),
                    ],
                );
            }

            return true;
        };

        if (tenancy()->initialized && (string) tenant('id') === (string) $tenant->id) {
            return (bool) $apply();
        }

        return (bool) $tenant->run($apply);
    }

    public function isTemplateEligibleForTenant(PuckTemplate $template, Tenant $tenant): bool
    {
        if ($template->required_plan_id === null) {
            return true;
        }

        if (! Plan::query()->whereKey($template->required_plan_id)->where('is_active', true)->exists()) {
            return false;
        }

        $subscription = $this->subscriptions->effective($tenant);
        $planId = $subscription?->plan_id;

        if ($planId === null) {
            return false;
        }

        return $this->planSatisfiesRequiredPlanId((int) $planId, (int) $template->required_plan_id);
    }

    public function seedFallbackIfEmpty(Tenant $tenant): bool
    {
        $run = function () {
            if (! Schema::hasTable('site_pages')) {
                return false;
            }

            if (SitePage::query()->exists()) {
                return false;
            }

            app(TenantSitePageSeeder::class)->run();

            return true;
        };

        if (tenancy()->initialized && (string) tenant('id') === (string) $tenant->id) {
            return (bool) $run();
        }

        return (bool) $tenant->run($run);
    }

    /**
     * @return array<int, array{slug: string, title: string, page_type: string, data: array<string, mixed>}>
     */
    public function pagesFromTemplate(mixed $data): array
    {
        if (! is_array($data)) {
            return [];
        }

        $rawPages = isset($data['pages']) && is_array($data['pages'])
            ? $data['pages']
            : [[
                'slug' => $data['slug'] ?? 'home',
                'title' => $data['title'] ?? 'Trang chủ',
                'page_type' => $data['page_type'] ?? 'home',
                'data' => $data['data'] ?? $data,
            ]];

        $pages = [];

        foreach ($rawPages as $page) {
            if (! is_array($page)) {
                continue;
            }

            $slug = Str::slug((string) ($page['slug'] ?? 'home')) ?: 'home';
            $pageData = $page['data'] ?? null;

            if (! is_array($pageData) || ! isset($pageData['content'], $pageData['root'])) {
                continue;
            }

            $pages[] = [
                'slug' => $slug,
                'title' => (string) ($page['title'] ?? $slug),
                'page_type' => in_array($page['page_type'] ?? 'content', SitePageService::PAGE_TYPES, true)
                    ? (string) $page['page_type']
                    : 'content',
                'data' => $pageData,
            ];
        }

        return $pages;
    }

    private function planSatisfiesRequiredPlanId(int $planId, int $requiredPlanId): bool
    {
        if ($planId === $requiredPlanId) {
            return true;
        }

        $plan = Plan::query()->whereKey($planId)->where('is_active', true)->first();
        $required = Plan::query()->whereKey($requiredPlanId)->where('is_active', true)->first();

        if ($plan === null || $required === null) {
            return false;
        }

        $monthly = $plan->interval === 'year' ? (float) $plan->price / 12 : (float) $plan->price;
        $requiredMonthly = $required->interval === 'year' ? (float) $required->price / 12 : (float) $required->price;

        return $monthly >= $requiredMonthly;
    }

    /**
     * @return array<int, string>
     */
    private function collectBlockTypes(mixed $value): array
    {
        $types = [];

        if (! is_array($value)) {
            return $types;
        }

        if (isset($value['type']) && is_string($value['type'])) {
            $types[] = $value['type'];
        }

        foreach ($value as $key => $item) {
            if ($key === 'blocks' || is_array($item)) {
                array_push($types, ...$this->collectBlockTypes($item));
            }
        }

        return array_values(array_unique($types));
    }

    private function tenantHasComponentAccess(Tenant $tenant, PuckComponent $component): bool
    {
        if ($this->flags->enabled('premium_components', $tenant)) {
            return true;
        }

        if ($component->required_plan_id !== null) {
            $subscription = Subscription::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['active', 'trialing'])
                ->orderByDesc('id')
                ->first();

            if ($subscription?->plan_id === $component->required_plan_id) {
                return true;
            }
        }

        return $this->flags->enabled($component->key, $tenant)
            || $this->flags->enabled('component:'.$component->key, $tenant);
    }
}
