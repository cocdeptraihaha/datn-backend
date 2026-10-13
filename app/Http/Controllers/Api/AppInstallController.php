<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\App;
use App\Models\AppInstallation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AppInstallController extends Controller
{
    /**
     * Install an app (Simple OAuth flow mock)
     */
    public function install(Request $request)
    {
        $request->validate([
            'client_id' => 'required|string|exists:apps,client_id',
            'client_secret' => 'required|string',
            'tenant_id' => 'required|exists:tenants,id',
        ]);

        $app = App::where('client_id', $request->client_id)->first();

        if ($app->client_secret !== $request->client_secret) {
            return response()->json(['message' => 'Invalid client credentials'], 401);
        }

        // Generate a simple token (in real OAuth this would be more complex)
        $token = Str::random(60);

        $installation = AppInstallation::updateOrCreate(
            ['tenant_id' => $request->tenant_id, 'app_id' => $app->id],
            ['access_token' => hash('sha256', $token)]
        );

        return response()->json([
            'message' => 'App installed successfully',
            'access_token' => $token,
            'app_id' => $app->id,
            'tenant_id' => $request->tenant_id,
        ]);
    }
}
