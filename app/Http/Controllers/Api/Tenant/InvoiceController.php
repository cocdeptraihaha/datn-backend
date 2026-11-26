<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreInvoiceRequest;
use App\Http\Resources\InvoiceResource;
use App\Http\Responses\ApiResponse;
use App\Models\Invoice;
use Illuminate\Http\JsonResponse;

class InvoiceController extends Controller
{
    public function index(): JsonResponse
    {
        return ApiResponse::paginated(
            Invoice::paginate(15)->through(fn (Invoice $invoice) => InvoiceResource::make($invoice)->resolve()),
        );
    }

    public function show(Invoice $invoice): JsonResponse
    {
        return ApiResponse::item(InvoiceResource::make($invoice));
    }

    public function store(StoreInvoiceRequest $request): JsonResponse
    {
        $invoice = Invoice::create($request->validated());

        // Bản gốc trả 201 với body là chính model và không có `message`.
        return ApiResponse::item(InvoiceResource::make($invoice), 201);
    }
}
