<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SitePageVersion extends Model
{
    protected $fillable = [
        'site_page_id',
        'version',
        'title',
        'data',
        'published_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'data' => 'array',
        'published_at' => 'datetime',
    ];
}
