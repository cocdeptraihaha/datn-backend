<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AfterSaleEvidence extends Model
{
    public const KIND_IMAGE = 'image';

    public const KIND_VIDEO = 'video';

    public const KIND_REFUND_RECEIPT = 'refund_receipt';

    public const UPLOADER_CUSTOMER = 'customer';

    public const UPLOADER_MERCHANT = 'merchant';

    protected $fillable = [
        'after_sale_request_id',
        'kind',
        'disk',
        'path',
        'mime_type',
        'size_bytes',
        'original_name',
        'uploaded_by_type',
        'uploaded_by_id',
        'customer_id',
    ];

    protected $hidden = ['disk', 'path'];

    protected $casts = [
        'size_bytes' => 'integer',
        'after_sale_request_id' => 'integer',
        'uploaded_by_id' => 'integer',
        'customer_id' => 'integer',
    ];

    /**
     * @return BelongsTo<AfterSaleRequest, $this>
     */
    public function request(): BelongsTo
    {
        return $this->belongsTo(AfterSaleRequest::class, 'after_sale_request_id');
    }
}
