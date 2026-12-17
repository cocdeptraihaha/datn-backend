<?php

use App\Http\Controllers\PlatformInvoiceController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/platform-invoices/{invoice}/pdf', [PlatformInvoiceController::class, 'downloadPdf'])
    ->name('platform-invoices.pdf')
    ->middleware(['host.scope:platform', 'auth', 'platform.permission:billing.view']);
