<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Merchant;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;

final class RealtimeController
{
    public function __invoke(Request $request, string $topic): JsonResponse
    {
        abort_if(config('broadcasting.default') !== 'reverb', 503);

        $validated = $request->validate([
            'socket_id' => ['required', 'string', 'max:64', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string'],
        ]);

        $tenantId = tenant('id');

        abort_if($tenantId === null || $tenantId === '', 403);
        abort_unless(in_array($topic, ['orders', 'announcements'], true), 403);

        $expectedChannel = sprintf('private-merchant.%s.%s', (string) $tenantId, $topic);

        abort_if($validated['channel_name'] !== $expectedChannel, 403);

        $authorization = Broadcast::connection('reverb')
            ->getPusher()
            ->authorizeChannel($validated['channel_name'], $validated['socket_id']);

        $decoded = is_string($authorization)
            ? json_decode($authorization, true, flags: JSON_THROW_ON_ERROR)
            : $authorization;

        return response()
            ->json($decoded)
            ->header('Cache-Control', 'no-store');
    }
}
