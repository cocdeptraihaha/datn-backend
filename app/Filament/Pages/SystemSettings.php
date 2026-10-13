<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;

class SystemSettings extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'System Management';

    protected static ?string $title = 'System Settings';

    protected static string $view = 'filament.pages.system-settings';
}
