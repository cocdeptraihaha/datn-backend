<?php

namespace App\Services\Checkout;

use App\Exceptions\CheckoutException;
use App\Models\CheckoutSubmission;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class CheckoutSubmissionService
{
    /**
     * Begin (or resume) a submission.
     *
     * @return array{submission: ?CheckoutSubmission, replay_order_id: ?int, conflict: bool, created: bool}
     */
    public function begin(string $scopeHash, string $requestHash, ?int $quoteId): array
    {
        $existing = CheckoutSubmission::query()->where('scope_hash', $scopeHash)->first();

        if ($existing !== null) {
            return [
                'submission' => $existing,
                'replay_order_id' => $existing->order_id !== null ? (int) $existing->order_id : null,
                'conflict' => ! hash_equals($existing->request_hash, $requestHash),
                'created' => false,
            ];
        }

        try {
            $submission = CheckoutSubmission::create([
                'scope_hash' => $scopeHash,
                'request_hash' => $requestHash,
                'quote_id' => $quoteId,
                'status' => 'processing',
            ]);
        } catch (UniqueConstraintViolationException) {
            $submission = CheckoutSubmission::query()->where('scope_hash', $scopeHash)->firstOrFail();

            return [
                'submission' => $submission,
                'replay_order_id' => $submission->order_id !== null ? (int) $submission->order_id : null,
                'conflict' => ! hash_equals($submission->request_hash, $requestHash),
                'created' => false,
            ];
        }

        return ['submission' => $submission, 'replay_order_id' => null, 'conflict' => false, 'created' => true];
    }

    public function complete(CheckoutSubmission $submission, int $orderId, ?int $quoteId): void
    {
        DB::transaction(function () use ($submission, $orderId, $quoteId) {
            $locked = CheckoutSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'order_id' => $orderId,
                'quote_id' => $quoteId ?? $locked->quote_id,
                'status' => 'completed',
            ]);
        });
    }

    /**
     * Drop a submission that produced no order (e.g. a stale quote). Only the
     * still-processing row is removed; a completed one is never released.
     */
    public function release(int $submissionId): void
    {
        CheckoutSubmission::query()
            ->whereKey($submissionId)
            ->where('status', 'processing')
            ->whereNull('order_id')
            ->delete();
    }

    /**
     * Hash of the buyer-intent fields that must stay identical across retries.
     * The quote is excluded on purpose (a stale quote may be re-confirmed under
     * the same key); the buyer, address and payment method are not.
     */
    public function requestHash(array $intent): string
    {
        $normalized = [
            'name' => $this->normalize($intent['customer_name'] ?? ''),
            'phone' => preg_replace('/\D+/', '', (string) ($intent['customer_phone'] ?? '')),
            'email' => $this->normalize($intent['customer_email'] ?? ''),
            'payment_method' => $this->normalize($intent['payment_method'] ?? ''),
            'notes' => $this->normalize($intent['notes'] ?? ''),
            'address' => $this->normalizeAddress($intent['shipping_address'] ?? []),
        ];

        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    public function scopeHash(string $tenantId, ?int $actorId, string $sessionId, ?string $idempotencyKey): string
    {
        if ($idempotencyKey === null || trim($idempotencyKey) === '') {
            throw new CheckoutException('missing_idempotency_key', 'Thiếu khóa chống lặp.');
        }

        return hash('sha256', implode('|', [
            $tenantId,
            $actorId ?? 'guest',
            hash('sha256', $sessionId),
            trim($idempotencyKey),
        ]));
    }

    private function normalizeAddress(mixed $address): array
    {
        if (! is_array($address)) {
            return [];
        }

        return [
            'address' => $this->normalize($address['address'] ?? ''),
            'city' => $this->normalize($address['city'] ?? ''),
            'district' => $this->normalize($address['district'] ?? ''),
            'ward' => $this->normalize($address['ward'] ?? ''),
            'province_code' => $address['province_code'] ?? null,
            'ward_code' => $address['ward_code'] ?? null,
        ];
    }

    private function normalize(mixed $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $value)));
    }
}
