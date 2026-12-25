<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AfterSaleRequest extends Model
{
    public const TYPE_EXCHANGE = 'exchange';

    public const TYPE_RETURN_REFUND = 'return_refund';

    public const TYPE_REFUND_ONLY = 'refund_only';

    public const TYPES = [self::TYPE_EXCHANGE, self::TYPE_RETURN_REFUND, self::TYPE_REFUND_ONLY];

    public const REFUND_TYPES = [self::TYPE_RETURN_REFUND, self::TYPE_REFUND_ONLY];

    public const REASON_CODES = [
        self::TYPE_EXCHANGE => ['size_mismatch', 'wrong_item', 'defective', 'other'],
        self::TYPE_RETURN_REFUND => ['defective', 'wrong_item', 'not_as_described', 'other'],
        self::TYPE_REFUND_ONLY => ['missing_item', 'defective', 'not_as_described', 'other'],
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_WAITING_CUSTOMER_SHIP = 'waiting_customer_ship';

    public const STATUS_SHIPPING_BACK = 'shipping_back';

    public const STATUS_WAITING_INSPECTION = 'waiting_inspection';

    public const STATUS_WAITING_REFUND = 'waiting_refund';

    public const STATUS_TRANSFERRING = 'transferring';

    public const STATUS_WAITING_REPLACEMENT_SHIP = 'waiting_replacement_ship';

    public const STATUS_REPLACEMENT_SHIPPING = 'replacement_shipping';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_WAITING_CUSTOMER_SHIP,
        self::STATUS_SHIPPING_BACK,
        self::STATUS_WAITING_INSPECTION,
        self::STATUS_WAITING_REFUND,
        self::STATUS_TRANSFERRING,
        self::STATUS_WAITING_REPLACEMENT_SHIP,
        self::STATUS_REPLACEMENT_SHIPPING,
        self::STATUS_COMPLETED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    public const CONSUMING_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_WAITING_CUSTOMER_SHIP,
        self::STATUS_SHIPPING_BACK,
        self::STATUS_WAITING_INSPECTION,
        self::STATUS_WAITING_REFUND,
        self::STATUS_TRANSFERRING,
        self::STATUS_WAITING_REPLACEMENT_SHIP,
        self::STATUS_REPLACEMENT_SHIPPING,
        self::STATUS_COMPLETED,
    ];

    public const CUSTOMER_CANCELLABLE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_WAITING_CUSTOMER_SHIP,
    ];

    public const BANK_EDITABLE_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_WAITING_CUSTOMER_SHIP,
        self::STATUS_SHIPPING_BACK,
        self::STATUS_WAITING_INSPECTION,
        self::STATUS_WAITING_REFUND,
    ];

    public const STATUS_GROUPS = [
        'pending' => [self::STATUS_PENDING],
        'waiting_receive' => [
            self::STATUS_WAITING_CUSTOMER_SHIP,
            self::STATUS_SHIPPING_BACK,
            self::STATUS_WAITING_INSPECTION,
        ],
        'processing' => [
            self::STATUS_WAITING_REFUND,
            self::STATUS_TRANSFERRING,
            self::STATUS_WAITING_REPLACEMENT_SHIP,
            self::STATUS_REPLACEMENT_SHIPPING,
        ],
        'completed' => [self::STATUS_COMPLETED],
        'closed' => [self::STATUS_REJECTED, self::STATUS_CANCELLED],
    ];

    protected $fillable = [
        'request_number',
        'order_id',
        'customer_id',
        'type',
        'status',
        'reason_code',
        'reason_note',
        'amount_mode',
        'requested_amount_dong',
        'approved_amount_dong',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'shipping_address',
        'return_address',
        'return_carrier',
        'return_tracking_number',
        'replacement_carrier',
        'replacement_tracking_number',
        'hold_key',
        'inspection_note',
        'inspected_by',
        'inspected_at',
        'decided_by',
        'decided_at',
        'decision_note',
        'rejection_reason',
        'completed_at',
        'cancelled_at',
        'refund_id',
        'reconciliation_required',
        'reconciliation_note',
        'conversion_status',
        'conversion_proposed_amount_dong',
        'conversion_note',
        'conversion_proposed_by',
        'conversion_proposed_at',
        'conversion_responded_at',
        'idempotency_key',
        'payload_hash',
    ];

    protected $hidden = [
        'bank_account_number',
        'bank_account_holder',
        'payload_hash',
    ];

    protected $casts = [
        'bank_account_number' => 'encrypted',
        'bank_account_holder' => 'encrypted',
        'shipping_address' => 'array',
        'return_address' => 'array',
        'requested_amount_dong' => 'integer',
        'approved_amount_dong' => 'integer',
        'conversion_proposed_amount_dong' => 'integer',
        'reconciliation_required' => 'boolean',
        'inspected_at' => 'datetime',
        'decided_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'conversion_proposed_at' => 'datetime',
        'conversion_responded_at' => 'datetime',
        'refund_id' => 'integer',
    ];

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<AfterSaleRequestItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(AfterSaleRequestItem::class);
    }

    /**
     * @return HasMany<AfterSaleEvidence, $this>
     */
    public function evidence(): HasMany
    {
        return $this->hasMany(AfterSaleEvidence::class);
    }

    /**
     * @return HasMany<AfterSaleRequestEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AfterSaleRequestEvent::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<OrderRefund, $this>
     */
    public function refund(): BelongsTo
    {
        return $this->belongsTo(OrderRefund::class, 'refund_id');
    }

    /**
     * @return HasOne<AfterSaleExchangeOrder, $this>
     */
    public function exchangeOrder(): HasOne
    {
        return $this->hasOne(AfterSaleExchangeOrder::class);
    }

    public function isRefundType(): bool
    {
        return in_array($this->type, self::REFUND_TYPES, true);
    }

    public function consumesQuantity(): bool
    {
        return in_array($this->status, self::CONSUMING_STATUSES, true);
    }
}
