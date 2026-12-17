<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Services\Platform\DomainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantDomainController extends Controller
{
    public function __construct(private readonly DomainService $domains) {}

    public function index(): JsonResponse
    {
        return ApiResponse::collection($this->domains->listAll());
    }

    public function forTenant(string $id): JsonResponse
    {
        $tenant = Tenant::findOrFail($id);

        return ApiResponse::collection($this->domains->listForTenant($tenant));
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'domain' => 'required|string|max:253',
        ]);

        $tenant = Tenant::assigned()->findOrFail($id);
        $record = $this->domains->addCustomDomain($tenant, $validated['domain'], $request->user());

        return ApiResponse::entity($this->domains->row($record), 'Custom domain added and pending DNS verification.', [], 201);
    }

    public function verify(Request $request, TenantDomain $domain): JsonResponse
    {
        $result = $this->domains->verify($domain, $request->user());

        return ApiResponse::entity(
            $result['record'],
            $result['verified'] ? 'Domain verified and routed.' : 'DNS verification still pending.',
            [],
            $result['verified'] ? 200 : 409,
        );
    }

    public function checkSsl(Request $request, TenantDomain $domain): JsonResponse
    {
        $record = $this->domains->checkSsl($domain, $request->user());

        return ApiResponse::entity($this->domains->row($record), 'SSL check completed.');
    }

    public function destroy(Request $request, TenantDomain $domain): JsonResponse
    {
        $this->domains->delete($domain, $request->user());

        return response()->json(['message' => 'Domain removed.']);
    }
}
