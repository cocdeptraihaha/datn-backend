<?php

namespace App\Http\Controllers\Api\Merchant;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\Orders\PaymentReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class PaymentReportController extends Controller
{
    public function __construct(private readonly PaymentReportService $reports) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $this->validateFilters($request);

        return ApiResponse::item($this->reports->report($filters));
    }

    public function export(Request $request): Response
    {
        $filters = $this->validateFilters($request);
        $report = $this->reports->report($filters);

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, [
            'category',
            'source',
            'occurred_at',
            'order_number',
            'payment_method',
            'financial_status',
            'amount_dong',
            'reference',
        ], ',', '"', '');

        foreach ($report['rows'] as $row) {
            $cells = array_map(
                fn (string $cell): string => $this->csvSafe($cell),
                $this->reports->csvCells($row),
            );
            fputcsv($handle, $cells, ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        $filename = 'payment-report-'.now()->format('Ymd-His').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFilters(Request $request): array
    {
        $rules = [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'method' => ['nullable', 'string', Rule::in(['cod', 'banking', 'vnpay'])],
            'status' => ['nullable', 'string', Rule::in(['pending', 'paid', 'partially_refunded', 'refunded'])],
        ];

        if ($request->filled('from')) {
            $rules['to'][] = 'after_or_equal:from';
        }

        return $request->validate($rules);
    }

    private function csvSafe(?string $value): string
    {
        $value = (string) ($value ?? '');

        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
