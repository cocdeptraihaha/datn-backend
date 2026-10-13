<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PlatformInvoiceController;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/platform-invoices/{invoice}/pdf', [PlatformInvoiceController::class, 'downloadPdf'])
    ->name('platform-invoices.pdf')
    ->middleware(['auth']); // You can change middleware if necessary for Filament users
