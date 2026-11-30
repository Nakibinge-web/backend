<?php

namespace App\Models;

use App\Models\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Chat extends Model
{
    use HasFactory, BelongsToTenant;

    protected $table = 'chats';

    protected $fillable = [
        'tenant_id',
        'user_id',
        'role',
        'message',
        'provider',
        'provider_label',
        'model',
        'failover_used',
    ];

    protected $casts = [
        'failover_used' => 'boolean',
    ];

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
