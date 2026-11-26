<?php

namespace App\Jobs;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DispatchWebhookJob implements ShouldQueue
{
    use Queueable;

    public string $topic;

    public array $payload;

    /**
     * Create a new job instance.
     */
    public function __construct(string $topic, array $payload)
    {
        $this->topic = $topic;
        $this->payload = $payload;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $webhooks = Webhook::where('topic', $this->topic)->get();

        foreach ($webhooks as $webhook) {
            $idempotencyKey = (string) Str::uuid();
            $delivery = WebhookDelivery::create([
                'idempotency_key' => $idempotencyKey,
                'webhook_id' => $webhook->id,
                'status' => 'pending',
                'payload' => $this->payload,
            ]);

            try {
                $response = Http::timeout(5)
                    ->withHeaders([
                        'Idempotency-Key' => $idempotencyKey,
                    ])
                    ->post($webhook->target_url, $this->payload);

                $delivery->update([
                    'status' => $response->successful() ? 'success' : 'failed',
                    'response_code' => $response->status(),
                    'response_body' => $response->body(),
                ]);
            } catch (\Exception $e) {
                $delivery->update([
                    'status' => 'failed',
                    'response_body' => $e->getMessage(),
                ]);
            }
        }
    }
}
