<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use Illuminate\Http\Request;

class InvoiceController extends Controller
{
    public function index()
    {
        return response()->json(Invoice::paginate(15));
    }

    public function show(Invoice $invoice)
    {
        return response()->json($invoice);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'order_id' => 'required|integer',
            'invoice_number' => 'required|string|unique:invoices',
            'total_amount' => 'required|numeric',
            'vat_amount' => 'nullable|numeric',
            'status' => 'nullable|string',
        ]);

        $invoice = Invoice::create($validated);
        return response()->json($invoice, 201);
    }
}
