<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\SuperadminPanelProvider;
use App\Providers\TenancyServiceProvider;

return [
    AppServiceProvider::class,
    SuperadminPanelProvider::class,
    TenancyServiceProvider::class,
];
