<?php

namespace App\Models;

use App\Support\AdminAccess;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    public const ROLE_SUPER = 'super_admin';

    public const ROLE_OPERATOR = 'operator';

    public const ROLE_VIEWER = 'viewer';

    public const ROLES = [self::ROLE_SUPER => 'Super admin', self::ROLE_OPERATOR => 'Admin', self::ROLE_VIEWER => 'Admin (lihat saja)'];

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_admin',
        'role',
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
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
        ];
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER;
    }

    public function canManage(): bool
    {
        return in_array($this->role, [self::ROLE_SUPER, self::ROLE_OPERATOR], true);
    }

    /** Centang "Export CSV" di Akses akun (AdminAccess). */
    public function canExport(): bool
    {
        return $this->canManage() && AdminAccess::of($this)['export'];
    }

    /** Centang "Nomor WhatsApp lengkap" di Akses akun (AdminAccess). */
    public function canViewFullWhatsapp(): bool
    {
        return $this->canManage() && AdminAccess::of($this)['wa'];
    }
}
