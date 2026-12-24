<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Services\Reporting\MerchantReportService;
use App\Services\Reporting\ReportDateRange;
use App\Services\Tenant\DashboardCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DashboardController extends Controller
{
    public function __construct(private readonly MerchantReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = tenant('id');
        $filters = $this->validateFilters($request);

        $cacheKey = DashboardCache::key($filters);

        $data = Cache::remember(
            $cacheKey,
            3600,
            fn () => $this->reports->dashboard($filters['from'], $filters['to'], $filters['group_by']),
        );

        return response()->json(array_merge(['tenant' => $tenantId], $data));
    }

    /**
     * @return array{from: string, to: string, group_by: string}
     */
    private function validateFilters(Request $request): array
    {
        $rules = [
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d'],
            'group_by' => ['nullable', 'string', Rule::in(MerchantReportService::GROUP_BY)],
        ];

        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }

        $validated = $request->validate($rules);

        if (isset($validated['from'], $validated['to'])) {
            $from = $validated['from'];
            $to = $validated['to'];
        } else {
            $today = CarbonImmutable::now('Asia/Ho_Chi_Minh')->startOfDay();
            $from = $today->subDays(29)->format('Y-m-d');
            $to = $today->format('Y-m-d');
        }

        $groupBy = $validated['group_by'] ?? 'day';

        try {
            ReportDateRange::assertSupported($from, $to, $groupBy);
        } catch (\InvalidArgumentException $exception) {
            throw ValidationException::withMessages([
                'from' => [$exception->getMessage()],
                'to' => [$exception->getMessage()],
            ]);
        }

        return [
            'from' => $from,
            'to' => $to,
            'group_by' => $groupBy,
        ];
    }
}
