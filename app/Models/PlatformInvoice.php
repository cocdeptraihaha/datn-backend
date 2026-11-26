<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PlatformInvoice extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'plan_id',
        'invoice_number',
        'amount',
        'status',
        'payment_method',
        'transaction_id',
        'paid_at',
        'billing_start',
        'billing_end',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'billing_start' => 'date',
        'billing_end' => 'date',
    ];

    public function getConnectionName()
    {
        return config('tenancy.database.central_connection', config('database.default'));
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan()
    {
        return $this->belongsTo(Plan::class);
    }
}
