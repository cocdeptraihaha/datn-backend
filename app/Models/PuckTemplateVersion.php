<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class PuckTemplateVersion extends Model
{
    use UsesCentralConnection;

    public $timestamps = false;

    protected $fillable = [
        'template_id',
        'version',
        'data',
        'note',
        'created_by',
        'created_at',
    ];

    protected $casts = [
        'data' => 'array',
        'version' => 'integer',
        'created_at' => 'datetime',
    ];
}
