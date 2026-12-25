<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class PuckTemplate extends Model
{
    use SoftDeletes, UsesCentralConnection;

    protected $fillable = [
        'name',
        'slug',
        'industry',
        'description',
        'data',
        'status',
        'is_default',
        'version',
        'required_plan_id',
        'created_by',
        'published_at',
    ];

    protected $casts = [
        'data' => 'array',
        'is_default' => 'boolean',
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    /**
     * @return HasMany<PuckTemplateVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PuckTemplateVersion::class, 'template_id');
    }
}
