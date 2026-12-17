<?php

namespace App\Console\Commands;

use App\Services\Platform\SupportService;
use Illuminate\Console\Command;

class PublishDueAnnouncements extends Command
{
    protected $signature = 'announcements:publish-due';

    protected $description = 'Phát các thông báo đã đến lịch; giao nhận idempotent theo từng shop';

    public function handle(SupportService $support): int
    {
        $result = $support->publishDueAnnouncements();

        $this->info("Đã phát {$result['published']} thông báo, thêm {$result['delivered']} lượt giao (lỗi: {$result['failed']}).");

        return self::SUCCESS;
    }
}
