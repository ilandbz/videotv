<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MediaCatalog;
use App\Models\Profile;
use App\Models\User;
use App\Models\WatchHistory;
use App\Services\JellyfinClientService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class StreamController extends Controller
{
    /**
     * Clasificaciones permitidas para perfiles infantiles (Kids).
     *
     * @var list<string>
     */
    protected const KIDS_ALLOWED_RATINGS = ['G', 'TV-Y', 'TV-Y7', 'TV-G', 'PG'];

    public function __construct(
        protected JellyfinClientService $jellyfin
    ) {}

    /**
     * Devuelve el catálogo agrupado para la pantalla Home de VideoTV.
     * Soporta filtrado según el perfil activo (adulto o infantil/kids).
     *
     * GET /api/stream/home
     */
    public function home(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user && ! $user->isAccountActive()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tu cuenta se encuentra suspendida. Contacta al administrador.',
            ], 403);
        }

        $profileId = $request->header('X-Profile-Id', $request->query('profile_id'));

        $profile = null;
        if ($profileId && $user) {
            $profile = $user->profiles()->where('id', $profileId)->first();
        } elseif ($user) {
            $profile = $user->profiles()->first();
        }

        $isKids = $profile ? (bool) $profile->is_kids : false;
        $permissions = $user ? $user->effectiveCatalogPermissions() : User::DEFAULT_CATALOG_PERMISSIONS;
        $canViewAdult = $permissions['adult'] && ! $isKids;

        // Query base para contenido estándar permitido según privilegios de cuenta y perfil
        $standardQuery = MediaCatalog::query()->where('is_adult', false);
        $this->applyStandardCatalogFilters($standardQuery, $permissions, $isKids);

        // Query base para contenido adulto (+18)
        $adultQuery = MediaCatalog::query()->where('is_adult', true);

        // IDs de elementos en "Mi Lista" para marcar en el frontend
        $myListIds = $profile
            ? $profile->myList()->pluck('jellyfin_item_id')->toArray()
            : [];

        // 1. Contenidos destacados para Hero Banner / Billboard (priorizando catálogo general)
        $featured = (clone $standardQuery)
            ->latest('synced_at')
            ->limit(5)
            ->get();

        if ($featured->isEmpty() && $canViewAdult) {
            $featured = (clone $adultQuery)
                ->latest('synced_at')
                ->limit(5)
                ->get();
        }

        // 2. "Seguir viendo" (Watch History pendiente del perfil, filtrado por permisos vigentes)
        $continueWatching = [];
        if ($profile) {
            $continueWatching = WatchHistory::with('media')
                ->where('profile_id', $profile->id)
                ->where('completed', false)
                ->where('percentage', '>', 0)
                ->orderByDesc('last_watched_at')
                ->limit(24)
                ->get()
                ->filter(fn ($history) => $history->media !== null && $this->canProfileAccessMedia($user, $profile, $history->media)[0])
                ->take(12)
                ->values()
                ->map(function ($history) {
                    return [
                        'progress_id' => $history->id,
                        'position_seconds' => $history->position_seconds,
                        'position_ticks' => $history->position_ticks,
                        'percentage' => $history->percentage,
                        'last_watched_at' => $history->last_watched_at,
                        'item' => $history->media,
                    ];
                });
        }

        // 3. "Mi Lista" (Favoritos del perfil, filtrados por permisos vigentes)
        $myList = [];
        if ($profile) {
            $myList = $profile->favoriteMedia()
                ->orderByDesc('my_list.added_at')
                ->limit(40)
                ->get()
                ->filter(fn (MediaCatalog $item) => $this->canProfileAccessMedia($user, $profile, $item)[0])
                ->take(20)
                ->values();
        }

        // 4. Películas recientes (si cuenta con privilegio 'movies')
        $movies = $permissions['movies']
            ? (clone $standardQuery)
                ->where('type', 'Movie')
                ->orderByDesc('year')
                ->limit(20)
                ->get()
            : collect();

        // 5. Series de TV (si cuenta con privilegio 'series')
        $series = $permissions['series']
            ? (clone $standardQuery)
                ->where('type', 'Series')
                ->orderByDesc('year')
                ->limit(20)
                ->get()
            : collect();

        // 6. Catálogo Adultos (+18) exclusivo si el usuario tiene privilegio y el perfil no es Kids
        $adultItems = $canViewAdult
            ? (clone $adultQuery)
                ->orderByDesc('synced_at')
                ->limit(20)
                ->get()
            : collect();

        // 7. Agrupado por géneros destacados (solo sobre catálogo estándar permitido)
        $genresList = ['Acción', 'Animación', 'Comedia', 'Drama', 'Ciencia Ficción'];
        $byGenre = [];
        foreach ($genresList as $genre) {
            $items = (clone $standardQuery)
                ->whereJsonContains('genres', $genre)
                ->limit(12)
                ->get();

            if ($items->isNotEmpty()) {
                $byGenre[] = [
                    'genre' => $genre,
                    'items' => $items,
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'profile' => $profile ? [
                'id' => $profile->id,
                'name' => $profile->name,
                'is_kids' => $profile->is_kids,
                'avatar_url' => $profile->avatar_url,
                'preferences' => $profile->preferences,
            ] : null,
            'catalog_permissions' => [
                'movies' => $permissions['movies'],
                'series' => $permissions['series'],
                'adult' => $canViewAdult,
            ],
            'my_list_ids' => $myListIds,
            'data' => [
                'featured' => $featured,
                'continue_watching' => $continueWatching,
                'my_list' => $myList,
                'movies' => $movies,
                'series' => $series,
                'adult' => $adultItems,
                'genres' => $byGenre,
            ],
        ]);
    }

    /**
     * Obtiene los detalles de un ítem, el manifiesto HLS master.m3u8,
     * pistas de audio/subtítulos y referencia al siguiente episodio o contenido.
     *
     * GET /api/stream/{itemId}
     */
    public function show(Request $request, string $itemId): JsonResponse
    {
        $user = $request->user();

        if ($user && ! $user->isAccountActive()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tu cuenta se encuentra suspendida. Contacta al administrador.',
            ], 403);
        }

        $profileId = $request->header('X-Profile-Id', $request->query('profile_id'));

        $profile = null;
        if ($profileId && $user) {
            $profile = $user->profiles()->where('id', $profileId)->first();
        } elseif ($user) {
            $profile = $user->profiles()->first();
        }

        $media = MediaCatalog::where('jellyfin_item_id', $itemId)->first();

        if (! $media) {
            return response()->json([
                'status' => 'error',
                'message' => 'Contenido no encontrado en el catálogo local.',
            ], 404);
        }

        [$allowed, $denyMessage] = $this->canProfileAccessMedia($user, $profile, $media);
        if (! $allowed) {
            return response()->json([
                'status' => 'error',
                'message' => $denyMessage ?? 'No tienes privilegios para acceder a este contenido.',
            ], 403);
        }

        // Obtener PlaybackInfo dinámico de Jellyfin
        $playbackInfo = null;
        try {
            $playbackInfo = $this->jellyfin->getPlaybackInfo($itemId);
        } catch (\Throwable $e) {
            Log::warning("[StreamController] No se pudo obtener PlaybackInfo en vivo de Jellyfin para {$itemId}: {$e->getMessage()}");
        }

        $audioTracks = [];
        $subtitleTracks = [];
        $playSessionId = $playbackInfo['PlaySessionId'] ?? uniqid('play_');

        // Extraer pistas de la respuesta de Jellyfin o de los metadatos cacheados
        $mediaSources = $playbackInfo['MediaSources'] ?? ($media->metadata['MediaSources'] ?? []);
        $primarySource = ! empty($mediaSources) ? $mediaSources[0] : null;

        if ($primarySource && ! empty($primarySource['MediaStreams'])) {
            foreach ($primarySource['MediaStreams'] as $stream) {
                $type = $stream['Type'] ?? null;
                if ($type === 'Audio') {
                    $audioTracks[] = [
                        'index' => $stream['Index'] ?? count($audioTracks) + 1,
                        'display_title' => $stream['DisplayTitle'] ?? ($stream['Language'] ?? 'Audio'),
                        'language' => $stream['Language'] ?? 'es',
                        'codec' => $stream['Codec'] ?? 'aac',
                        'channels' => $stream['Channels'] ?? 2,
                        'is_default' => $stream['IsDefault'] ?? (count($audioTracks) === 0),
                    ];
                } elseif ($type === 'Subtitle') {
                    $subtitleTracks[] = [
                        'index' => $stream['Index'] ?? count($subtitleTracks) + 10,
                        'display_title' => $stream['DisplayTitle'] ?? ($stream['Language'] ?? 'Subtítulo'),
                        'language' => $stream['Language'] ?? 'es',
                        'codec' => $stream['Codec'] ?? 'vtt',
                        'is_default' => $stream['IsDefault'] ?? false,
                        'is_forced' => $stream['IsForced'] ?? false,
                        'delivery_url' => isset($stream['DeliveryUrl'])
                            ? (str_starts_with($stream['DeliveryUrl'], 'http')
                                ? $stream['DeliveryUrl']
                                : config('jellyfin.url').$stream['DeliveryUrl'])
                            : null,
                    ];
                }
            }
        }

        // Construir URL del manifiesto maestro HLS (priorizando TranscodingUrl de Jellyfin si existe)
        $mediaSourceId = $primarySource['Id'] ?? $itemId;
        if (! empty($primarySource['TranscodingUrl'])) {
            $transcodingPath = $primarySource['TranscodingUrl'];
            $hlsManifestUrl = str_starts_with($transcodingPath, 'http')
                ? $transcodingPath
                : config('jellyfin.url').$transcodingPath;
            if (! str_contains($hlsManifestUrl, 'api_key=')) {
                $separator = str_contains($hlsManifestUrl, '?') ? '&' : '?';
                $hlsManifestUrl .= $separator.'api_key='.urlencode((string) config('jellyfin.api_key'));
            }
        } else {
            $hlsManifestUrl = $this->jellyfin->getMasterPlaylistUrl($itemId, [
                'PlaySessionId' => $playSessionId,
                'MediaSourceId' => $mediaSourceId,
            ]);
        }

        // URL directa de Jellyfin (Direct Play sin transcodificación para MP4/WebM)
        $directStreamUrl = $this->jellyfin->getDirectStreamUrl($itemId, $mediaSourceId);

        // Solo usar URL demo si el ítem es explícitamente un ítem semilla demo
        $fallbackHlsUrl = $media->metadata['DemoHlsUrl'] ?? null;

        // Obtener progreso previo para este perfil si existe
        $watchProgress = null;
        $inMyList = false;
        if ($profile) {
            $watchProgress = WatchHistory::where('profile_id', $profile->id)
                ->where('jellyfin_item_id', $itemId)
                ->first();

            $inMyList = $profile->myList()
                ->where('jellyfin_item_id', $itemId)
                ->exists();
        }

        // Determinar el siguiente episodio o contenido sugerido respetando los privilegios del usuario/perfil
        $nextEpisodeId = $media->metadata['NextEpisodeId'] ?? null;
        $nextItem = null;
        if ($nextEpisodeId) {
            $candidate = MediaCatalog::where('jellyfin_item_id', $nextEpisodeId)->first();
            if ($candidate && $candidate->is_adult === $media->is_adult && $this->canProfileAccessMedia($user, $profile, $candidate)[0]) {
                $nextItem = $candidate;
            }
        }
        if (! $nextItem) {
            $candidates = MediaCatalog::where('jellyfin_item_id', '!=', $itemId)
                ->where('is_adult', (bool) $media->is_adult)
                ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [$media->type])
                ->limit(15)
                ->get();

            $nextItem = $candidates->first(
                fn (MediaCatalog $candidate): bool => $this->canProfileAccessMedia($user, $profile, $candidate)[0]
            );
        }

        // Notificar a Jellyfin el inicio de la sesión
        $this->jellyfin->reportPlaybackStart($itemId, $playSessionId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'media' => $media,
                'in_my_list' => $inMyList,
                'stream' => [
                    'hls_manifest_url' => $hlsManifestUrl,
                    'direct_stream_url' => $directStreamUrl,
                    'fallback_hls_url' => $fallbackHlsUrl,
                    'play_session_id' => $playSessionId,
                    'container' => $primarySource['Container'] ?? 'mkv',
                    'audio_tracks' => $audioTracks,
                    'subtitle_tracks' => $subtitleTracks,
                ],
                'next_episode' => $nextItem ? [
                    'jellyfin_item_id' => $nextItem->jellyfin_item_id,
                    'title' => $nextItem->title,
                    'type' => $nextItem->type,
                    'overview' => $nextItem->overview,
                    'backdrop_url' => $nextItem->metadata['BackdropImageUrl'] ?? $this->jellyfin->getBackdropImageUrl($nextItem->jellyfin_item_id),
                ] : null,
                'progress' => $watchProgress ? [
                    'position_seconds' => $watchProgress->position_seconds,
                    'position_ticks' => $watchProgress->position_ticks,
                    'percentage' => $watchProgress->percentage,
                    'completed' => $watchProgress->completed,
                    'last_watched_at' => $watchProgress->last_watched_at,
                ] : null,
                'images' => [
                    'primary' => $media->metadata['PrimaryImageUrl'] ?? $this->jellyfin->getPrimaryImageUrl($itemId),
                    'backdrop' => $media->metadata['BackdropImageUrl'] ?? $this->jellyfin->getBackdropImageUrl($itemId),
                ],
            ],
        ]);
    }

    /**
     * Guarda el avance de reproducción en PostgreSQL (watch_history)
     * y lo reporta a Jellyfin vía API.
     *
     * POST /api/progress
     */
    public function updateProgress(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'profile_id' => ['required', 'uuid', 'exists:profiles,id'],
            'jellyfin_item_id' => ['required', 'string', 'size:32', 'exists:media_catalog,jellyfin_item_id'],
            'position_seconds' => ['required', 'numeric', 'min:0'],
            'position_ticks' => ['nullable', 'numeric', 'min:0'],
            'percentage' => ['required', 'numeric', 'min:0', 'max:100'],
            'completed' => ['nullable', 'boolean'],
            'is_paused' => ['nullable', 'boolean'],
            'play_session_id' => ['nullable', 'string'],
        ]);

        $user = $request->user();

        $profile = $user->profiles()->where('id', $validated['profile_id'])->first();
        if (! $profile) {
            return response()->json([
                'status' => 'error',
                'message' => 'El perfil indicado no pertenece a la cuenta autenticada.',
            ], 403);
        }

        $positionSeconds = (int) $validated['position_seconds'];
        $positionTicks = isset($validated['position_ticks'])
            ? (int) $validated['position_ticks']
            : ($positionSeconds * 10000000);

        $percentage = (float) $validated['percentage'];
        $completed = $validated['completed'] ?? ($percentage >= 90.0);
        $isPaused = $validated['is_paused'] ?? false;
        $playSessionId = $validated['play_session_id'] ?? null;

        // 1. Guardar o actualizar en PostgreSQL (watch_history)
        $history = WatchHistory::updateOrCreate(
            [
                'profile_id' => $profile->id,
                'jellyfin_item_id' => $validated['jellyfin_item_id'],
            ],
            [
                'position_seconds' => $positionSeconds,
                'position_ticks' => $positionTicks,
                'percentage' => round($percentage, 2),
                'completed' => $completed,
                'last_watched_at' => now(),
            ]
        );

        // 2. Reportar el avance a Jellyfin Server
        if ($completed) {
            $jellyfinReported = $this->jellyfin->reportPlaybackStopped(
                $validated['jellyfin_item_id'],
                $positionTicks,
                $playSessionId
            );
        } else {
            $jellyfinReported = $this->jellyfin->reportPlaybackProgress(
                $validated['jellyfin_item_id'],
                $positionTicks,
                $isPaused,
                $playSessionId
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Progreso actualizado correctamente.',
            'data' => [
                'history_id' => $history->id,
                'profile_id' => $history->profile_id,
                'jellyfin_item_id' => $history->jellyfin_item_id,
                'position_seconds' => $history->position_seconds,
                'position_ticks' => $history->position_ticks,
                'percentage' => $history->percentage,
                'completed' => $history->completed,
                'last_watched_at' => $history->last_watched_at,
                'jellyfin_sync' => $jellyfinReported,
            ],
        ]);
    }

    /**
     * Aplica filtros de privilegios de catálogo y control parental infantil al query estándar (no adulto).
     *
     * @param  Builder<MediaCatalog>  $query
     * @param  array{movies: bool, series: bool, adult: bool}  $permissions
     */
    protected function applyStandardCatalogFilters(Builder $query, array $permissions, bool $isKids): void
    {
        $allowedTypes = [];
        if ($permissions['movies']) {
            $allowedTypes[] = 'Movie';
        }
        if ($permissions['series']) {
            $allowedTypes[] = 'Series';
        }

        if ($allowedTypes === []) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereIn('type', $allowedTypes);

        if ($isKids) {
            $query->where(function ($q) {
                $q->whereIn('rating', self::KIDS_ALLOWED_RATINGS)
                    ->orWhereNull('rating');
            });
        }
    }

    /**
     * Evalúa si el usuario y el perfil activo tienen permiso para acceder a un ítem del catálogo.
     *
     * @return array{0: bool, 1: ?string}
     */
    protected function canProfileAccessMedia(?User $user, ?Profile $profile, MediaCatalog $media): array
    {
        $permissions = $user ? $user->effectiveCatalogPermissions() : User::DEFAULT_CATALOG_PERMISSIONS;
        $isKids = $profile ? (bool) $profile->is_kids : false;

        if ($media->is_adult) {
            if ($isKids) {
                return [false, 'El contenido para adultos (+18) está bloqueado en perfiles infantiles.'];
            }

            if (! $permissions['adult']) {
                return [false, 'Tu cuenta no cuenta con privilegios para acceder al catálogo de adultos (+18).'];
            }

            return [true, null];
        }

        if ($media->type === 'Movie' && ! $permissions['movies']) {
            return [false, 'Tu cuenta no tiene privilegios para acceder al catálogo de películas.'];
        }

        if ($media->type === 'Series' && ! $permissions['series']) {
            return [false, 'Tu cuenta no tiene privilegios para acceder al catálogo de series.'];
        }

        if ($isKids && $media->rating !== null && ! in_array($media->rating, self::KIDS_ALLOWED_RATINGS, true)) {
            return [false, 'Contenido bloqueado por el filtro de control parental infantil.'];
        }

        return [true, null];
    }
}
