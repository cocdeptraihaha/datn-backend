<?php

namespace App\Support;

use Illuminate\Support\Collection;

final class TenantDomains
{
    public const RESERVED_LABELS = ['www', 'api', 'platform', 'ipn-sandbox'];

    public static function normalize(?string $domain): string
    {
        return rtrim(strtolower(trim((string) $domain)), '.');
    }

    public static function currentRoot(): string
    {
        return self::normalize(config('tenancy.root_domain', 'localhost'));
    }

    /**
     * @return array<int, string>
     */
    public static function reservedFqdns(): array
    {
        $root = self::currentRoot();
        $candidates = [
            ...((array) config('tenancy.central_domains', [])),
            config('tenancy.root_domain'),
            config('tenancy.platform_domain'),
            config('tenancy.api_domain'),
            '127.0.0.1',
        ];

        if ($root !== '') {
            foreach (self::RESERVED_LABELS as $label) {
                $candidates[] = $label.'.'.$root;
            }
        }

        $reserved = [];
        foreach ($candidates as $candidate) {
            $normalized = self::normalize(is_string($candidate) ? $candidate : null);
            if ($normalized !== '') {
                $reserved[] = $normalized;
            }
        }

        return array_values(array_unique($reserved));
    }

    public static function isReserved(?string $domain): bool
    {
        $normalized = self::normalize($domain);

        return $normalized !== '' && in_array($normalized, self::reservedFqdns(), true);
    }

    public static function isCurrentRootSubdomain(?string $domain): bool
    {
        $normalized = self::normalize($domain);
        $root = self::currentRoot();

        if ($normalized === '' || $root === '' || self::isReserved($normalized)) {
            return false;
        }

        $suffix = '.'.$root;
        if (! str_ends_with($normalized, $suffix)) {
            return false;
        }

        $label = substr($normalized, 0, -strlen($suffix));

        return $label !== '' && ! str_contains($label, '.');
    }

    public static function pickPreferred(iterable $domains): ?string
    {
        $values = [];
        foreach ($domains as $domain) {
            $value = is_string($domain)
                ? $domain
                : (is_object($domain) ? ($domain->domain ?? null) : null);
            $normalized = self::normalize(is_string($value) ? $value : null);
            if ($normalized !== '') {
                $values[] = $normalized;
            }
        }

        if ($values === []) {
            return null;
        }

        foreach ($values as $value) {
            if (self::isCurrentRootSubdomain($value)) {
                return $value;
            }
        }

        return $values[0];
    }

    /**
     * @template T
     *
     * @param  Collection<int, T>  $domains
     * @return Collection<int, T>
     */
    public static function preferredFirst(Collection $domains): Collection
    {
        $preferred = self::pickPreferred($domains);

        if ($preferred === null) {
            return $domains->values();
        }

        [$matching, $rest] = $domains->partition(
            static fn ($domain): bool => self::normalize(
                is_object($domain) ? ($domain->domain ?? null) : null,
            ) === $preferred,
        );

        return $matching->concat($rest)->values();
    }
}
