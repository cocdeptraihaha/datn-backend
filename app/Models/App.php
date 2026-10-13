<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class App extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'client_id',
        'client_secret',
        'scopes',
        'redirect_uri',
        'is_active',
    ];

    public function installations()
    {
        return $this->hasMany(AppInstallation::class);
    }
}
