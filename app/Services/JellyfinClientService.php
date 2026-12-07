<?php

namespace App\Services;

use App\Exceptions\JellyfinApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class JellyfinClientService
{
    protected string $baseUrl;

    protected string $publicBaseUrl;

    protected ?string $apiKey;

    protected ?string $userId;

    protected string $clientName;

    protected string $deviceName;

    protected string $deviceId;

    protected string $version;

    protected int $timeout;

    protected int $retries;

    protected int $retrySleep;

    protected int $maxStreamingBitrate;

    protected int $defaultHlsBitrate;

    protected int $compatHlsBitrate;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('jellyfin.url', 'http://localhost:8096'), '/');
        $this->publicBaseUrl = rtrim((string) (config('jellyfin.public_url') ?: $this->baseUrl), '/');
        $this->apiKey = config('jellyfin.api_key');
        $this->userId = config('jellyfin.user_id');
        $this->clientName = config('jellyfin.client_name', 'VideoTV');
        $this->deviceName = config('jellyfin.device_name', 'Web');
        $this->deviceId = config('jellyfin.device_id', 'videotv-web-client-01');
        $this->version = config('jellyfin.version', '1.0.0');
        $this->timeout = config('jellyfin.timeout', 15);
        $this->retries = config('jellyfin.retries', 3);
        $this->retrySleep = config('jellyfin.retry_sleep', 200);
        $this->maxStreamingBitrate = (int) config('jellyfin.max_streaming_bitrate', 80000000);
        $this->defaultHlsBitrate = (int) config('jellyfin.default_hls_bitrate', 20000000);
        $this->compatHlsBitrate = (int) config('jellyfin.compat_hls_bitrate', 12000000);
    }

    /**
     * Construye el encabezado de autorización estándar de Jellyfin:
     * MediaBrowser Client="...", Device="...", DeviceId="...", Version="...", Token="..."
     */
    public function buildAuthorizationHeader(?string $token = null): string
    {
        $effectiveToken = $token ?: $this->apiKey;

        $parts = [
            'Client="'.addslashes($this->clientName).'"',
            'Device="'.addslashes($this->deviceName).'"',
            'DeviceId="'.addslashes($this->deviceId).'"',
            'Version="'.addslashes($this->version).'"',
        ];

        if (! empty($effectiveToken)) {
            $parts[] = 'Token="'.addslashes($effectiveToken).'"';
        }

        return 'MediaBrowser '.implode(', ', $parts);
    }

    /**
     * Inicializa un cliente HTTP configurado con reintentos, timeout y headers.
     */
    protected function client(?string $token = null): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->timeout($this->timeout)
            ->retry($this->retries, $this->retrySleep, function ($exception) {
                return $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && $exception->response?->status() >= 500);
            }, throw: false)
            ->withHeaders([
                'Authorization' => $this->buildAuthorizationHeader($token),
                'Accept' => 'application/json',
            ]);
    }

    /**
     * Procesa la respuesta HTTP y maneja errores estandarizados.
     */
    protected function handleResponse(Response $response, string $action): array
    {
        if ($response->successful()) {
            return $response->json() ?? [];
        }

        $status = $response->status();
        $body = $response->json() ?? ['raw' => $response->body()];

        Log::error("[Jellyfin API] Error en {$action}: HTTP {$status}", [
            'response' => $body,
            'url' => $response->effectiveUri()?->__toString(),
        ]);

        throw new JellyfinApiException(
            "Fallo en {$action} en Jellyfin API (HTTP {$status})",
            $status,
            $body
        );
    }

    /**
     * Inicia sesión con usuario y contraseña de Jellyfin.
     * POST /Users/AuthenticateByName
     */
    public function authenticate(string $username, string $password): array
    {
        try {
            $response = $this->client()->post('/Users/AuthenticateByName', [
                'Username' => $username,
                'Pw' => $password,
            ]);

            return $this->handleResponse($response, 'AuthenticateByName');
        } catch (\Throwable $e) {
            Log::error("[Jellyfin API] Excepción al autenticar usuario '{$username}': {$e->getMessage()}");
            throw $e;
        }
    }

    /**
     * Obtiene las bibliotecas multimedia (carpetas virtuales / vistas).
     * GET /Library/VirtualFolders o GET /Users/{userId}/Views
     */
    public function getLibraries(?string $userId = null): array
    {
        $targetUserId = $userId ?: $this->userId;

        try {
            if ($targetUserId) {
                $response = $this->client()->get("/Users/{$targetUserId}/Views");
            } else {
                $response = $this->client()->get('/Library/VirtualFolders');
            }

            return $this->handleResponse($response, 'getLibraries');
        } catch (\Throwable $e) {
            Log::error("[Jellyfin API] Excepción al listar bibliotecas: {$e->getMessage()}");
            throw $e;
        }
    }

    /**
     * Obtiene el listado de películas o series.
     * GET /Users/{userId}/Items o GET /Items
     */
    public function getItems(array $params = [], ?string $userId = null): array
    {
        $targetUserId = $userId ?: $this->userId;

        $defaultParams = [
            'Recursive' => 'true',
            'IncludeItemTypes' => 'Movie,Series',
            'Fields' => 'Overview,Genres,Studios,MediaSources,Path,DateCreated,Taglines,PrimaryImageAspectRatio',
            'SortBy' => 'SortName',
            'SortOrder' => 'Ascending',
        ];

        $queryParams = array_map(
            static fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
            array_merge($defaultParams, $params)
        );

        try {
            $endpoint = $targetUserId ? "/Users/{$targetUserId}/Items" : '/Items';
            $response = $this->client()->get($endpoint, $queryParams);

            return $this->handleResponse($response, 'getItems');
        } catch (\Throwable $e) {
            Log::error("[Jellyfin API] Excepción al obtener ítems: {$e->getMessage()}");
            throw $e;
        }
    }

    /**
     * Obtiene los metadatos detallados de un ítem por su ID de 32 caracteres.
     * GET /Users/{userId}/Items/{itemId} o GET /Items/{itemId}
     */
    public function getItem(string $itemId, ?string $userId = null): array
    {
        $targetUserId = $userId ?: $this->userId;

        try {
            $endpoint = $targetUserId ? "/Users/{$targetUserId}/Items/{$itemId}" : "/Items/{$itemId}";
            $response = $this->client()->get($endpoint);

            return $this->handleResponse($response, "getItem({$itemId})");
        } catch (\Throwable $e) {
            Log::error("[Jellyfin API] Excepción al obtener ítem {$itemId}: {$e->getMessage()}");
            throw $e;
        }
    }

    /**
     * Construye la URL para obtener carátulas o imágenes.
     * GET /Items/{itemId}/Images/{imageType}
     */
    public function getImageUrl(string $itemId, string $imageType = 'Primary', array $params = []): string
    {
        $url = "{$this->publicBaseUrl}/Items/{$itemId}/Images/{$imageType}";

        if (! empty($params)) {
            $url .= '?'.http_build_query($params);
        }

        return $url;
    }

    /**
     * URL de carátula principal (Primary poster).
     */
    public function getPrimaryImageUrl(string $itemId, array $params = ['quality' => 90, 'maxWidth' => 600]): string
    {
        return $this->getImageUrl($itemId, 'Primary', $params);
    }

    /**
     * URL de fondo (Backdrop wallpaper).
     */
    public function getBackdropImageUrl(string $itemId, array $params = ['quality' => 85, 'maxWidth' => 1920]): string
    {
        return $this->getImageUrl($itemId, 'Backdrop', $params);
    }

    /**
     * Obtiene los episodios reproducibles de una serie desde Jellyfin.
     * GET /Shows/{seriesId}/Episodes
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function getSeriesEpisodes(string $seriesId, ?string $userId = null, array $params = []): array
    {
        $targetUserId = $userId ?: $this->userId;

        $defaultParams = [
            'Fields' => 'Overview,MediaSources,Path',
            'IsMissing' => 'false',
        ];

        if ($targetUserId) {
            $defaultParams['UserId'] = $targetUserId;
        }

        $queryParams = array_map(
            static fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value,
            array_merge($defaultParams, $params)
        );

        try {
            $response = $this->client()->get("/Shows/{$seriesId}/Episodes", $queryParams);

            return $this->handleResponse($response, "getSeriesEpisodes({$seriesId})");
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] Excepción al obtener episodios de la serie {$seriesId}: {$e->getMessage()}");

            return ['Items' => []];
        }
    }

    /**
     * Construye un DeviceProfile web realista para Jellyfin que preserva 4K/HD
     * mediante Direct Play solo en contenedores/códecs soportados por el navegador
     * y fuerza transcodificación H.264 + AAC para AVI, MKV y códecs antiguos.
     *
     * @return array<string, mixed>
     */
    public function buildWebDeviceProfile(?int $maxBitrate = null, bool $supportsHevc = false): array
    {
        $bitrate = $maxBitrate ?? $this->maxStreamingBitrate;
        $mp4VideoCodecs = $supportsHevc ? 'h264,hevc,vp9,av1' : 'h264,vp9,av1';
        $hlsVideoCodecs = $supportsHevc ? 'h264,hevc' : 'h264';

        return [
            'MaxStreamingBitrate' => $bitrate,
            'MaxStaticBitrate' => $bitrate,
            'DirectPlayProfiles' => [
                [
                    'Container' => 'mp4,m4v',
                    'Type' => 'Video',
                    'VideoCodec' => $mp4VideoCodecs,
                    'AudioCodec' => 'aac,mp3,opus,flac',
                ],
                [
                    'Container' => 'webm',
                    'Type' => 'Video',
                    'VideoCodec' => 'vp8,vp9,av1',
                    'AudioCodec' => 'opus,vorbis',
                ],
            ],
            'TranscodingProfiles' => [
                [
                    'Container' => 'ts',
                    'Type' => 'Video',
                    'VideoCodec' => $hlsVideoCodecs,
                    'AudioCodec' => 'aac',
                    'Protocol' => 'hls',
                    'Context' => 'Streaming',
                    'MaxAudioChannels' => '2',
                    'MinSegments' => '1',
                    'BreakOnNonKeyFrames' => true,
                    'CopyTimestamps' => true,
                    'EnableSubtitlesInManifest' => false,
                ],
            ],
            'CodecProfiles' => [
                [
                    'Type' => 'Video',
                    'Codec' => 'h264',
                    'Conditions' => [
                        [
                            'Condition' => 'NotEquals',
                            'Property' => 'IsAnamorphic',
                            'Value' => 'true',
                            'IsRequired' => false,
                        ],
                        [
                            'Condition' => 'EqualsAny',
                            'Property' => 'VideoProfile',
                            'Value' => 'high|main|baseline|constrained baseline',
                            'IsRequired' => false,
                        ],
                        [
                            'Condition' => 'LessThanEqual',
                            'Property' => 'VideoBitDepth',
                            'Value' => '8',
                            'IsRequired' => false,
                        ],
                        [
                            'Condition' => 'LessThanEqual',
                            'Property' => 'VideoLevel',
                            'Value' => '52',
                            'IsRequired' => false,
                        ],
                        [
                            'Condition' => 'NotEquals',
                            'Property' => 'IsInterlaced',
                            'Value' => 'true',
                            'IsRequired' => false,
                        ],
                    ],
                ],
            ],
            'SubtitleProfiles' => [
                ['Format' => 'vtt', 'Method' => 'External'],
                ['Format' => 'srt', 'Method' => 'External'],
                ['Format' => 'ass', 'Method' => 'External'],
                ['Format' => 'ssa', 'Method' => 'External'],
            ],
        ];
    }

    /**
     * Negocia y obtiene la información de reproducción (PlayBackInfo).
     * POST /Items/{itemId}/PlaybackInfo
     *
     * @param  array<string, mixed>  $deviceProfile
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function getPlaybackInfo(
        string $itemId,
        ?string $userId = null,
        array $deviceProfile = [],
        array $options = []
    ): array {
        $targetUserId = $userId ?: $this->userId;
        $maxBitrate = isset($options['max_bitrate']) ? (int) $options['max_bitrate'] : $this->maxStreamingBitrate;
        $supportsHevc = (bool) ($options['supports_hevc'] ?? false);

        $payload = [
            'MaxStreamingBitrate' => $maxBitrate,
            'EnableDirectPlay' => (bool) ($options['enable_direct_play'] ?? true),
            'EnableDirectStream' => (bool) ($options['enable_direct_stream'] ?? true),
            'EnableTranscoding' => true,
            'AutoOpenLiveStream' => true,
            'DeviceProfile' => ! empty($deviceProfile)
                ? $deviceProfile
                : $this->buildWebDeviceProfile($maxBitrate, $supportsHevc),
        ];

        if (! empty($targetUserId)) {
            $payload['UserId'] = $targetUserId;
        }

        if (isset($options['audio_stream_index']) && is_numeric($options['audio_stream_index'])) {
            $payload['AudioStreamIndex'] = (int) $options['audio_stream_index'];
        }

        try {
            $response = $this->client()->post("/Items/{$itemId}/PlaybackInfo", $payload);

            return $this->handleResponse($response, "getPlaybackInfo({$itemId})");
        } catch (\Throwable $e) {
            Log::error("[Jellyfin API] Excepción en PlaybackInfo para ítem {$itemId}: {$e->getMessage()}");
            throw $e;
        }
    }

    /**
     * Construye la URL completa del manifiesto maestro HLS (master.m3u8).
     * GET /Videos/{itemId}/master.m3u8
     *
     * @param  array<string, mixed>  $params
     */
    public function getMasterPlaylistUrl(string $itemId, array $params = []): string
    {
        $defaultParams = [
            'MediaSourceId' => $itemId,
            'DeviceId' => $this->deviceId,
            'VideoCodec' => 'h264',
            'AudioCodec' => 'aac',
            'VideoBitrate' => $this->defaultHlsBitrate,
            'AudioBitrate' => 192000,
            'MaxAudioChannels' => 2,
            'TranscodingMaxAudioChannels' => 2,
            'SegmentContainer' => 'ts',
            'MinSegments' => 1,
            'BreakOnNonKeyFrames' => 'true',
            'CopyTimestamps' => 'true',
            'AllowVideoStreamCopy' => 'true',
            'AllowAudioStreamCopy' => 'true',
            'api_key' => $this->apiKey,
        ];

        $query = http_build_query(array_merge($defaultParams, $params));

        return "{$this->publicBaseUrl}/Videos/{$itemId}/master.m3u8?{$query}";
    }

    /**
     * Construye una URL HLS de compatibilidad universal (H.264 8-bit + AAC estéreo).
     * Deshabilita stream-copy y activa desentrelazado para reproducir sin pantalla negra
     * archivos .avi, DivX, Xvid, MPEG-4 antiguo, MPEG-2, WMV, FLV y pistas de audio heredadas.
     *
     * @param  array<string, mixed>  $params
     */
    public function getCompatibleTranscodeUrl(string $itemId, array $params = []): string
    {
        return $this->getMasterPlaylistUrl($itemId, array_merge([
            'VideoCodec' => 'h264',
            'AudioCodec' => 'aac',
            'VideoBitrate' => $this->compatHlsBitrate,
            'AudioBitrate' => 192000,
            'MaxAudioChannels' => 2,
            'TranscodingMaxAudioChannels' => 2,
            'AllowVideoStreamCopy' => 'false',
            'AllowAudioStreamCopy' => 'false',
            'RequireAvc' => 'true',
            'DeInterlace' => 'true',
            'CopyTimestamps' => 'true',
            'BreakOnNonKeyFrames' => 'true',
            'SegmentContainer' => 'ts',
        ], $params));
    }

    /**
     * Construye una URL de transcodificación progresiva MP4 (H.264 + AAC) sin depender de HLS.js ni CORS XHR.
     * Sirve como respaldo universal cuando master.m3u8 falla (manifestLoadError / CORS / proxy).
     * GET /Videos/{itemId}/stream.mp4
     *
     * @param  array<string, mixed>  $params
     */
    public function getProgressiveTranscodeUrl(string $itemId, array $params = []): string
    {
        $defaultParams = [
            'MediaSourceId' => $itemId,
            'DeviceId' => $this->deviceId,
            'VideoCodec' => 'h264',
            'AudioCodec' => 'aac',
            'VideoBitrate' => $this->compatHlsBitrate,
            'AudioBitrate' => 192000,
            'MaxAudioChannels' => 2,
            'TranscodingMaxAudioChannels' => 2,
            'AllowVideoStreamCopy' => 'false',
            'AllowAudioStreamCopy' => 'false',
            'DeInterlace' => 'true',
            'CopyTimestamps' => 'true',
            'api_key' => $this->apiKey,
        ];

        $query = http_build_query(array_merge($defaultParams, $params));

        return "{$this->publicBaseUrl}/Videos/{$itemId}/stream.mp4?{$query}";
    }

    /**
     * Construye la URL de reproducción directa (Direct Play) para contenedores compatibles (MP4/WebM).
     * GET /Videos/{itemId}/stream
     */
    public function getDirectStreamUrl(string $itemId, ?string $mediaSourceId = null): string
    {
        $query = http_build_query([
            'static' => 'true',
            'MediaSourceId' => $mediaSourceId ?: $itemId,
            'DeviceId' => $this->deviceId,
            'api_key' => $this->apiKey,
        ]);

        return "{$this->publicBaseUrl}/Videos/{$itemId}/stream?{$query}";
    }

    /**
     * Reporta el progreso de reproducción a Jellyfin.
     * POST /Sessions/Playing/Progress
     */
    public function reportPlaybackProgress(
        string $itemId,
        int|float $positionTicks,
        bool $isPaused = false,
        ?string $playSessionId = null
    ): bool {
        $payload = [
            'ItemId' => $itemId,
            'PositionTicks' => (int) $positionTicks,
            'IsPaused' => $isPaused,
        ];

        if ($playSessionId) {
            $payload['PlaySessionId'] = $playSessionId;
        }

        try {
            $response = $this->client()->post('/Sessions/Playing/Progress', $payload);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] No se pudo reportar el progreso de {$itemId}: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Notifica el inicio de reproducción a Jellyfin.
     * POST /Sessions/Playing
     */
    public function reportPlaybackStart(string $itemId, ?string $playSessionId = null): bool
    {
        $payload = [
            'ItemId' => $itemId,
        ];

        if ($playSessionId) {
            $payload['PlaySessionId'] = $playSessionId;
        }

        try {
            $response = $this->client()->post('/Sessions/Playing', $payload);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] No se pudo reportar inicio de reproducción de {$itemId}: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Notifica que la reproducción se ha detenido.
     * POST /Sessions/Playing/Stopped
     */
    public function reportPlaybackStopped(string $itemId, int|float $positionTicks, ?string $playSessionId = null): bool
    {
        $payload = [
            'ItemId' => $itemId,
            'PositionTicks' => (int) $positionTicks,
        ];

        if ($playSessionId) {
            $payload['PlaySessionId'] = $playSessionId;
        }

        try {
            $response = $this->client()->post('/Sessions/Playing/Stopped', $payload);

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] No se pudo reportar parada de reproducción de {$itemId}: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Dispara el refresco o escaneo de la biblioteca en Jellyfin Server.
     * POST /Library/Refresh
     */
    public function refreshLibrary(): bool
    {
        try {
            $response = $this->client()->post('/Library/Refresh');

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] Error al disparar POST /Library/Refresh: {$e->getMessage()}");

            return false;
        }
    }

    /**
     * Dispara un escaneo/refresco dirigido a un ítem específico (ej. una Serie) en Jellyfin.
     * POST /Items/{itemId}/Refresh
     */
    public function refreshItem(string $itemId): bool
    {
        try {
            $query = http_build_query([
                'Recursive' => 'true',
                'MetadataRefreshMode' => 'Default',
                'ImageRefreshMode' => 'Default',
                'ReplaceAllMetadata' => 'false',
                'ReplaceAllImages' => 'false',
            ]);

            $response = $this->client()->post("/Items/{$itemId}/Refresh?{$query}");

            return $response->successful();
        } catch (\Throwable $e) {
            Log::warning("[Jellyfin API] Error al disparar POST /Items/{$itemId}/Refresh: {$e->getMessage()}");

            return false;
        }
    }
}
