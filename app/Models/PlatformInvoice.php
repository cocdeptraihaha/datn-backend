<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlatformInvoice extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'plan_id',
        'subscription_id',
        'source_subscription_id',
        'idempotency_key',
        'kind',
        'invoice_number',
        'amount',
        'subtotal',
        'discount_amount',
        'refunded_amount',
        'currency',
        'coupon_code',
        'environment',
        'status',
        'payment_method',
        'transaction_id',
        'paid_at',
        'expires_at',
        'billing_start',
        'billing_end',
        'renewed_at',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
        'renewed_at' => 'datetime',
        'billing_start' => 'date',
        'billing_end' => 'date',
    ];

    /**
     * The stored state is retained for historical and late-payment reconciliation.
     * Expiry is an effective read-time state, not a renewal or cancellation.
     */
    public function effectiveStatus(?CarbonInterface $at = null): string
    {
        if ($this->status === 'pending'
            && $this->expires_at !== null
            && $this->expires_at->lessThanOrEqualTo($at ?? now())) {
            return 'expired';
        }

        return $this->status;
    }

    /**
     * @param  Builder<PlatformInvoice>  $query
     * @return Builder<PlatformInvoice>
     */
    public function scopeWhereEffectiveStatus(Builder $query, string $status, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();

        if ($status === 'expired') {
            return $query->where(fn (Builder $expired) => $expired
                ->where('status', 'expired')
                ->orWhere(fn (Builder $pending) => $pending->where('status', 'pending')
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', $at)));
        }

        if ($status === 'pending') {
            return $query->where('status', 'pending')
                ->where(fn (Builder $notExpired) => $notExpired->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $at));
        }

        return $query->where('status', $status);
    }

    public function getConnectionName()
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return HasMany<SaasTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(SaasTransaction::class, 'platform_invoice_id');
    }
}
