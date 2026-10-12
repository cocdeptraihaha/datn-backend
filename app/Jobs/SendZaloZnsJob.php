<?php

namespace App\Jobs;

use App\Models\NotificationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendZaloZnsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $notificationLogId;

    /**
     * Create a new job instance.
     */
    public function __construct($notificationLogId)
    {
        $this->notificationLogId = $notificationLogId;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $log = NotificationLog::find($this->notificationLogId);

        if (!$log) {
            return;
        }

        try {
            // Mô phỏng gửi Zalo ZNS API
            Log::info('Sending Zalo ZNS message to ' . $log->recipient);

            // Giả lập delay và thành công
            sleep(1);

            $log->update(['status' => 'sent']);
        } catch (\Exception $e) {
            Log::error('Zalo ZNS Failed: ' . $e->getMessage());
            $log->update(['status' => 'failed', 'payload' => array_merge($log->payload ?? [], ['error' => $e->getMessage()])]);
        }
    }
}
