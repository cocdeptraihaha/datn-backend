<?php

namespace App\Filament\Resources\PlatformInvoiceResource\Pages;

use App\Filament\Resources\PlatformInvoiceResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPlatformInvoice extends EditRecord
{
    protected static string $resource = PlatformInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
