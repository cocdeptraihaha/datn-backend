<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_number',
        'customer_id',
        'customer_name',
        'customer_phone',
        'customer_email',
        'status',
        'financial_status',
        'fulfillment_status',
        'payment_method',
        'subtotal',
        'discount_total',
        'shipping_total',
        'grand_total',
        'shipping_address',
        'notes',
        'confirmed_at',
        'completed_at',
        'cancelled_at',
        'delivered_at',
        'checkout_quote_id',
        'shipping_policy',
        'tax_profile',
        'discount_snapshot',
        'pricing_snapshot',
        'idempotency_key_hash',
        'cod_collected_at',
        'cod_collection_reference',
        'cod_collected_dong',
        'cod_remitted_at',
        'cod_remittance_reference',
        'cod_remitted_dong',
    ];

    protected $hidden = [
        'vnpay_transaction_id',
        'vnpay_response_code',
        'vnpay_paid_at',
    ];

    protected $casts = [
        'shipping_address' => 'array',
        'subtotal' => 'decimal:2',
        'discount_total' => 'decimal:2',
        'shipping_total' => 'decimal:2',
        'grand_total' => 'decimal:2',
        'shipping_policy' => 'array',
        'tax_profile' => 'array',
        'discount_snapshot' => 'array',
        'pricing_snapshot' => 'array',
        'confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cod_collected_at' => 'datetime',
        'cod_remitted_at' => 'datetime',
        'cod_collected_dong' => 'integer',
        'cod_remitted_dong' => 'integer',
    ];

    /**
     * The current merchant action queue: new orders still awaiting confirmation.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeAwaitingConfirmation(Builder $query): Builder
    {
        return $query->where('status', 'open');
    }

    /**
     * COD collected from the customer but not recorded as remitted to the shop.
     * Payment status alone is not evidence of collection.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePendingCodRemittance(Builder $query): Builder
    {
        return $query->where('payment_method', 'cod')
            ->whereNotNull('cod_collected_at')
            ->whereNull('cod_remitted_at');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return HasOne<BankHubPayment, $this>
     */
    public function bankHubPayment(): HasOne
    {
        return $this->hasOne(BankHubPayment::class);
    }

    /**
     * @return HasMany<OrderReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class);
    }

    /**
     * @return HasMany<OrderRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(OrderRefund::class);
    }

    /**
     * @return HasMany<PaymentEvent, $this>
     */
    public function paymentEvents(): HasMany
    {
        return $this->hasMany(PaymentEvent::class);
    }

    /**
     * @return HasMany<DiscountRedemption, $this>
     */
    public function redemptions(): HasMany
    {
        return $this->hasMany(DiscountRedemption::class);
    }

    public function grandTotalDong(): int
    {
        return Money::centsToDong(Money::toCents((string) $this->grand_total));
    }
}
