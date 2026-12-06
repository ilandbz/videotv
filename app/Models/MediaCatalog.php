<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MediaCatalog extends Model
{
    use HasFactory;

    protected $table = 'media_catalog';

    protected $primaryKey = 'jellyfin_item_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'jellyfin_item_id',
        'title',
        'overview',
        'year',
        'rating',
        'genres',
        'type',
        'is_adult',
        'metadata',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'genres' => 'array',
            'is_adult' => 'boolean',
            'metadata' => 'array',
            'synced_at' => 'datetime',
            'year' => 'integer',
        ];
    }

    /**
     * Historial de visualizaciones vinculadas a este contenido.
     */
    public function watchHistory(): HasMany
    {
        return $this->hasMany(WatchHistory::class, 'jellyfin_item_id', 'jellyfin_item_id');
    }

    /**
     * Entradas en listas de favoritos que contienen este medio.
     */
    public function myList(): HasMany
    {
        return $this->hasMany(MyList::class, 'jellyfin_item_id', 'jellyfin_item_id');
    }

    /**
     * Perfiles que tienen este contenido en su lista de favoritos.
     */
    public function profilesFavorited(): BelongsToMany
    {
        return $this->belongsToMany(
            Profile::class,
            'my_list',
            'jellyfin_item_id',
            'profile_id',
            'jellyfin_item_id',
            'id'
        )->withTimestamps()->withPivot('added_at');
    }
}
