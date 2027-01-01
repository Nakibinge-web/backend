<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Models\Traits\BelongsToTenant;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, BelongsToTenant;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id',
        'name',
        'username',
        'email',
        'password',
        'is_active',
        'created_by',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password'  => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (User $user): void {
            if (!empty($user->username)) {
                UsedUsername::claim($user->username, (int) $user->id);
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('username')) {
                UsedUsername::claim($user->username, (int) $user->id);
            }
        });

        static::deleted(function (User $user): void {
            UsedUsername::releaseOwner((int) $user->id);
        });
    }

    // Relationships
    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
    }

    public function hasRole(string $role): bool
    {
        // Load roles if not already loaded
        if (!$this->relationLoaded('roles')) {
            $this->load('roles');
        }
        
        return $this->roles->contains('name', $role);
    }

    /**
     * Check if the user has a specific permission, either directly via a
     * tenant-scoped permission record or via any of their roles.
     *
     * @param string $permission  e.g. 'purchases.edit'
     * @return bool
     */
    public function hasPermission(string $permission): bool
    {
        // Check permissions attached directly to any of the user's roles
        return $this->roles()
            ->whereHas('permissions', function ($q) use ($permission) {
                $q->where('name', $permission);
            })
            ->exists();
    }

    public function hasDeveloperPermission(string $permission): bool
    {
        return $this->roles()
            ->where('name', 'developer')
            ->whereHas('permissions', function ($q) use ($permission) {
                $q->where('name', $permission);
            })
            ->exists();
    }

    public function isDeveloper(): bool
    {
        return $this->hasDeveloperPermission('developer.portal.access');
    }

    /**
     * Developers have full access to application features regardless of tenant payment status or package limits.
     */
    public function canBypassSubscriptionLimits(): bool
    {
        return $this->hasRole('developer');
    }

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function chats()
    {
        return $this->hasMany(Chat::class);
    }

    public function feedbacks()
    {
        return $this->hasMany(Feedback::class);
    }
}
