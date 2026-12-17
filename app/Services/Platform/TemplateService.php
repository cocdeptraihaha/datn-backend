<?php

namespace App\Services\Platform;

use App\Models\Plan;
use App\Models\PuckComponent;
use App\Models\PuckTemplate;
use App\Models\PuckTemplateVersion;
use App\Models\SitePage;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Subscription\SubscriptionManager;
use App\Services\Tenant\SitePageService;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TemplateService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FeatureFlagService $flags,
        private readonly QuotaService $quotas,
        private readonly SubscriptionManager $subscriptions,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(?string $industry = null, ?string $status = null): array
    {
        return PuckTemplate::query()
            ->when($industry, fn ($query) => $query->where('industry', $industry))
            ->when($status, fn ($query) => $query->where('status', $status))
            ->orderBy('id')
            ->get()
            ->map(fn (PuckTemplate $template) => $this->templateRow($template))
            ->all();
    }

    public function createTemplate(array $data, User $actor): PuckTemplate
    {
        $candidate = new PuckTemplate(['required_plan_id' => $data['required_plan_id'] ?? null]);
        $this->validateTemplateData($data['data'] ?? null, $candidate);

        $template = DB::connection($this->centralConnection())->transaction(function () use ($data, $actor) {
            $slug = $data['slug'] ?? Str::slug($data['name']);

            if (PuckTemplate::withTrashed()->where('slug', $slug)->exists()) {
                throw ValidationException::withMessages(['slug' => ['Slug mẫu đã tồn tại.']]);
            }

            $template = PuckTemplate::create([
                'name' => $data['name'],
                'slug' => $slug,
                'industry' => $data['industry'] ?? null,
                'description' => $data['description'] ?? null,
                'data' => $data['data'],
                'status' => 'draft',
                'is_default' => false,
                'version' => 1,
                'required_plan_id' => $data['required_plan_id'] ?? null,
                'created_by' => $actor->id,
            ]);

            PuckTemplateVersion::create([
                'template_id' => $template->id,
                'version' => 1,
                'data' => $data['data'],
                'note' => $data['note'] ?? null,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            $this->audit->record($actor, 'template.created', 'puck_template', $template->id, 'success', null, [
                'name' => $template->name,
                'slug' => $template->slug,
                'industry' => $template->industry,
            ]);

            return $template;
        });

        return $template->fresh();
    }

    public function updateTemplate(PuckTemplate $template, array $data, User $actor): PuckTemplate
    {
        $candidate = clone $template;

        if (array_key_exists('required_plan_id', $data)) {
            $candidate->required_plan_id = $data['required_plan_id'];
        }

        $this->validateTemplateData($data['data'] ?? $template->data, $candidate);

        DB::connection($this->centralConnection())->transaction(function () use ($template, $data, $actor) {
            $before = $template->only(['name', 'industry', 'description']);
            $template->fill(collect($data)->only(['name', 'industry', 'description', 'required_plan_id'])->all());

            if (array_key_exists('data', $data)) {
                $template->version = (int) $template->version + 1;
                $template->data = $data['data'];

                PuckTemplateVersion::create([
                    'template_id' => $template->id,
                    'version' => $template->version,
                    'data' => $data['data'],
                    'note' => $data['note'] ?? 'Cập nhật mẫu',
                    'created_by' => $actor->id,
                    'created_at' => now(),
                ]);
            }

            $template->save();

            $this->audit->record($actor, 'template.updated', 'puck_template', $template->id, 'success', null, [
                'before' => $before,
                'after' => $template->only(['name', 'industry', 'description', 'version']),
            ]);
        });

        return $template->fresh();
    }

    public function publish(PuckTemplate $template, User $actor): PuckTemplate
    {
        $this->validateTemplateData($template->data, $template);

        $template->forceFill([
            'status' => 'published',
            'published_at' => $template->published_at ?? now(),
        ])->save();

        $this->audit->record($actor, 'template.published', 'puck_template', $template->id, 'success', null, [
            'version' => $template->version,
        ]);

        return $template->fresh();
    }

    public function hide(PuckTemplate $template, User $actor): PuckTemplate
    {
        $template->forceFill([
            'status' => 'hidden',
            'is_default' => false,
        ])->save();

        $this->audit->record($actor, 'template.hidden', 'puck_template', $template->id, 'success', null, [
            'note' => 'Nội dung đã xuất bản của shop không bị thay đổi.',
        ]);

        return $template->fresh();
    }

    public function setDefault(PuckTemplate $template, User $actor): PuckTemplate
    {
        if ($template->status !== 'published') {
            throw ValidationException::withMessages(['template' => ['Chỉ mẫu đã xuất bản mới đặt làm mặc định.']]);
        }

        DB::connection($this->centralConnection())->transaction(function () use ($template, $actor) {
            PuckTemplate::query()->whereKeyNot($template->id)->where('is_default', true)->update(['is_default' => false]);
            $template->forceFill(['is_default' => true])->save();

            $this->audit->record($actor, 'template.default_set', 'puck_template', $template->id, 'success', null, [
                'slug' => $template->slug,
            ]);
        });

        return $template->fresh();
    }

    public function restoreVersion(PuckTemplate $template, int $version, User $actor): PuckTemplate
    {
        $snapshot = PuckTemplateVersion::query()
            ->where('template_id', $template->id)
            ->where('version', $version)
            ->firstOrFail();

        $this->validateTemplateData($snapshot->data, $template);

        DB::connection($this->centralConnection())->transaction(function () use ($template, $snapshot, $actor) {
            $template->version = (int) $template->version + 1;
            $template->data = $snapshot->data;
            $template->save();

            PuckTemplateVersion::create([
                'template_id' => $template->id,
                'version' => $template->version,
                'data' => $snapshot->data,
                'note' => "Khôi phục từ phiên bản {$snapshot->version}",
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);

            $this->audit->record($actor, 'template.version_restored', 'puck_template', $template->id, 'success', null, [
                'restored_version' => $snapshot->version,
                'new_version' => $template->version,
            ]);
        });

        return $template->fresh();
    }

    public function deleteTemplate(PuckTemplate $template, User $actor): void
    {
        $template->forceFill(['is_default' => false])->save();
        $template->delete();

        $this->audit->record($actor, 'template.deleted', 'puck_template', $template->id, 'success', null, ['slug' => $template->slug]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listComponents(): array
    {
        $this->ensureDefaultComponents();

        return PuckComponent::query()
            ->orderBy('key')
            ->get()
            ->map(fn (PuckComponent $component) => $this->componentRow($component))
            ->all();
    }

    public function updateComponent(PuckComponent $component, array $data, User $actor): PuckComponent
    {
        $before = $component->only(['is_enabled', 'is_premium', 'required_plan_id', 'name']);
        $component->fill(collect($data)->only(['name', 'category', 'description', 'is_enabled', 'is_premium', 'required_plan_id'])->all())->save();

        $this->audit->record($actor, 'component.updated', 'puck_component', $component->id, 'success', null, [
            'before' => $before,
            'after' => $component->only(['is_enabled', 'is_premium', 'required_plan_id', 'name']),
        ]);

        return $component->fresh();
    }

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
                // Không ghi một phần: mẫu không đủ quyền thì giữ nguyên nội dung hiện có.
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

    public function componentRow(PuckComponent $component): array
    {
        return [
            'id' => $component->id,
            'key' => $component->key,
            'name' => $component->name,
            'category' => $component->category,
            'description' => $component->description,
            'is_enabled' => (bool) $component->is_enabled,
            'is_premium' => (bool) $component->is_premium,
            'required_plan_id' => $component->required_plan_id,
            'updated_at' => $component->updated_at?->toIso8601String(),
        ];
    }

    public function templateRow(PuckTemplate $template): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'slug' => $template->slug,
            'industry' => $template->industry,
            'description' => $template->description,
            'status' => $template->status,
            'is_default' => (bool) $template->is_default,
            'version' => (int) $template->version,
            'required_plan_id' => $template->required_plan_id,
            'data' => $template->data,
            'published_at' => $template->published_at?->toIso8601String(),
            'created_at' => $template->created_at?->toIso8601String(),
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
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

    private function validateTemplateData(mixed $data, ?PuckTemplate $template): void
    {
        if (! is_array($data)) {
            throw ValidationException::withMessages(['data' => ['Dữ liệu mẫu phải là object.']]);
        }

        if ($template?->required_plan_id !== null
            && ! Plan::query()->whereKey($template->required_plan_id)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages([
                'required_plan_id' => ['Gói yêu cầu của mẫu không tồn tại hoặc đã bị tắt.'],
            ]);
        }

        $pages = $this->pagesFromTemplate($data);

        if ($pages === []) {
            throw ValidationException::withMessages(['data' => ['Mẫu phải có ít nhất một trang hợp lệ với content và root.']]);
        }

        foreach ($pages as $page) {
            $this->assertTemplateComponentsAllowed($template, $page['data']);
        }
    }

    private function assertTemplateComponentsAllowed(?PuckTemplate $template, array $data): void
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

            if (! $component->is_premium) {
                continue;
            }

            if ($template?->required_plan_id === null) {
                throw ValidationException::withMessages([
                    'data' => ["Component premium [{$component->key}] yêu cầu mẫu có required_plan_id."],
                ]);
            }

            if ($component->required_plan_id !== null
                && ! $this->planSatisfiesRequiredPlanId((int) $template->required_plan_id, (int) $component->required_plan_id)) {
                throw ValidationException::withMessages([
                    'data' => ["Gói yêu cầu của mẫu không đủ quyền cho component premium [{$component->key}]."],
                ]);
            }
        }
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

    private function ensureDefaultComponents(): void
    {
        foreach (SitePageService::COMPONENT_TYPES as $type) {
            PuckComponent::query()->firstOrCreate(
                ['key' => $type],
                ['name' => $type, 'category' => 'puck', 'is_enabled' => true, 'is_premium' => false],
            );
        }
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
