<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckoutQuoteLine extends Model
{
    protected $fillable = [
        'quote_id', 'variant_id', 'product_name', 'sku', 'unit_price_decimal',
        'unit_price_dong', 'quantity', 'line_cents', 'line_total_dong',
        'rounding_adjustment_dong', 'legacy_fraction_present', 'options_snapshot',
    ];

    protected $casts = [
        'unit_price_dong' => 'integer',
        'quantity' => 'integer',
        'line_cents' => 'integer',
        'line_total_dong' => 'integer',
        'rounding_adjustment_dong' => 'integer',
        'legacy_fraction_present' => 'boolean',
        'options_snapshot' => 'array',
    ];

    /**
     * @return BelongsTo<CheckoutQuote, $this>
     */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(CheckoutQuote::class, 'quote_id');
    }
}
