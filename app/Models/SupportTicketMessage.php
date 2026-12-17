<?php

namespace App\Models;

use App\Models\Concerns\UsesCentralConnection;
use Illuminate\Database\Eloquent\Model;

class SupportTicketMessage extends Model
{
    use UsesCentralConnection;

    protected $fillable = [
        'ticket_id',
        'author_type',
        'author_id',
        'body',
        'is_internal',
    ];

    protected $casts = [
        'is_internal' => 'boolean',
    ];
}
