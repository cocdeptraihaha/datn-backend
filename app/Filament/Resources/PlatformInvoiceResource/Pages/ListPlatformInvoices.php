<?php

namespace App\Filament\Resources\PlatformInvoiceResource\Pages;

use App\Filament\Resources\PlatformInvoiceResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPlatformInvoices extends ListRecords
{
    protected static string $resource = PlatformInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
