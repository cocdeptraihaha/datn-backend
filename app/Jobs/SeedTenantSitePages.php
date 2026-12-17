<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Platform\TemplateService;
use Database\Seeders\TenantSitePageSeeder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SeedTenantSitePages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public Tenant $tenant) {}

    public function handle(): void
    {
        $this->tenant->run(function (): void {
            // Mẫu mặc định đang xuất bản (nếu có) thay cho bộ trang seed tạm.
            if (app(TemplateService::class)->seedDefaultForTenant($this->tenant)) {
                return;
            }

            app(TenantSitePageSeeder::class)->run();
        });
    }
}
