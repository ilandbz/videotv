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

    /**
     * Contenedores heredados que los navegadores web no pueden reproducir de forma nativa
     * y deben transcodificarse siempre a HLS (H.264 8-bit + AAC).
     *
     * @var list<string>
     */
    protected const LEGACY_CONTAINERS = [
        'avi',
        'wmv',
        'asf',
        'flv',
        'mpg',
        'mpeg',
        'vob',
        'divx',
        '3gp',
        '3g2',
        'ogm',
        'rm',
        'rmvb',
        'm2ts',
        'ts',
    ];

    /**
     * Códecs de video antiguos o incompatibles con decodificación directa HTML5.
     *
     * @var list<string>
     */
    protected const LEGACY_VIDEO_CODECS = [
        'mpeg4',
        'msmpeg4v3',
        'msmpeg4v2',
        'msmpeg4v1',
        'mpeg2video',
        'mpeg1video',
        'wmv1',
        'wmv2',
        'wmv3',
        'vc1',
        'vp6f',
        'vp6',
        'flv1',
        'h263',
        'mjpeg',
        'theora',
        'rv40',
        'divx',
        'xvid',
    ];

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

        // Si el ítem es una Serie, resolver automáticamente el episodio reproducible (evita pantalla negra)
        $playableItemId = $itemId;
        $episodes = [];
        $activeEpisode = null;

        if ($media->type === 'Series') {
            $episodes = $this->fetchSeriesEpisodes($itemId);

            if ($episodes !== []) {
                $requestedEpisodeId = $request->query('episode_id');
                $matchedEpisode = is_string($requestedEpisodeId)
                    ? collect($episodes)->firstWhere('jellyfin_item_id', $requestedEpisodeId)
                    : null;

                $activeEpisode = $matchedEpisode ?? $episodes[0];
                $playableItemId = $activeEpisode['jellyfin_item_id'];
            }
        }

        $supportsHevc = $request->boolean('supports_hevc', false);
        $requestedAudioIndex = $request->query('audio_stream_index');
        $audioStreamIndex = is_numeric($requestedAudioIndex) ? (int) $requestedAudioIndex : null;
        $maxStreamingBitrate = (int) config('jellyfin.max_streaming_bitrate', 80000000);

        // Obtener PlaybackInfo dinámico de Jellyfin
        $playbackInfo = null;
        try {
            $playbackInfo = $this->jellyfin->getPlaybackInfo($playableItemId, null, [], [
                'max_bitrate' => $maxStreamingBitrate,
                'supports_hevc' => $supportsHevc,
                'audio_stream_index' => $audioStreamIndex,
            ]);
        } catch (\Throwable $e) {
            Log::warning("[StreamController] No se pudo obtener PlaybackInfo en vivo de Jellyfin para {$playableItemId}: {$e->getMessage()}");
        }

        $audioTracks = [];
        $subtitleTracks = [];
        $playSessionId = $playbackInfo['PlaySessionId'] ?? uniqid('play_');

        // Extraer pistas de la respuesta de Jellyfin o de los metadatos cacheados
        $mediaSources = $playbackInfo['MediaSources'] ?? ($media->metadata['MediaSources'] ?? []);
        $primarySource = ! empty($mediaSources) ? $mediaSources[0] : null;
        $mediaSourceId = $primarySource['Id'] ?? $playableItemId;

        $videoStream = null;
        $primaryAudioStream = null;
        $jellyfinBaseUrl = rtrim((string) (config('jellyfin.public_url') ?: config('jellyfin.url')), '/');
        $jellyfinApiKey = (string) config('jellyfin.api_key');

        if ($primarySource && ! empty($primarySource['MediaStreams'])) {
            foreach ($primarySource['MediaStreams'] as $stream) {
                $type = $stream['Type'] ?? null;
                if ($type === 'Video' && $videoStream === null) {
                    $videoStream = $stream;
                } elseif ($type === 'Audio') {
                    if ($primaryAudioStream === null || ($stream['IsDefault'] ?? false)) {
                        $primaryAudioStream = $stream;
                    }
                    $audioTracks[] = [
                        'index' => $stream['Index'] ?? count($audioTracks) + 1,
                        'display_title' => $stream['DisplayTitle'] ?? ($stream['Language'] ?? 'Audio'),
                        'language' => $stream['Language'] ?? 'es',
                        'codec' => $stream['Codec'] ?? 'aac',
                        'channels' => $stream['Channels'] ?? 2,
                        'is_default' => $stream['IsDefault'] ?? (count($audioTracks) === 0),
                    ];
                } elseif ($type === 'Subtitle') {
                    $subIndex = $stream['Index'] ?? count($subtitleTracks) + 10;
                    $subCodec = strtolower((string) ($stream['Codec'] ?? 'vtt'));
                    $deliveryUrl = null;

                    if (isset($stream['DeliveryUrl']) && is_string($stream['DeliveryUrl']) && $stream['DeliveryUrl'] !== '') {
                        $deliveryUrl = str_starts_with($stream['DeliveryUrl'], 'http')
                            ? $stream['DeliveryUrl']
                            : $jellyfinBaseUrl.$stream['DeliveryUrl'];
                    } elseif (in_array($subCodec, ['srt', 'subrip', 'vtt', 'webvtt', 'ass', 'ssa', 'smi', 'mov_text'], true)) {
                        $deliveryUrl = "{$jellyfinBaseUrl}/Videos/{$playableItemId}/{$mediaSourceId}/Subtitles/{$subIndex}/0/Stream.vtt";
                    }

                    if ($deliveryUrl !== null && $jellyfinApiKey !== '' && ! str_contains($deliveryUrl, 'api_key=')) {
                        $sep = str_contains($deliveryUrl, '?') ? '&' : '?';
                        $deliveryUrl .= $sep.'api_key='.urlencode($jellyfinApiKey);
                    }

                    $subtitleTracks[] = [
                        'index' => $subIndex,
                        'display_title' => $stream['DisplayTitle'] ?? ($stream['Language'] ?? 'Subtítulo'),
                        'language' => $stream['Language'] ?? 'es',
                        'codec' => $subCodec,
                        'is_default' => $stream['IsDefault'] ?? false,
                        'is_forced' => $stream['IsForced'] ?? false,
                        'delivery_url' => $deliveryUrl,
                    ];
                }
            }
        }

        // Analizar contenedor, resolución y compatibilidad del códec (4K / HD / AVI y formatos antiguos)
        $videoInfo = $this->analyzeVideoSource($primarySource, $videoStream, $primaryAudioStream, $media);
        $canDirectPlay = $this->canBrowserDirectPlay($videoInfo, $primarySource, $supportsHevc, $audioStreamIndex);

        $hlsBaseParams = [
            'PlaySessionId' => $playSessionId,
            'MediaSourceId' => $mediaSourceId,
        ];

        if ($audioStreamIndex !== null) {
            $hlsBaseParams['AudioStreamIndex'] = $audioStreamIndex;
        }

        $targetHlsBitrate = $this->calculateTargetHlsBitrate($videoInfo);

        // URL universal de compatibilidad HLS (siempre transcodifica limpio a H.264 8-bit + AAC + DeInterlace)
        $compatBitrate = min($targetHlsBitrate, (int) config('jellyfin.compat_hls_bitrate', 12000000));
        $compatHlsUrl = $this->jellyfin->getCompatibleTranscodeUrl($playableItemId, array_merge($hlsBaseParams, [
            'VideoBitrate' => $compatBitrate,
        ]));

        // URL de transcodificación progresiva MP4 (respaldo sin HLS.js ni CORS XHR cuando master.m3u8 falla)
        $progressiveTranscodeUrl = $this->jellyfin->getProgressiveTranscodeUrl($playableItemId, array_merge($hlsBaseParams, [
            'VideoBitrate' => $compatBitrate,
        ]));

        // Construir URL del manifiesto maestro HLS (evitando stream-copy en formatos antiguos/AVI)
        if ($videoInfo['is_legacy_format']) {
            $hlsManifestUrl = $compatHlsUrl;
        } elseif (! empty($primarySource['TranscodingUrl'])) {
            $transcodingPath = $primarySource['TranscodingUrl'];
            $hlsManifestUrl = str_starts_with($transcodingPath, 'http')
                ? $transcodingPath
                : $jellyfinBaseUrl.$transcodingPath;
            if (! str_contains($hlsManifestUrl, 'api_key=')) {
                $separator = str_contains($hlsManifestUrl, '?') ? '&' : '?';
                $hlsManifestUrl .= $separator.'api_key='.urlencode($jellyfinApiKey);
            }
        } else {
            $hlsManifestUrl = $this->jellyfin->getMasterPlaylistUrl($playableItemId, array_merge($hlsBaseParams, [
                'VideoBitrate' => $targetHlsBitrate,
                'VideoCodec' => $supportsHevc && $videoInfo['is_4k'] ? 'hevc,h264' : 'h264',
            ]));
        }

        // URL directa de Jellyfin (Direct Play sin transcodificación para máxima nitidez 4K/HD)
        $directStreamUrl = $this->jellyfin->getDirectStreamUrl($playableItemId, $mediaSourceId);

        $recommendedMode = $videoInfo['is_legacy_format']
            ? 'compat_hls'
            : ($canDirectPlay ? 'direct' : 'hls');

        $qualityPresets = $this->buildQualityPresets(
            $playableItemId,
            $hlsBaseParams,
            $videoInfo,
            $canDirectPlay,
            $directStreamUrl,
            $compatHlsUrl,
            $progressiveTranscodeUrl
        );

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
        $this->jellyfin->reportPlaybackStart($playableItemId, $playSessionId);

        return response()->json([
            'status' => 'success',
            'data' => [
                'media' => $media,
                'playable_item_id' => $playableItemId,
                'active_episode' => $activeEpisode,
                'episodes' => $episodes,
                'in_my_list' => $inMyList,
                'stream' => [
                    'recommended_mode' => $recommendedMode,
                    'can_direct_play' => $canDirectPlay,
                    'hls_manifest_url' => $hlsManifestUrl,
                    'compat_hls_url' => $compatHlsUrl,
                    'progressive_transcode_url' => $progressiveTranscodeUrl,
                    'direct_stream_url' => $directStreamUrl,
                    'fallback_hls_url' => $fallbackHlsUrl,
                    'play_session_id' => $playSessionId,
                    'container' => $videoInfo['container'],
                    'video_info' => $videoInfo,
                    'quality_presets' => $qualityPresets,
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
     * Devuelve el listado de episodios disponibles de una Serie sin iniciar sesión de reproducción.
     *
     * GET /api/stream/{itemId}/episodes
     */
    public function episodes(Request $request, string $itemId): JsonResponse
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

        $episodes = $media->type === 'Series'
            ? $this->fetchSeriesEpisodes($itemId)
            : [];

        return response()->json([
            'status' => 'success',
            'data' => [
                'series_id' => $itemId,
                'episodes' => $episodes,
            ],
        ]);
    }

    /**
     * Consulta y ordena los episodios de una serie desde Jellyfin.
     *
     * @return list<array{
     *     jellyfin_item_id: string,
     *     title: string,
     *     season: int,
     *     episode: int,
     *     overview: ?string,
     *     runtime_ticks: mixed,
     *     thumbnail_url: string
     * }>
     */
    protected function fetchSeriesEpisodes(string $seriesId): array
    {
        $episodesResponse = $this->jellyfin->getSeriesEpisodes($seriesId);
        $rawEpisodes = is_array($episodesResponse['Items'] ?? null) ? $episodesResponse['Items'] : [];
        $episodes = [];

        foreach ($rawEpisodes as $ep) {
            $epId = $ep['Id'] ?? null;
            if (! is_string($epId) || $epId === '') {
                continue;
            }

            $episodes[] = [
                'jellyfin_item_id' => $epId,
                'title' => (string) ($ep['Name'] ?? 'Episodio'),
                'season' => isset($ep['ParentIndexNumber']) && is_numeric($ep['ParentIndexNumber'])
                    ? (int) $ep['ParentIndexNumber']
                    : 1,
                'episode' => isset($ep['IndexNumber']) && is_numeric($ep['IndexNumber'])
                    ? (int) $ep['IndexNumber']
                    : (count($episodes) + 1),
                'overview' => is_string($ep['Overview'] ?? null) ? $ep['Overview'] : null,
                'runtime_ticks' => $ep['RunTimeTicks'] ?? null,
                'thumbnail_url' => $this->jellyfin->getPrimaryImageUrl($epId, ['quality' => 85, 'maxWidth' => 480]),
            ];
        }

        usort($episodes, static function (array $a, array $b): int {
            $seasonCmp = $a['season'] <=> $b['season'];
            if ($seasonCmp !== 0) {
                return $seasonCmp;
            }

            return $a['episode'] <=> $b['episode'];
        });

        return $episodes;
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

    /**
     * Inspecciona el contenedor, códecs de video/audio, resolución y si corresponde a un formato antiguo/heredado.
     *
     * @param  array<string, mixed>|null  $primarySource
     * @param  array<string, mixed>|null  $videoStream
     * @param  array<string, mixed>|null  $audioStream
     * @return array{
     *     container: string,
     *     file_extension: string,
     *     video_codec: string,
     *     audio_codec: string,
     *     width: ?int,
     *     height: ?int,
     *     bit_depth: int,
     *     is_interlaced: bool,
     *     video_range: string,
     *     is_hdr: bool,
     *     is_4k: bool,
     *     resolution_label: string,
     *     bitrate: int,
     *     bitrate_mbps: ?float,
     *     is_legacy_format: bool
     * }
     */
    protected function analyzeVideoSource(
        ?array $primarySource,
        ?array $videoStream,
        ?array $audioStream,
        MediaCatalog $media
    ): array {
        $rawPath = (string) ($primarySource['Path'] ?? ($media->metadata['Path'] ?? ''));
        $fileExtension = strtolower((string) pathinfo($rawPath, PATHINFO_EXTENSION));
        $rawContainer = strtolower((string) ($primarySource['Container'] ?? ''));
        $containerTokens = array_values(array_filter(array_map('trim', explode(',', $rawContainer))));

        if ($fileExtension !== '') {
            $container = $fileExtension;
        } elseif (in_array('avi', $containerTokens, true)) {
            $container = 'avi';
        } elseif (in_array('mp4', $containerTokens, true)) {
            $container = 'mp4';
        } elseif (in_array('m4v', $containerTokens, true)) {
            $container = 'm4v';
        } elseif (in_array('matroska', $containerTokens, true) || in_array('mkv', $containerTokens, true)) {
            $container = 'mkv';
        } elseif (in_array('webm', $containerTokens, true)) {
            $container = 'webm';
        } elseif ($containerTokens !== []) {
            $container = $containerTokens[0];
        } else {
            $container = 'mkv';
        }

        $videoCodec = strtolower((string) ($videoStream['Codec'] ?? ''));
        $audioCodec = strtolower((string) ($audioStream['Codec'] ?? ''));
        $width = isset($videoStream['Width']) && is_numeric($videoStream['Width']) ? (int) $videoStream['Width'] : null;
        $height = isset($videoStream['Height']) && is_numeric($videoStream['Height']) ? (int) $videoStream['Height'] : null;
        $bitDepth = isset($videoStream['BitDepth']) && is_numeric($videoStream['BitDepth']) ? (int) $videoStream['BitDepth'] : 8;
        $isInterlaced = (bool) ($videoStream['IsInterlaced'] ?? false);
        $videoRange = (string) ($videoStream['VideoRange'] ?? 'SDR');
        $isHdr = str_contains(strtoupper($videoRange), 'HDR') || str_contains(strtoupper($videoRange), 'DOVI');
        $bitrate = (int) ($primarySource['Bitrate'] ?? ($videoStream['BitRate'] ?? 0));

        $is4k = ($width !== null && $width >= 3000) || ($height !== null && $height >= 1800);
        $resolutionLabel = match (true) {
            $is4k => '4K UHD',
            ($width !== null && $width >= 2400) || ($height !== null && $height >= 1350) => '1440p QHD',
            ($width !== null && $width >= 1800) || ($height !== null && $height >= 1000) => '1080p Full HD',
            ($width !== null && $width >= 1200) || ($height !== null && $height >= 680) => '720p HD',
            $height !== null && $height > 0 => "{$height}p SD",
            default => 'Auto',
        };

        $isLegacyContainer = in_array($container, self::LEGACY_CONTAINERS, true);
        $isLegacyCodec = $videoCodec !== '' && in_array($videoCodec, self::LEGACY_VIDEO_CODECS, true);
        $isHighBitDepthH264 = in_array($videoCodec, ['h264', 'avc'], true) && $bitDepth > 8;

        $isLegacyFormat = $isLegacyContainer || $isLegacyCodec || $isInterlaced || $isHighBitDepthH264;

        return [
            'container' => $container,
            'file_extension' => $fileExtension,
            'video_codec' => $videoCodec,
            'audio_codec' => $audioCodec,
            'width' => $width,
            'height' => $height,
            'bit_depth' => $bitDepth,
            'is_interlaced' => $isInterlaced,
            'video_range' => $videoRange,
            'is_hdr' => $isHdr,
            'is_4k' => $is4k,
            'resolution_label' => $resolutionLabel,
            'bitrate' => $bitrate,
            'bitrate_mbps' => $bitrate > 0 ? round($bitrate / 1000000, 1) : null,
            'is_legacy_format' => $isLegacyFormat,
        ];
    }

    /**
     * Determina si el archivo es seguro para reproducirse en Direct Play HTML5 (máxima nitidez 4K/HD sin recodificar).
     *
     * @param  array<string, mixed>  $videoInfo
     * @param  array<string, mixed>|null  $primarySource
     */
    protected function canBrowserDirectPlay(
        array $videoInfo,
        ?array $primarySource,
        bool $supportsHevc,
        ?int $audioStreamIndex
    ): bool {
        if ($videoInfo['is_legacy_format']) {
            return false;
        }

        if ($audioStreamIndex !== null) {
            return false;
        }

        if ($primarySource !== null) {
            if (($primarySource['SupportsDirectPlay'] ?? null) === false) {
                return false;
            }
            if (! empty($primarySource['TranscodingUrl'])) {
                return false;
            }
        }

        $container = $videoInfo['container'];
        $videoCodec = $videoInfo['video_codec'];
        $audioCodec = $videoInfo['audio_codec'];

        if (in_array($container, ['mp4', 'm4v'], true)) {
            $allowedVideo = $supportsHevc
                ? ['', 'h264', 'avc', 'hevc', 'h265', 'vp9', 'av1']
                : ['', 'h264', 'avc', 'vp9', 'av1'];
            $allowedAudio = ['', 'aac', 'mp3', 'opus', 'flac'];

            return in_array($videoCodec, $allowedVideo, true)
                && in_array($audioCodec, $allowedAudio, true);
        }

        if ($container === 'webm') {
            return in_array($videoCodec, ['', 'vp8', 'vp9', 'av1'], true)
                && in_array($audioCodec, ['', 'opus', 'vorbis'], true);
        }

        return false;
    }

    /**
     * Calcula el bitrate óptimo para streaming HLS sin degradar videos 4K ni HD.
     *
     * @param  array<string, mixed>  $videoInfo
     */
    protected function calculateTargetHlsBitrate(array $videoInfo): int
    {
        $maxStreamingBitrate = (int) config('jellyfin.max_streaming_bitrate', 80000000);
        $sourceBitrate = (int) ($videoInfo['bitrate'] ?? 0);

        if ($videoInfo['is_4k']) {
            $preferred = max($sourceBitrate, 35000000);

            return min($preferred, $maxStreamingBitrate, 60000000);
        }

        if (($videoInfo['height'] ?? 0) >= 1000) {
            return min(max($sourceBitrate, 16000000), 25000000);
        }

        return (int) config('jellyfin.default_hls_bitrate', 20000000);
    }

    /**
     * Genera los perfiles de calidad seleccionables en el reproductor web.
     *
     * @param  array<string, mixed>  $hlsBaseParams
     * @param  array<string, mixed>  $videoInfo
     * @return list<array{id: string, label: string, badge: string, mode: string, url: string}>
     */
    protected function buildQualityPresets(
        string $playableItemId,
        array $hlsBaseParams,
        array $videoInfo,
        bool $canDirectPlay,
        string $directStreamUrl,
        string $compatHlsUrl,
        string $progressiveTranscodeUrl
    ): array {
        $presets = [];

        if ($canDirectPlay) {
            $resLabel = $videoInfo['resolution_label'] !== 'Auto' ? $videoInfo['resolution_label'] : 'Original';
            $presets[] = [
                'id' => 'original',
                'label' => "Original · {$resLabel} (Direct Play)",
                'badge' => $videoInfo['is_4k'] ? '4K DIRECT' : 'DIRECT PLAY',
                'mode' => 'direct',
                'url' => $directStreamUrl,
            ];
        }

        if ($videoInfo['is_4k'] || $videoInfo['height'] === null) {
            $presets[] = [
                'id' => '2160p',
                'label' => '4K Ultra HD (35 Mbps · HLS)',
                'badge' => '4K HLS',
                'mode' => 'hls',
                'url' => $this->jellyfin->getMasterPlaylistUrl($playableItemId, array_merge($hlsBaseParams, [
                    'MaxWidth' => 3840,
                    'VideoBitrate' => 35000000,
                    'AllowVideoStreamCopy' => $videoInfo['is_legacy_format'] ? 'false' : 'true',
                    'AllowAudioStreamCopy' => $videoInfo['is_legacy_format'] ? 'false' : 'true',
                ])),
            ];
        }

        $presets[] = [
            'id' => '1080p',
            'label' => 'Full HD 1080p (16 Mbps)',
            'badge' => '1080p',
            'mode' => 'hls',
            'url' => $this->jellyfin->getMasterPlaylistUrl($playableItemId, array_merge($hlsBaseParams, [
                'MaxWidth' => 1920,
                'VideoBitrate' => 16000000,
                'AllowVideoStreamCopy' => 'false',
                'AllowAudioStreamCopy' => 'false',
                'DeInterlace' => 'true',
            ])),
        ];

        $presets[] = [
            'id' => '720p',
            'label' => 'HD 720p (6 Mbps)',
            'badge' => '720p',
            'mode' => 'hls',
            'url' => $this->jellyfin->getMasterPlaylistUrl($playableItemId, array_merge($hlsBaseParams, [
                'MaxWidth' => 1280,
                'VideoBitrate' => 6000000,
                'AllowVideoStreamCopy' => 'false',
                'AllowAudioStreamCopy' => 'false',
                'DeInterlace' => 'true',
            ])),
        ];

        $presets[] = [
            'id' => 'compat',
            'label' => 'Compatibilidad Universal (HLS H.264)',
            'badge' => 'COMPAT H.264',
            'mode' => 'compat_hls',
            'url' => $compatHlsUrl,
        ];

        $presets[] = [
            'id' => 'progressive',
            'label' => 'MP4 Transcodificado (Sin HLS · Máxima compatibilidad)',
            'badge' => 'MP4 COMPAT',
            'mode' => 'progressive',
            'url' => $progressiveTranscodeUrl,
        ];

        return $presets;
    }
}
