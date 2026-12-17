<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class TenantDailyMetric extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'tenant_id',
        'metric_date',
        'orders_count',
        'gmv',
        'sandbox_paid_orders',
        'sandbox_paid_amount',
        'source_status',
        'error',
        'aggregated_at',
    ];

    protected $casts = [
        'metric_date' => 'date',
        'orders_count' => 'integer',
        'gmv' => 'decimal:2',
        'sandbox_paid_orders' => 'integer',
        'sandbox_paid_amount' => 'decimal:2',
        'aggregated_at' => 'datetime',
    ];
}
