<?php

namespace App\Services\Ai;

use App\Models\AiSetting;

class AiSettingsService
{
    /**
     * @return array<string, bool>
     */
    public function defaults(): array
    {
        return array_fill_keys(AiCapabilityMap::SETTING_KEYS, false);
    }

    /**
     * @return array<string, bool>
     */
    public function get(): array
    {
        $row = AiSetting::query()->find(1);

        return $this->normalize($row);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, bool>
     */
    public function save(array $values): array
    {
        $settings = [];

        foreach (AiCapabilityMap::SETTING_KEYS as $key) {
            $settings[$key] = (bool) ($values[$key] ?? false);
        }

        $row = AiSetting::query()->find(1) ?? new AiSetting;
        $row->fill($settings);
        $row->id = 1;
        $row->save();

        return $this->normalize($row);
    }

    /**
     * Effective settings intersect owner switches with the actor's permissions.
     *
     * @param  array<string, bool>  $stored
     * @param  array<int, string>  $permissions
     * @return array<string, bool>
     */
    public function effective(array $stored, array $permissions, ?array $planFeatures = null): array
    {
        $effective = [
            'storefront' => (bool) ($stored['storefront'] ?? false),
            'merchant' => (bool) ($stored['merchant'] ?? false),
        ];

        foreach (AiCapabilityMap::TOPICS as $topic) {
            $effective[$topic] = (bool) ($stored[$topic] ?? false)
                && AiCapabilityMap::allows($permissions, $topic);
        }

        if ($planFeatures !== null) {
            $admin = $planFeatures['ai_admin'] ?? false;
            $puck = $planFeatures['ai_puck'] ?? false;
            $effective['storefront'] = $effective['storefront'] && ($planFeatures['ai_storefront'] ?? false);
            $effective['merchant'] = $effective['merchant'] && ($admin || $puck);

            foreach (AiCapabilityMap::TOPICS as $topic) {
                $effective[$topic] = $effective[$topic] && (str_starts_with($topic, 'layout_') ? $puck : $admin);
            }
        }

        // Promotion ideas read the promotions (discounts) source, so the
        // promotions switch must also be enabled before that source is touched.
        if ($effective['promotion_ideas'] ?? false) {
            $effective['promotion_ideas'] = (bool) ($effective['promotions'] ?? false);
        }

        return $effective;
    }

    /**
     * @param  array<string, bool>  $effective
     * @return array<int, string>
     */
    public function capabilities(array $effective): array
    {
        if (! ($effective['merchant'] ?? false)) {
            return [];
        }

        return array_values(array_filter(
            AiCapabilityMap::TOPICS,
            static fn (string $topic): bool => (bool) ($effective[$topic] ?? false),
        ));
    }

    /**
     * @return array<string, bool>
     */
    private function normalize(?AiSetting $row): array
    {
        $settings = [];

        foreach (AiCapabilityMap::SETTING_KEYS as $key) {
            $settings[$key] = $row !== null ? (bool) $row->{$key} : false;
        }

        return $settings;
    }
}
