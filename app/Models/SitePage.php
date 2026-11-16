<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SitePage extends Model
{
    protected $fillable = [
        'slug',
        'title',
        'published_title',
        'page_type',
        'draft_data',
        'published_data',
        'draft_version',
        'published_version',
        'published_at',
    ];

    protected $casts = [
        'draft_data' => 'array',
        'published_data' => 'array',
        'draft_version' => 'integer',
        'published_version' => 'integer',
        'published_at' => 'datetime',
    ];
}
