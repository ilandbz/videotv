<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasUuids, Notifiable;

    /**
     * Permisos de catálogo por defecto para usuarios estándar.
     *
     * @var array{movies: bool, series: bool, adult: bool}
     */
    public const DEFAULT_CATALOG_PERMISSIONS = [
        'movies' => true,
        'series' => true,
        'adult' => false,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'subscription_status',
        'is_admin',
        'catalog_permissions',
        'settings',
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
            'catalog_permissions' => 'array',
            'settings' => 'array',
        ];
    }

    /**
     * Devuelve los privilegios efectivos de catálogo normalizados.
     * La categoría adultos (+18) permanece desactivada por defecto para todos
     * (incluidos administradores) hasta habilitarse explícitamente.
     *
     * @return array{movies: bool, series: bool, adult: bool}
     */
    public function effectiveCatalogPermissions(): array
    {
        $defaults = self::DEFAULT_CATALOG_PERMISSIONS;
        $configured = is_array($this->catalog_permissions) ? $this->catalog_permissions : [];

        return [
            'movies' => array_key_exists('movies', $configured) ? (bool) $configured['movies'] : $defaults['movies'],
            'series' => array_key_exists('series', $configured) ? (bool) $configured['series'] : $defaults['series'],
            'adult' => array_key_exists('adult', $configured) ? (bool) $configured['adult'] : $defaults['adult'],
        ];
    }

    /**
     * Verifica si el usuario tiene privilegio para acceder a un catálogo específico.
     */
    public function canAccessCatalog(string $catalog): bool
    {
        $permissions = $this->effectiveCatalogPermissions();

        return (bool) ($permissions[$catalog] ?? false);
    }

    /**
     * Determina si la cuenta del usuario se encuentra activa.
     */
    public function isAccountActive(): bool
    {
        return ($this->subscription_status ?? 'active') === 'active';
    }

    /**
     * Cuentas multi-perfil (hasta 5 perfiles estilo Netflix).
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }

    /**
     * Determina si la cuenta puede crear un nuevo perfil (máximo 5).
     */
    public function canCreateProfile(): bool
    {
        return $this->profiles()->count() < 5;
    }
}
