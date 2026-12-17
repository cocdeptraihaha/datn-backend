<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\AppInstallRequest;
use App\Http\Responses\ApiResponse;
use App\Models\App;
use App\Models\AppInstallation;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class AppInstallController extends Controller
{
    /**
     * Install an app (Simple OAuth flow mock)
     */
    public function install(AppInstallRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $app = App::where('client_id', $validated['client_id'])->first();

        if ($app === null || ! hash_equals((string) $app->client_secret, (string) $validated['client_secret'])) {
            return response()->json(['message' => 'Invalid client credentials'], 401);
        }

        if (! (bool) $app->is_active) {
            return response()->json(['message' => 'App is inactive'], 403);
        }

        // Generate a simple token (in real OAuth this would be more complex)
        $token = Str::random(60);

        AppInstallation::updateOrCreate(
            ['tenant_id' => $validated['tenant_id'], 'app_id' => $app->id],
            ['access_token' => hash('sha256', $token)]
        );

        return ApiResponse::entity(
            ['app_id' => $app->id, 'tenant_id' => $validated['tenant_id']],
            'App installed successfully',
            ['access_token' => $token],
        );
    }
}
