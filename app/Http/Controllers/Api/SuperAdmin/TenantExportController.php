<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Platform\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TenantExportController extends Controller
{
    private const MAX_ROWS = 5000;

    public function __construct(private readonly AuditLogger $audit) {}

    public function __invoke(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'status' => ['nullable', 'string', Rule::in(['active', 'suspended'])],
            'locked' => 'nullable|boolean',
            'plan_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'format' => 'nullable|string|in:csv',
        ]);

        $query = Tenant::assigned()->with(['domains', 'users', 'activeSubscription.plan']);

        if (($validated['search'] ?? null) !== null) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->whereLike('id', "%{$search}%")
                    ->orWhereHas('domains', fn ($dq) => $dq->whereLike('domain', "%{$search}%"))
                    ->orWhereHas('users', fn ($uq) => $uq->whereLike('email', "%{$search}%")->orWhereLike('name', "%{$search}%"));
            });
        }

        if (($validated['status'] ?? null) !== null) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['locked'])) {
            $query->where('status', 'suspended');
        }

        if (($validated['plan_id'] ?? null) !== null) {
            $planId = (int) $validated['plan_id'];
            $query->whereHas('subscriptions', fn ($sq) => $sq->whereIn('status', ['active', 'trialing'])->where('plan_id', $planId));
        }

        if (($validated['from'] ?? null) !== null) {
            $query->where('created_at', '>=', $validated['from']);
        }

        if (($validated['to'] ?? null) !== null) {
            $query->where('created_at', '<=', $validated['to'].' 23:59:59');
        }

        $total = (clone $query)->count();
        $rows = $query->latest('created_at')->limit(self::MAX_ROWS)->get();

        $lines = [];
        $lines[] = $this->csvLine(['id', 'store_name', 'status', 'domains', 'owners', 'plan', 'subscription_status', 'created_at']);

        foreach ($rows as $tenant) {
            $storeName = (string) ($tenant->store_name ?? $tenant->id);
            $domains = $tenant->domains->pluck('domain')->implode(', ');
            $owners = $tenant->users->where('pivot.role', 'owner')->pluck('email')->implode(', ');
            $plan = $tenant->activeSubscription?->plan?->name ?? '';
            $subscriptionStatus = $tenant->activeSubscription?->status ?? 'none';

            $lines[] = $this->csvLine([
                (string) $tenant->id,
                $storeName,
                (string) $tenant->status,
                $domains,
                $owners,
                $plan,
                $subscriptionStatus,
                $tenant->created_at?->toIso8601String() ?? '',
            ]);
        }

        $truncated = $total > self::MAX_ROWS;

        $this->audit->record($request->user(), 'tenant.exported', null, null, 'success', null, [
            'filters' => $validated,
            'rows' => count($lines) - 1,
            'total_matching' => $total,
            'truncated' => $truncated,
        ]);

        return response(implode('', $lines), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="tenants-'.now()->format('Ymd-His').'.csv"',
            'X-Export-Partial' => $truncated ? 'true' : 'false',
            'X-Export-Rows' => (string) (count($lines) - 1),
        ]);
    }

    /**
     * Neutralize spreadsheet formula injection for every user-controlled cell.
     *
     * @param  array<int, string>  $cells
     */
    private function csvLine(array $cells): string
    {
        $safe = array_map(function (string $cell): string {
            $cell = str_replace(["\r\n", "\r"], "\n", $cell);

            if (preg_match('/^[=+\-@\t\r]/', $cell)) {
                return "'".$cell;
            }

            return $cell;
        }, $cells);

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $safe);
        rewind($handle);
        $line = stream_get_contents($handle);
        fclose($handle);

        return $line;
    }
}
