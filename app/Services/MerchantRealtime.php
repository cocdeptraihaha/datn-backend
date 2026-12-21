<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MerchantRealtime
{
    public static function send(string $topic, array $ids): void
    {
        if (config('broadcasting.default') !== 'reverb') {
            return;
        }

        $normalized = array_map(
            static fn (mixed $id): string => is_scalar($id) ? trim((string) $id) : '',
            $ids
        );

        $tenantIds = array_values(array_unique(array_filter(
            $normalized,
            static fn (string $id): bool => $id !== ''
        )));

        if ($tenantIds === []) {
            return;
        }

        foreach (array_chunk($tenantIds, 80) as $batch) {
            $channels = array_map(
                static fn (string $tenantId): string => sprintf('private-merchant.%s.%s', $tenantId, $topic),
                $batch
            );

            try {
                Broadcast::connection('reverb')->broadcast($channels, 'merchant.changed', []);
            } catch (Throwable) {
                Log::warning('Merchant realtime broadcast failed.');
            }
        }
    }
}
