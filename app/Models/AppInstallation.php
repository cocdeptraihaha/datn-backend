<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppInstallation extends Model
{
    use HasFactory;

    protected $fillable = [
        'tenant_id',
        'app_id',
        'access_token',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function app()
    {
        return $this->belongsTo(App::class);
    }
}
