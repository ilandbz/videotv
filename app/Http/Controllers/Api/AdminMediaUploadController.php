<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MediaCatalog;
use App\Services\JellyfinClientService;
use Aws\S3\S3Client;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminMediaUploadController extends Controller
{
    public function __construct(
        protected JellyfinClientService $jellyfin
    ) {}

    /**
     * Genera una URL prefirmada (Presigned URL) de tipo PUT para que el navegador
     * suba videos directamente a Cloudflare R2 sin pasar por el servidor web,
     * siguiendo rigurosamente la estructura de carpetas de Jellyfin.
     *
     * Reglas de carpetas (skill cloud-storage-rclone):
     * - Películas: movies/Nombre (Año)/Nombre (Año).ext
     * - Series: shows/Nombre (Año)/Season 01/Nombre - S01E01 - Titulo.ext
     *
     * POST /api/admin/media/presigned-upload-url
     */
    public function generatePresignedUrl(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:movie,show,adult,Movie,Series,Adult'],
            'title' => ['required', 'string', 'max:255'],
            'year' => ['required', 'integer', 'min:1900', 'max:2100'],
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['nullable', 'string', 'max:100'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:5', 'max:360'],
            // Campos para series
            'season' => ['required_if:type,show,Series', 'nullable', 'integer', 'min:0', 'max:99'],
            'episode' => ['required_if:type,show,Series', 'nullable', 'integer', 'min:1', 'max:999'],
            'episode_title' => ['nullable', 'string', 'max:255'],
            'series_folder' => ['nullable', 'string', 'max:255'],
            // Idioma opcional para subtítulos externos (.srt / .vtt)
            'subtitle_language' => ['nullable', 'string', 'regex:/^[a-zA-Z]{2,3}$/'],
        ]);

        $spec = $this->resolveTargetUploadSpec($validated);
        $targetPath = $spec['target_path'];
        $contentType = $spec['content_type'];
        $expiresMinutes = (int) ($validated['expires_in_minutes'] ?? 30);

        try {
            $disk = Storage::disk('r2');
            $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $command = $s3Client->getCommand('PutObject', [
                'Bucket' => $bucket,
                'Key' => $targetPath,
                'ContentType' => $contentType,
            ]);

            $presignedRequest = $s3Client->createPresignedRequest(
                $command,
                "+{$expiresMinutes} minutes"
            );

            $uploadUrl = (string) $presignedRequest->getUri();

            return response()->json([
                'status' => 'success',
                'target_path' => $targetPath,
                'bucket' => $bucket,
                'method' => 'PUT',
                'upload_url' => $uploadUrl,
                'headers' => [
                    'Content-Type' => $contentType,
                ],
                'expires_at' => now()->addMinutes($expiresMinutes)->toIso8601String(),
                'jellyfin_spec' => $spec['jellyfin_spec'],
            ]);
        } catch (\Throwable $e) {
            Log::error("[PresignedUpload] Error al generar Presigned URL para R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se pudo generar la URL prefirmada de carga en Cloudflare R2.',
                ], 503);
            }

            $fallbackUrl = "https://r2-upload-placeholder.cloudflarestorage.com/{$targetPath}?expires={$expiresMinutes}";

            return response()->json([
                'status' => 'success',
                'target_path' => $targetPath,
                'bucket' => config('filesystems.disks.r2.bucket', 'videotv-media'),
                'method' => 'PUT',
                'upload_url' => $fallbackUrl,
                'headers' => [
                    'Content-Type' => $contentType,
                ],
                'expires_at' => now()->addMinutes($expiresMinutes)->toIso8601String(),
                'jellyfin_spec' => $spec['jellyfin_spec'],
                'note' => 'Generado en modo de respaldo. Configure CLOUDFLARE_R2_* en .env para producción.',
            ]);
        }
    }

    /**
     * Inicia una carga multiparte (Multipart Upload) en Cloudflare R2 para archivos 4K pesados (>5 GB).
     *
     * POST /api/admin/media/multipart/initiate
     */
    public function initiateMultipartUpload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:movie,show,adult,Movie,Series,Adult'],
            'title' => ['required', 'string', 'max:255'],
            'year' => ['required', 'integer', 'min:1900', 'max:2100'],
            'filename' => ['required', 'string', 'max:255'],
            'content_type' => ['nullable', 'string', 'max:100'],
            'file_size' => ['required', 'integer', 'min:1'],
            'part_size' => ['nullable', 'integer', 'min:5242880', 'max:536870912'],
            'season' => ['required_if:type,show,Series', 'nullable', 'integer', 'min:0', 'max:99'],
            'episode' => ['required_if:type,show,Series', 'nullable', 'integer', 'min:1', 'max:999'],
            'episode_title' => ['nullable', 'string', 'max:255'],
            'series_folder' => ['nullable', 'string', 'max:255'],
            'subtitle_language' => ['nullable', 'string', 'regex:/^[a-zA-Z]{2,3}$/'],
        ]);

        $spec = $this->resolveTargetUploadSpec($validated);
        $targetPath = $spec['target_path'];
        $contentType = $spec['content_type'];
        $fileSize = (int) $validated['file_size'];

        $defaultPartSize = 50 * 1024 * 1024;
        $requestedPartSize = isset($validated['part_size']) ? (int) $validated['part_size'] : $defaultPartSize;
        $minRequiredPartSize = (int) ceil($fileSize / 10000);
        $partSize = max(5 * 1024 * 1024, $requestedPartSize, $minRequiredPartSize);
        $partsCount = max(1, (int) ceil($fileSize / $partSize));
        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        try {
            $disk = Storage::disk('r2');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $result = $s3Client->createMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $targetPath,
                'ContentType' => $contentType,
            ]);

            return response()->json([
                'status' => 'success',
                'upload_id' => (string) $result['UploadId'],
                'target_path' => $targetPath,
                'bucket' => $bucket,
                'content_type' => $contentType,
                'part_size' => $partSize,
                'parts_count' => $partsCount,
                'jellyfin_spec' => $spec['jellyfin_spec'],
            ]);
        } catch (\Throwable $e) {
            Log::error("[MultipartUpload] Error al iniciar Multipart Upload en R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se pudo iniciar la carga multiparte en Cloudflare R2.',
                ], 503);
            }

            return response()->json([
                'status' => 'success',
                'upload_id' => 'local-multipart-'.Str::uuid()->toString(),
                'target_path' => $targetPath,
                'bucket' => $bucket,
                'content_type' => $contentType,
                'part_size' => $partSize,
                'parts_count' => $partsCount,
                'jellyfin_spec' => $spec['jellyfin_spec'],
                'note' => 'Iniciado en modo de respaldo local/pruebas.',
            ]);
        }
    }

    /**
     * Genera una URL prefirmada para subir una parte específica de una carga multiparte a R2.
     *
     * POST /api/admin/media/multipart/presign-part
     */
    public function presignMultipartPart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_path' => ['required', 'string', 'max:500'],
            'upload_id' => ['required', 'string', 'max:500'],
            'part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'expires_in_minutes' => ['nullable', 'integer', 'min:5', 'max:120'],
        ]);

        $targetPath = $validated['target_path'];
        $uploadId = $validated['upload_id'];
        $partNumber = (int) $validated['part_number'];
        $expiresMinutes = (int) ($validated['expires_in_minutes'] ?? 30);
        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        try {
            $disk = Storage::disk('r2');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $command = $s3Client->getCommand('UploadPart', [
                'Bucket' => $bucket,
                'Key' => $targetPath,
                'UploadId' => $uploadId,
                'PartNumber' => $partNumber,
            ]);

            $presignedRequest = $s3Client->createPresignedRequest($command, "+{$expiresMinutes} minutes");

            return response()->json([
                'status' => 'success',
                'part_number' => $partNumber,
                'upload_url' => (string) $presignedRequest->getUri(),
                'expires_at' => now()->addMinutes($expiresMinutes)->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error("[MultipartUpload] Error al firmar parte {$partNumber} para R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => "No se pudo firmar la parte {$partNumber} para Cloudflare R2.",
                ], 503);
            }

            return response()->json([
                'status' => 'success',
                'part_number' => $partNumber,
                'upload_url' => "https://r2-upload-placeholder.cloudflarestorage.com/{$targetPath}?partNumber={$partNumber}&uploadId=".urlencode($uploadId),
                'expires_at' => now()->addMinutes($expiresMinutes)->toIso8601String(),
            ]);
        }
    }

    /**
     * Ensambla y finaliza una carga multiparte en Cloudflare R2 y notifica a Jellyfin.
     *
     * POST /api/admin/media/multipart/complete
     */
    public function completeMultipartUpload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_path' => ['required', 'string', 'max:500'],
            'upload_id' => ['required', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:255'],
            'parts' => ['required', 'array', 'min:1'],
            'parts.*.part_number' => ['required', 'integer', 'min:1', 'max:10000'],
            'parts.*.etag' => ['required', 'string', 'max:255'],
        ]);

        $targetPath = $validated['target_path'];
        $uploadId = $validated['upload_id'];
        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        $parts = collect($validated['parts'])
            ->sortBy('part_number')
            ->map(static fn (array $part): array => [
                'PartNumber' => (int) $part['part_number'],
                'ETag' => trim((string) $part['etag']),
            ])
            ->values()
            ->all();

        try {
            $disk = Storage::disk('r2');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $s3Client->completeMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $targetPath,
                'UploadId' => $uploadId,
                'MultipartUpload' => [
                    'Parts' => $parts,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error("[MultipartUpload] Error al completar Multipart Upload en R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se pudo ensamblar el archivo multiparte en Cloudflare R2.',
                ], 503);
            }
        }

        $jellyfinRefreshed = $this->jellyfin->refreshLibrary();

        return response()->json([
            'status' => 'success',
            'message' => 'Archivo grande ensamblado en Cloudflare R2. Escaneo de Jellyfin iniciado.',
            'target_path' => $targetPath,
            'parts_completed' => count($parts),
            'jellyfin_refresh_dispatched' => $jellyfinRefreshed,
        ]);
    }

    /**
     * Aborta una carga multiparte cancelada o fallida para liberar partes huérfanas en R2.
     *
     * POST /api/admin/media/multipart/abort
     */
    public function abortMultipartUpload(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_path' => ['required', 'string', 'max:500'],
            'upload_id' => ['required', 'string', 'max:500'],
        ]);

        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        try {
            $disk = Storage::disk('r2');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $s3Client->abortMultipartUpload([
                'Bucket' => $bucket,
                'Key' => $validated['target_path'],
                'UploadId' => $validated['upload_id'],
            ]);
        } catch (\Throwable $e) {
            Log::warning("[MultipartUpload] No se pudo abortar Multipart Upload {$validated['upload_id']}: {$e->getMessage()}");
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Carga multiparte cancelada correctamente.',
        ]);
    }

    /**
     * Endpoint invocado una vez que el navegador termina de subir el video a Cloudflare R2.
     * Dispara inmediatamente POST /Library/Refresh en Jellyfin para que reconozca el nuevo medio
     * a través del montaje rclone VFS.
     *
     * POST /api/admin/media/notify-upload-complete
     */
    public function notifyUploadComplete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'target_path' => ['required', 'string', 'max:500'],
            'title' => ['nullable', 'string', 'max:255'],
            'series_item_id' => ['nullable', 'string', 'size:32'],
        ]);

        $targetPath = $validated['target_path'];
        $seriesItemId = is_string($validated['series_item_id'] ?? null) ? $validated['series_item_id'] : null;

        Log::info("[AdminMediaUpload] Video subido exitosamente a R2 en: {$targetPath}. Notificando a Jellyfin...");

        // Si corresponde a una serie existente, disparar refresco directo del ítem además de la biblioteca
        $seriesRefreshed = $seriesItemId !== null ? $this->jellyfin->refreshItem($seriesItemId) : false;
        $jellyfinRefreshed = $this->jellyfin->refreshLibrary();

        return response()->json([
            'status' => 'success',
            'message' => 'Carga confirmada. Se solicitó la actualización de la biblioteca a Jellyfin.',
            'target_path' => $targetPath,
            'jellyfin_refresh_dispatched' => $jellyfinRefreshed || $seriesRefreshed,
            'series_refresh_dispatched' => $seriesRefreshed,
        ]);
    }

    /**
     * Lista las series disponibles combinando el catálogo sincronizado (PostgreSQL)
     * y las carpetas existentes bajo shows/ en Cloudflare R2.
     *
     * GET /api/admin/media/series
     */
    public function series(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->collectAvailableSeries(),
        ]);
    }

    /**
     * Inspecciona los episodios de una serie comparando los archivos reales en Cloudflare R2
     * con los episodios actualmente indexados en Jellyfin, y calcula el siguiente episodio sugerido.
     *
     * GET /api/admin/media/series/episodes
     */
    public function seriesEpisodes(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'folder_name' => ['required', 'string', 'max:255'],
            'jellyfin_item_id' => ['nullable', 'string', 'size:32'],
        ]);

        $folderName = $this->sanitizePathSegment((string) $validated['folder_name']);
        if ($folderName === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Nombre de carpeta de serie inválido.',
            ], 422);
        }

        $jellyfinItemId = is_string($validated['jellyfin_item_id'] ?? null) ? $validated['jellyfin_item_id'] : null;

        $r2Episodes = $this->listR2SeriesEpisodes($folderName);
        $jellyfinEpisodes = [];

        if ($jellyfinItemId !== null) {
            $rawResponse = $this->jellyfin->getSeriesEpisodes($jellyfinItemId);
            $rawItems = is_array($rawResponse['Items'] ?? null) ? $rawResponse['Items'] : [];

            foreach ($rawItems as $ep) {
                $epId = $ep['Id'] ?? null;
                if (! is_string($epId) || $epId === '') {
                    continue;
                }

                $jellyfinEpisodes[] = [
                    'jellyfin_item_id' => $epId,
                    'title' => (string) ($ep['Name'] ?? 'Episodio'),
                    'season' => isset($ep['ParentIndexNumber']) && is_numeric($ep['ParentIndexNumber'])
                        ? (int) $ep['ParentIndexNumber']
                        : 1,
                    'episode' => isset($ep['IndexNumber']) && is_numeric($ep['IndexNumber'])
                        ? (int) $ep['IndexNumber']
                        : (count($jellyfinEpisodes) + 1),
                    'path' => is_string($ep['Path'] ?? null) ? $ep['Path'] : null,
                ];
            }

            usort($jellyfinEpisodes, static function (array $a, array $b): int {
                $seasonCmp = $a['season'] <=> $b['season'];

                return $seasonCmp !== 0 ? $seasonCmp : ($a['episode'] <=> $b['episode']);
            });
        }

        $indexedCodes = [];
        foreach ($jellyfinEpisodes as $ep) {
            $indexedCodes[sprintf('S%02dE%02d', $ep['season'], $ep['episode'])] = true;
        }

        $pendingR2Episodes = [];
        foreach ($r2Episodes as $r2Ep) {
            $code = $r2Ep['code'];
            if ($code === null || ! isset($indexedCodes[$code])) {
                $pendingR2Episodes[] = $r2Ep;
            }
        }

        $managedEpisodes = $this->buildManagedEpisodesList($r2Episodes, $jellyfinEpisodes);

        $maxSeason = 0;
        $maxEpisodeInMaxSeason = 0;

        foreach (array_merge($r2Episodes, $jellyfinEpisodes) as $ep) {
            $s = $ep['season'] ?? null;
            $e = $ep['episode'] ?? null;
            if (! is_int($s) || ! is_int($e)) {
                continue;
            }

            if ($s > $maxSeason) {
                $maxSeason = $s;
                $maxEpisodeInMaxSeason = $e;
            } elseif ($s === $maxSeason && $e > $maxEpisodeInMaxSeason) {
                $maxEpisodeInMaxSeason = $e;
            }
        }

        $nextSeason = $maxSeason > 0 ? $maxSeason : 1;
        $nextEpisode = $maxSeason > 0 ? ($maxEpisodeInMaxSeason + 1) : 1;

        return response()->json([
            'status' => 'success',
            'data' => [
                'folder_name' => $folderName,
                'jellyfin_item_id' => $jellyfinItemId,
                'r2_episodes' => $r2Episodes,
                'jellyfin_episodes' => $jellyfinEpisodes,
                'pending_r2_episodes' => $pendingR2Episodes,
                'managed_episodes' => $managedEpisodes,
                'next_season' => $nextSeason,
                'next_episode' => $nextEpisode,
            ],
        ]);
    }

    /**
     * Renombra o renumera un episodio individual de una serie en Cloudflare R2
     * (cambiando temporada, número de episodio y/o título) y notifica a Jellyfin.
     *
     * PATCH /api/admin/media/series/episodes
     */
    public function renameSeriesEpisode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'r2_path' => ['required', 'string', 'max:500'],
            'folder_name' => ['required', 'string', 'max:255'],
            'series_title' => ['required', 'string', 'max:255'],
            'season' => ['required', 'integer', 'min:0', 'max:99'],
            'episode' => ['required', 'integer', 'min:1', 'max:999'],
            'episode_title' => ['nullable', 'string', 'max:255'],
            'series_item_id' => ['nullable', 'string', 'size:32'],
        ]);

        $oldPath = $this->normalizeShowsR2Path((string) $validated['r2_path']);
        $folderName = $this->sanitizePathSegment((string) $validated['folder_name']);
        $sanitizedTitle = $this->sanitizePathSegment((string) $validated['series_title']);

        if ($oldPath === null || $folderName === '' || $sanitizedTitle === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'La ruta del episodio o los metadatos de la serie no son válidos.',
            ], 422);
        }

        if (! str_starts_with($oldPath, "shows/{$folderName}/")) {
            return response()->json([
                'status' => 'error',
                'message' => 'El archivo indicado no pertenece a la carpeta de la serie seleccionada.',
            ], 422);
        }

        $extension = strtolower(pathinfo($oldPath, PATHINFO_EXTENSION));
        if ($extension === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo determinar la extensión del archivo de video.',
            ], 422);
        }

        $seasonNumber = str_pad((string) ((int) $validated['season']), 2, '0', STR_PAD_LEFT);
        $episodeNumber = str_pad((string) ((int) $validated['episode']), 2, '0', STR_PAD_LEFT);
        $cleanEpisodeTitle = ! empty($validated['episode_title'])
            ? $this->sanitizePathSegment((string) $validated['episode_title'])
            : '';
        $episodeSuffix = $cleanEpisodeTitle !== '' ? " - {$cleanEpisodeTitle}" : '';
        $newPath = "shows/{$folderName}/Season {$seasonNumber}/{$sanitizedTitle} - S{$seasonNumber}E{$episodeNumber}{$episodeSuffix}.{$extension}";

        $seriesItemId = is_string($validated['series_item_id'] ?? null) ? $validated['series_item_id'] : null;

        if ($oldPath === $newPath) {
            return response()->json([
                'status' => 'success',
                'message' => 'El episodio ya tiene ese nombre y numeración.',
                'old_path' => $oldPath,
                'new_path' => $newPath,
                'moved_subtitles' => [],
                'jellyfin_refresh_dispatched' => false,
            ]);
        }

        try {
            if ($this->r2ObjectExists($newPath)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Ya existe un archivo en destino ({$newPath}). Elige otro número de episodio o elimina el duplicado primero.",
                ], 409);
            }

            $this->moveR2Object($oldPath, $newPath);

            // Mover también subtítulos acompañantes (.srt/.vtt/.ass/.ssa) con el mismo nombre base
            $movedSubtitles = [];
            $oldBaseNoExt = preg_replace('/\.[^.]+$/', '', $oldPath);
            $newBaseNoExt = preg_replace('/\.[^.]+$/', '', $newPath);

            if (is_string($oldBaseNoExt) && is_string($newBaseNoExt)) {
                foreach ($this->findCompanionSubtitlePaths($oldPath) as $subPath) {
                    $suffix = Str::after($subPath, $oldBaseNoExt);
                    $newSubPath = $newBaseNoExt.$suffix;
                    if ($newSubPath !== $subPath) {
                        $this->moveR2Object($subPath, $newSubPath);
                        $movedSubtitles[] = $newSubPath;
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error("[AdminMediaUpload] Error al renombrar episodio {$oldPath} -> {$newPath}: {$e->getMessage()}");

            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo renombrar el episodio en Cloudflare R2.',
            ], 503);
        }

        $seriesRefreshed = $seriesItemId !== null ? $this->jellyfin->refreshItem($seriesItemId) : false;
        $libraryRefreshed = $this->jellyfin->refreshLibrary();

        return response()->json([
            'status' => 'success',
            'message' => "Episodio actualizado a S{$seasonNumber}E{$episodeNumber}. Jellyfin reflejará el cambio en unos segundos.",
            'old_path' => $oldPath,
            'new_path' => $newPath,
            'moved_subtitles' => $movedSubtitles,
            'jellyfin_refresh_dispatched' => $seriesRefreshed || $libraryRefreshed,
        ]);
    }

    /**
     * Elimina un episodio individual (y sus subtítulos acompañantes) de Cloudflare R2
     * y dispara el refresco de la serie en Jellyfin.
     *
     * DELETE /api/admin/media/series/episodes
     */
    public function destroySeriesEpisode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'r2_path' => ['required', 'string', 'max:500'],
            'series_item_id' => ['nullable', 'string', 'size:32'],
        ]);

        $targetPath = $this->normalizeShowsR2Path((string) $validated['r2_path']);
        if ($targetPath === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'La ruta del episodio en Cloudflare R2 no es válida.',
            ], 422);
        }

        $seriesItemId = is_string($validated['series_item_id'] ?? null) ? $validated['series_item_id'] : null;
        $deletedPaths = [];

        try {
            $subtitles = $this->findCompanionSubtitlePaths($targetPath);
            $this->deleteR2Object($targetPath);
            $deletedPaths[] = $targetPath;

            foreach ($subtitles as $subPath) {
                $this->deleteR2Object($subPath);
                $deletedPaths[] = $subPath;
            }
        } catch (\Throwable $e) {
            Log::error("[AdminMediaUpload] Error al eliminar episodio {$targetPath} de R2: {$e->getMessage()}");

            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo eliminar el archivo del episodio en Cloudflare R2.',
            ], 503);
        }

        $seriesRefreshed = $seriesItemId !== null ? $this->jellyfin->refreshItem($seriesItemId) : false;
        $libraryRefreshed = $this->jellyfin->refreshLibrary();

        $filename = basename($targetPath);

        return response()->json([
            'status' => 'success',
            'message' => "Episodio \"{$filename}\" eliminado de Cloudflare R2. Refresco de Jellyfin iniciado.",
            'deleted_paths' => $deletedPaths,
            'jellyfin_refresh_dispatched' => $seriesRefreshed || $libraryRefreshed,
        ]);
    }

    /**
     * Crea una nueva carpeta de serie en Cloudflare R2 (shows/Nombre (Año)/)
     * para poder seleccionarla de inmediato al subir episodios.
     *
     * POST /api/admin/media/series
     */
    public function storeSeries(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'year' => ['required', 'integer', 'min:1900', 'max:2100'],
        ]);

        $sanitizedTitle = $this->sanitizePathSegment((string) $validated['title']);

        if ($sanitizedTitle === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'El nombre de la serie contiene únicamente caracteres no válidos.',
            ], 422);
        }

        $year = (int) $validated['year'];
        $folderName = "{$sanitizedTitle} ({$year})";
        $normalizedKey = mb_strtolower($folderName);

        foreach ($this->collectAvailableSeries() as $existing) {
            $sameFolder = mb_strtolower((string) $existing['folder_name']) === $normalizedKey;
            $sameTitleYear = mb_strtolower((string) $existing['title']) === mb_strtolower($sanitizedTitle)
                && (int) ($existing['year'] ?? 0) === $year;

            if ($sameFolder || $sameTitleYear) {
                return response()->json([
                    'status' => 'success',
                    'already_exists' => true,
                    'message' => "La serie \"{$existing['title']}\" ya está disponible y fue seleccionada.",
                    'data' => $existing,
                ]);
            }
        }

        $note = null;

        try {
            $this->createR2SeriesFolder($folderName);
        } catch (\Throwable $e) {
            Log::error("[AdminMediaUpload] Error al crear carpeta de serie {$folderName} en R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se pudo crear la carpeta de la serie en Cloudflare R2.',
                ], 503);
            }

            $note = 'Serie creada en modo de respaldo local/pruebas.';
        }

        $seriesPayload = [
            'id' => "shows/{$folderName}",
            'jellyfin_item_id' => null,
            'title' => $sanitizedTitle,
            'year' => $year,
            'folder_name' => $folderName,
            'poster_url' => null,
            'is_adult' => false,
            'source' => 'r2',
        ];

        $response = [
            'status' => 'success',
            'already_exists' => false,
            'message' => "Serie \"{$folderName}\" creada correctamente.",
            'data' => $seriesPayload,
        ];

        if ($note !== null) {
            $response['note'] = $note;
        }

        return response()->json($response, 201);
    }

    /**
     * Lista el catálogo actual sincronizado en PostgreSQL con métricas para el panel admin.
     *
     * GET /api/admin/media/catalog
     */
    public function catalog(): JsonResponse
    {
        $items = MediaCatalog::orderByDesc('synced_at')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (MediaCatalog $item): array => $this->serializeAdminCatalogItem($item));

        $moviesCount = MediaCatalog::where('type', 'Movie')->where('is_adult', false)->count();
        $seriesCount = MediaCatalog::where('type', 'Series')->where('is_adult', false)->count();
        $adultCount = MediaCatalog::where('is_adult', true)->count();

        return response()->json([
            'status' => 'success',
            'counts' => [
                'movies' => $moviesCount,
                'series' => $seriesCount,
                'adult' => $adultCount,
                'total' => $moviesCount + $seriesCount + $adultCount,
            ],
            'data' => $items,
        ]);
    }

    /**
     * Ejecuta el escaneo opcional de Jellyfin y sincroniza el catálogo hacia PostgreSQL.
     *
     * POST /api/admin/media/sync-catalog
     */
    public function syncCatalog(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'refresh_jellyfin' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
            'series_item_id' => ['nullable', 'string', 'size:32'],
        ]);

        $refreshJellyfin = $request->boolean('refresh_jellyfin', false);
        $seriesItemId = is_string($validated['series_item_id'] ?? null) ? $validated['series_item_id'] : null;
        $jellyfinRefreshed = false;

        if ($refreshJellyfin) {
            if ($seriesItemId !== null) {
                $this->jellyfin->refreshItem($seriesItemId);
            }
            $jellyfinRefreshed = $this->jellyfin->refreshLibrary();
        }

        $exitCode = Artisan::call('videotv:sync-catalog', [
            '--force' => $request->boolean('force', false),
        ]);

        $output = trim(Artisan::output());

        if ($exitCode !== 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo completar la sincronización con Jellyfin.',
                'jellyfin_refresh_dispatched' => $jellyfinRefreshed,
                'output' => $output,
            ], 502);
        }

        $moviesCount = MediaCatalog::where('type', 'Movie')->where('is_adult', false)->count();
        $seriesCount = MediaCatalog::where('type', 'Series')->where('is_adult', false)->count();
        $adultCount = MediaCatalog::where('is_adult', true)->count();

        return response()->json([
            'status' => 'success',
            'message' => 'Catálogo sincronizado correctamente desde Jellyfin.',
            'jellyfin_refresh_dispatched' => $jellyfinRefreshed,
            'counts' => [
                'movies' => $moviesCount,
                'series' => $seriesCount,
                'adult' => $adultCount,
                'total' => $moviesCount + $seriesCount + $adultCount,
            ],
            'output' => $output,
            'data' => MediaCatalog::orderByDesc('synced_at')
                ->limit(100)
                ->get()
                ->map(fn (MediaCatalog $item): array => $this->serializeAdminCatalogItem($item)),
        ]);
    }

    /**
     * Actualiza atributos administrativos de un ítem del catálogo local (ej. clasificación +18 adultos).
     *
     * PATCH /api/admin/media/catalog/{itemId}
     */
    public function updateCatalogItem(Request $request, string $itemId): JsonResponse
    {
        $item = MediaCatalog::where('jellyfin_item_id', $itemId)->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'message' => 'El contenido indicado no existe en el catálogo local.',
            ], 404);
        }

        $validated = $request->validate([
            'is_adult' => ['required', 'boolean'],
        ]);

        $item->update([
            'is_adult' => (bool) $validated['is_adult'],
        ]);

        $moviesCount = MediaCatalog::where('type', 'Movie')->where('is_adult', false)->count();
        $seriesCount = MediaCatalog::where('type', 'Series')->where('is_adult', false)->count();
        $adultCount = MediaCatalog::where('is_adult', true)->count();

        return response()->json([
            'status' => 'success',
            'message' => $item->is_adult
                ? "\"{$item->title}\" marcado como contenido adulto (+18)."
                : "\"{$item->title}\" movido al catálogo estándar.",
            'counts' => [
                'movies' => $moviesCount,
                'series' => $seriesCount,
                'adult' => $adultCount,
                'total' => $moviesCount + $seriesCount + $adultCount,
            ],
            'data' => $item->fresh(),
        ]);
    }

    /**
     * Elimina un registro de la tabla local media_catalog (PostgreSQL).
     *
     * DELETE /api/admin/media/catalog/{itemId}
     */
    public function destroyCatalogItem(string $itemId): JsonResponse
    {
        $item = MediaCatalog::where('jellyfin_item_id', $itemId)->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'message' => 'El contenido indicado no existe en el catálogo local.',
            ], 404);
        }

        $title = $item->title;
        $item->delete();

        return response()->json([
            'status' => 'success',
            'message' => "Se eliminó \"{$title}\" del catálogo local.",
        ]);
    }

    /**
     * Construye la ruta de destino y metadatos de subida siguiendo las reglas de Jellyfin y Rclone.
     *
     * @param  array<string, mixed>  $validated
     * @return array{
     *     target_path: string,
     *     content_type: string,
     *     jellyfin_spec: array{library: string, folder: string, file: string}
     * }
     */
    protected function resolveTargetUploadSpec(array $validated): array
    {
        $rawType = strtolower((string) $validated['type']);
        $normalizedType = match ($rawType) {
            'series', 'show' => 'show',
            'adult' => 'adult',
            default => 'movie',
        };

        $sanitizedTitle = $this->sanitizePathSegment((string) $validated['title']);
        $year = $validated['year'];
        $extension = strtolower(pathinfo((string) $validated['filename'], PATHINFO_EXTENSION) ?: 'mkv');
        $contentType = $validated['content_type'] ?? $this->detectMimeType($extension);
        $isSubtitle = in_array($extension, ['srt', 'vtt', 'ass', 'ssa'], true);
        $subtitleSuffix = $isSubtitle && ! empty($validated['subtitle_language'])
            ? '.'.strtolower((string) $validated['subtitle_language'])
            : '';

        if ($normalizedType === 'movie' || $normalizedType === 'adult') {
            $libraryPrefix = $normalizedType === 'adult' ? 'adult' : 'movies';
            $folderName = "{$sanitizedTitle} ({$year})";
            if ($isSubtitle) {
                $finalFileName = "{$folderName}{$subtitleSuffix}.{$extension}";
            } else {
                $cleanFileName = pathinfo((string) $validated['filename'], PATHINFO_FILENAME);
                $finalFileName = Str::contains($cleanFileName, "({$year})")
                    ? "{$cleanFileName}.{$extension}"
                    : "{$folderName}.{$extension}";
            }

            $targetPath = "{$libraryPrefix}/{$folderName}/{$finalFileName}";
        } else {
            $libraryPrefix = 'shows';
            $customSeriesFolder = ! empty($validated['series_folder'])
                ? $this->sanitizePathSegment((string) $validated['series_folder'])
                : '';
            $folderName = $customSeriesFolder !== '' ? $customSeriesFolder : "{$sanitizedTitle} ({$year})";
            $seasonNumber = str_pad((string) $validated['season'], 2, '0', STR_PAD_LEFT);
            $episodeNumber = str_pad((string) $validated['episode'], 2, '0', STR_PAD_LEFT);
            $seasonFolder = "Season {$seasonNumber}";

            $epCode = "S{$seasonNumber}E{$episodeNumber}";
            $episodeTitle = ! empty($validated['episode_title']) ? ' - '.trim((string) $validated['episode_title']) : '';
            $finalFileName = "{$sanitizedTitle} - {$epCode}{$episodeTitle}{$subtitleSuffix}.{$extension}";

            $targetPath = "shows/{$folderName}/{$seasonFolder}/{$finalFileName}";
        }

        return [
            'target_path' => $targetPath,
            'content_type' => (string) $contentType,
            'jellyfin_spec' => [
                'library' => $libraryPrefix,
                'folder' => $folderName,
                'file' => $finalFileName,
            ],
        ];
    }

    /**
     * Combina las series sincronizadas en PostgreSQL con las carpetas disponibles en Cloudflare R2 (shows/).
     *
     * @return list<array{
     *     id: string,
     *     jellyfin_item_id: ?string,
     *     title: string,
     *     year: ?int,
     *     folder_name: string,
     *     poster_url: ?string,
     *     is_adult: bool,
     *     source: string
     * }>
     */
    protected function collectAvailableSeries(): array
    {
        $byFolder = [];

        $catalogSeries = MediaCatalog::where('type', 'Series')
            ->orderBy('title')
            ->get();

        foreach ($catalogSeries as $item) {
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            $pathFolder = $this->extractSeriesFolderFromPath(
                is_string($metadata['Path'] ?? null) ? $metadata['Path'] : null
            );

            $sanitizedTitle = $this->sanitizePathSegment((string) $item->title);
            $year = $item->year ? (int) $item->year : null;

            if ($pathFolder !== null) {
                $folderName = $pathFolder;
                if ($year === null && preg_match('/\((\d{4})\)\s*$/', $folderName, $yearMatch) === 1) {
                    $year = (int) $yearMatch[1];
                }
            } else {
                $folderName = $year !== null
                    ? "{$sanitizedTitle} ({$year})"
                    : $sanitizedTitle;
            }

            if ($folderName === '') {
                continue;
            }

            $key = mb_strtolower($folderName);
            $byFolder[$key] = [
                'id' => "shows/{$folderName}",
                'jellyfin_item_id' => (string) $item->jellyfin_item_id,
                'title' => trim((string) $item->title),
                'year' => $year,
                'folder_name' => $folderName,
                'poster_url' => is_string($metadata['PrimaryImageUrl'] ?? null)
                    ? $metadata['PrimaryImageUrl']
                    : (is_string($metadata['BackdropImageUrl'] ?? null) ? $metadata['BackdropImageUrl'] : null),
                'is_adult' => (bool) $item->is_adult,
                'source' => 'catalog',
            ];
        }

        foreach ($this->listR2SeriesFolders() as $folderName) {
            $sanitizedFolder = $this->sanitizePathSegment($folderName);
            if ($sanitizedFolder === '') {
                continue;
            }

            $key = mb_strtolower($sanitizedFolder);

            if (isset($byFolder[$key])) {
                $byFolder[$key]['source'] = 'catalog+r2';

                continue;
            }

            $parsedTitle = $sanitizedFolder;
            $parsedYear = null;

            if (preg_match('/^(.+?)\s*\((\d{4})\)$/', $sanitizedFolder, $matches) === 1) {
                $parsedTitle = trim($matches[1]);
                $parsedYear = (int) $matches[2];
            }

            $byFolder[$key] = [
                'id' => "shows/{$sanitizedFolder}",
                'jellyfin_item_id' => null,
                'title' => $parsedTitle,
                'year' => $parsedYear,
                'folder_name' => $sanitizedFolder,
                'poster_url' => null,
                'is_adult' => false,
                'source' => 'r2',
            ];
        }

        $series = array_values($byFolder);

        usort($series, static function (array $a, array $b): int {
            $titleCmp = strcasecmp($a['title'], $b['title']);
            if ($titleCmp !== 0) {
                return $titleCmp;
            }

            return ((int) ($b['year'] ?? 0)) <=> ((int) ($a['year'] ?? 0));
        });

        return $series;
    }

    /**
     * Lista los nombres de carpetas de primer nivel bajo shows/ en Cloudflare R2.
     *
     * @return list<string>
     */
    protected function listR2SeriesFolders(): array
    {
        try {
            $disk = Storage::disk('r2');

            if (! method_exists($disk, 'getClient')) {
                $directories = $disk->directories('shows');
                $folders = [];

                foreach ($directories as $directory) {
                    $name = trim(Str::after(str_replace('\\', '/', $directory), 'shows/'), '/');
                    if ($name !== '' && ! str_contains($name, '/')) {
                        $folders[] = $name;
                    }
                }

                return $folders;
            }

            if (app()->environment('testing')) {
                return [];
            }

            if (empty(config('filesystems.disks.r2.endpoint')) || empty(config('filesystems.disks.r2.key'))) {
                return [];
            }

            $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $folders = [];
            $continuationToken = null;
            $maxPages = 10;

            for ($page = 0; $page < $maxPages; $page++) {
                $params = [
                    'Bucket' => $bucket,
                    'Prefix' => 'shows/',
                    'Delimiter' => '/',
                    '@http' => [
                        'connect_timeout' => 3,
                        'timeout' => 5,
                    ],
                ];

                if ($continuationToken !== null) {
                    $params['ContinuationToken'] = $continuationToken;
                }

                $result = $s3Client->listObjectsV2($params);
                $prefixes = $result['CommonPrefixes'] ?? [];

                foreach ($prefixes as $prefixEntry) {
                    $prefix = (string) ($prefixEntry['Prefix'] ?? '');
                    $folderName = trim(Str::after($prefix, 'shows/'), '/');
                    if ($folderName !== '' && ! str_contains($folderName, '/')) {
                        $folders[] = $folderName;
                    }
                }

                if (empty($result['IsTruncated']) || empty($result['NextContinuationToken'])) {
                    break;
                }

                $continuationToken = (string) $result['NextContinuationToken'];
            }

            return $folders;
        } catch (\Throwable $e) {
            Log::warning("[AdminMediaUpload] No se pudieron listar carpetas de series en R2: {$e->getMessage()}");

            return [];
        }
    }

    /**
     * Lista los archivos de video existentes en Cloudflare R2 dentro de shows/{folderName}/.
     *
     * @return list<array{
     *     path: string,
     *     filename: string,
     *     season: ?int,
     *     episode: ?int,
     *     code: ?string,
     *     size: int
     * }>
     */
    protected function listR2SeriesEpisodes(string $folderName): array
    {
        $videoExtensions = ['mp4', 'm4v', 'mkv', 'webm', 'mov', 'avi', 'wmv', 'flv', 'mpg', 'mpeg', 'ts', 'm2ts', '3gp', 'ogv', 'divx'];
        $prefix = "shows/{$folderName}/";
        $rawObjects = [];

        try {
            $disk = Storage::disk('r2');

            if (! method_exists($disk, 'getClient')) {
                foreach ($disk->allFiles("shows/{$folderName}") as $filePath) {
                    $normalized = str_replace('\\', '/', $filePath);
                    $rawObjects[] = [
                        'key' => $normalized,
                        'size' => (int) $disk->size($filePath),
                    ];
                }
            } elseif (! app()->environment('testing')
                && ! empty(config('filesystems.disks.r2.endpoint'))
                && ! empty(config('filesystems.disks.r2.key'))
            ) {
                $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

                /** @var S3Client $s3Client */
                $s3Client = $disk->getClient();

                $continuationToken = null;
                $maxPages = 10;

                for ($page = 0; $page < $maxPages; $page++) {
                    $params = [
                        'Bucket' => $bucket,
                        'Prefix' => $prefix,
                        '@http' => [
                            'connect_timeout' => 3,
                            'timeout' => 5,
                        ],
                    ];

                    if ($continuationToken !== null) {
                        $params['ContinuationToken'] = $continuationToken;
                    }

                    $result = $s3Client->listObjectsV2($params);
                    $contents = $result['Contents'] ?? [];

                    foreach ($contents as $obj) {
                        $key = (string) ($obj['Key'] ?? '');
                        if ($key !== '' && ! str_ends_with($key, '/')) {
                            $rawObjects[] = [
                                'key' => $key,
                                'size' => (int) ($obj['Size'] ?? 0),
                            ];
                        }
                    }

                    if (empty($result['IsTruncated']) || empty($result['NextContinuationToken'])) {
                        break;
                    }

                    $continuationToken = (string) $result['NextContinuationToken'];
                }
            }
        } catch (\Throwable $e) {
            Log::warning("[AdminMediaUpload] No se pudieron listar episodios de {$folderName} en R2: {$e->getMessage()}");

            return [];
        }

        $episodes = [];

        foreach ($rawObjects as $obj) {
            $key = $obj['key'];
            $extension = strtolower(pathinfo($key, PATHINFO_EXTENSION));
            if (! in_array($extension, $videoExtensions, true)) {
                continue;
            }

            $filename = basename($key);
            $season = null;
            $episode = null;

            if (preg_match('/S(\d{1,2})E(\d{1,3})/i', $filename, $matches) === 1) {
                $season = (int) $matches[1];
                $episode = (int) $matches[2];
            } elseif (preg_match('/(\d{1,2})x(\d{1,3})/i', $filename, $matches) === 1) {
                $season = (int) $matches[1];
                $episode = (int) $matches[2];
            } elseif (preg_match('#Season\s+(\d{1,2})/#i', $key, $seasonMatch) === 1) {
                $season = (int) $seasonMatch[1];
                if (preg_match('/(?:E|Ep\.?|Cap\.?|Capitulo\s*|Episodio\s*)(\d{1,3})/i', $filename, $epMatch) === 1) {
                    $episode = (int) $epMatch[1];
                }
            }

            $code = ($season !== null && $episode !== null)
                ? sprintf('S%02dE%02d', $season, $episode)
                : null;

            $episodes[] = [
                'path' => $key,
                'filename' => $filename,
                'season' => $season,
                'episode' => $episode,
                'code' => $code,
                'size' => $obj['size'],
            ];
        }

        usort($episodes, static function (array $a, array $b): int {
            $seasonCmp = ($a['season'] ?? 999) <=> ($b['season'] ?? 999);
            if ($seasonCmp !== 0) {
                return $seasonCmp;
            }

            $epCmp = ($a['episode'] ?? 999) <=> ($b['episode'] ?? 999);
            if ($epCmp !== 0) {
                return $epCmp;
            }

            return strcasecmp($a['filename'], $b['filename']);
        });

        return $episodes;
    }

    /**
     * Crea el marcador de directorio shows/{folderName}/ en Cloudflare R2.
     */
    protected function createR2SeriesFolder(string $folderName): void
    {
        $disk = Storage::disk('r2');

        if (! method_exists($disk, 'getClient')) {
            $disk->makeDirectory("shows/{$folderName}");

            return;
        }

        if (app()->environment('testing')) {
            return;
        }

        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        /** @var S3Client $s3Client */
        $s3Client = $disk->getClient();

        $s3Client->putObject([
            'Bucket' => $bucket,
            'Key' => "shows/{$folderName}/",
            'Body' => '',
            'ContentType' => 'application/x-directory',
            '@http' => [
                'connect_timeout' => 5,
                'timeout' => 10,
            ],
        ]);
    }

    /**
     * Extrae el nombre de la carpeta de la serie a partir de la ruta reportada por Jellyfin.
     */
    protected function extractSeriesFolderFromPath(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $normalizedPath = str_replace('\\', '/', trim($path));

        if (preg_match('#(?:^|/)shows/([^/]+)#i', $normalizedPath, $matches) === 1) {
            $folder = $this->sanitizePathSegment($matches[1]);

            return $folder !== '' ? $folder : null;
        }

        return null;
    }

    /**
     * Serializa un registro del catálogo admin incluyendo la carpeta exacta en R2 para Series.
     *
     * @return array<string, mixed>
     */
    protected function serializeAdminCatalogItem(MediaCatalog $item): array
    {
        $payload = $item->toArray();

        if ($item->type === 'Series') {
            $metadata = is_array($item->metadata) ? $item->metadata : [];
            $pathFolder = $this->extractSeriesFolderFromPath(
                is_string($metadata['Path'] ?? null) ? $metadata['Path'] : null
            );

            if ($pathFolder !== null) {
                $payload['folder_name'] = $pathFolder;
            } else {
                $sanitizedTitle = $this->sanitizePathSegment((string) $item->title);
                $payload['folder_name'] = $item->year
                    ? "{$sanitizedTitle} ({$item->year})"
                    : $sanitizedTitle;
            }
        }

        return $payload;
    }

    /**
     * Fusiona los archivos reales en R2 con los episodios indexados en Jellyfin en una lista
     * individual por archivo/episodio, detectando duplicados (ej. dos archivos para S01E02).
     *
     * @param  list<array{path: string, filename: string, season: ?int, episode: ?int, code: ?string, size: int}>  $r2Episodes
     * @param  list<array{jellyfin_item_id: string, title: string, season: int, episode: int, path: ?string}>  $jellyfinEpisodes
     * @return list<array{
     *     key: string,
     *     r2_path: ?string,
     *     filename: string,
     *     size: ?int,
     *     jellyfin_item_id: ?string,
     *     title: string,
     *     season: ?int,
     *     episode: ?int,
     *     code: ?string,
     *     indexed_in_jellyfin: bool,
     *     exists_in_r2: bool,
     *     is_duplicate: bool
     * }>
     */
    protected function buildManagedEpisodesList(array $r2Episodes, array $jellyfinEpisodes): array
    {
        $jfByRelativePath = [];
        $jfByFilename = [];
        $matchedJfIds = [];

        foreach ($jellyfinEpisodes as $jfEp) {
            $relPath = $this->extractShowsRelativePath($jfEp['path'] ?? null);
            if ($relPath !== null) {
                $jfByRelativePath[mb_strtolower($relPath)] = $jfEp;
                $jfByFilename[mb_strtolower(basename($relPath))][] = $jfEp;
            }
        }

        $managed = [];

        foreach ($r2Episodes as $r2Ep) {
            $pathKey = mb_strtolower($r2Ep['path']);
            $fileKey = mb_strtolower($r2Ep['filename']);
            $matchedJf = null;

            if (isset($jfByRelativePath[$pathKey])) {
                $matchedJf = $jfByRelativePath[$pathKey];
            } elseif (! empty($jfByFilename[$fileKey])) {
                foreach ($jfByFilename[$fileKey] as $candidate) {
                    if (! isset($matchedJfIds[$candidate['jellyfin_item_id']])) {
                        $matchedJf = $candidate;
                        break;
                    }
                }
            }

            if ($matchedJf !== null) {
                $matchedJfIds[$matchedJf['jellyfin_item_id']] = true;
            }

            $season = $matchedJf !== null ? $matchedJf['season'] : $r2Ep['season'];
            $episode = $matchedJf !== null ? $matchedJf['episode'] : $r2Ep['episode'];
            $code = ($season !== null && $episode !== null)
                ? sprintf('S%02dE%02d', $season, $episode)
                : $r2Ep['code'];

            $managed[] = [
                'key' => 'r2:'.$r2Ep['path'],
                'r2_path' => $r2Ep['path'],
                'filename' => $r2Ep['filename'],
                'size' => $r2Ep['size'],
                'jellyfin_item_id' => $matchedJf['jellyfin_item_id'] ?? null,
                'title' => $matchedJf['title'] ?? pathinfo($r2Ep['filename'], PATHINFO_FILENAME),
                'season' => $season,
                'episode' => $episode,
                'code' => $code,
                'indexed_in_jellyfin' => $matchedJf !== null,
                'exists_in_r2' => true,
                'is_duplicate' => false,
            ];
        }

        foreach ($jellyfinEpisodes as $jfEp) {
            if (isset($matchedJfIds[$jfEp['jellyfin_item_id']])) {
                continue;
            }

            $relPath = $this->extractShowsRelativePath($jfEp['path'] ?? null);
            $code = sprintf('S%02dE%02d', $jfEp['season'], $jfEp['episode']);

            $managed[] = [
                'key' => 'jf:'.$jfEp['jellyfin_item_id'],
                'r2_path' => $relPath,
                'filename' => $relPath !== null ? basename($relPath) : $jfEp['title'],
                'size' => null,
                'jellyfin_item_id' => $jfEp['jellyfin_item_id'],
                'title' => $jfEp['title'],
                'season' => $jfEp['season'],
                'episode' => $jfEp['episode'],
                'code' => $code,
                'indexed_in_jellyfin' => true,
                'exists_in_r2' => false,
                'is_duplicate' => false,
            ];
        }

        $codeCounts = [];
        foreach ($managed as $item) {
            if ($item['code'] !== null) {
                $codeCounts[$item['code']] = ($codeCounts[$item['code']] ?? 0) + 1;
            }
        }

        foreach ($managed as &$item) {
            if ($item['code'] !== null && ($codeCounts[$item['code']] ?? 0) > 1) {
                $item['is_duplicate'] = true;
            }
        }
        unset($item);

        usort($managed, static function (array $a, array $b): int {
            $seasonCmp = ($a['season'] ?? 999) <=> ($b['season'] ?? 999);
            if ($seasonCmp !== 0) {
                return $seasonCmp;
            }

            $epCmp = ($a['episode'] ?? 999) <=> ($b['episode'] ?? 999);
            if ($epCmp !== 0) {
                return $epCmp;
            }

            return strcasecmp($a['filename'], $b['filename']);
        });

        return $managed;
    }

    /**
     * Extrae la ruta relativa shows/... desde una ruta absoluta reportada por Jellyfin.
     */
    protected function extractShowsRelativePath(?string $path): ?string
    {
        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($path));
        if (preg_match('#(?:^|/)(shows/.+)$#i', $normalized, $matches) === 1) {
            return ltrim($matches[1], '/');
        }

        return null;
    }

    /**
     * Valida y normaliza una ruta de archivo dentro de shows/ en Cloudflare R2.
     */
    protected function normalizeShowsR2Path(string $path): ?string
    {
        $normalized = ltrim(str_replace('\\', '/', trim($path)), '/');

        if ($normalized === '' || str_contains($normalized, '..') || str_contains($normalized, "\0")) {
            return null;
        }

        if (! str_starts_with($normalized, 'shows/') || str_ends_with($normalized, '/')) {
            return null;
        }

        return $normalized;
    }

    /**
     * Verifica si un objeto ya existe en Cloudflare R2.
     */
    protected function r2ObjectExists(string $key): bool
    {
        $disk = Storage::disk('r2');

        if (! method_exists($disk, 'getClient')) {
            return $disk->exists($key);
        }

        if (app()->environment('testing')) {
            return false;
        }

        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        /** @var S3Client $s3Client */
        $s3Client = $disk->getClient();

        return $s3Client->doesObjectExistV2($bucket, $key);
    }

    /**
     * Mueve (copia + elimina) un archivo dentro de Cloudflare R2 sin consumir ancho de banda del VPS.
     */
    protected function moveR2Object(string $oldKey, string $newKey): void
    {
        $disk = Storage::disk('r2');

        if (! method_exists($disk, 'getClient')) {
            $disk->move($oldKey, $newKey);

            return;
        }

        if (app()->environment('testing')) {
            return;
        }

        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');
        $encodedSourceKey = implode('/', array_map('rawurlencode', explode('/', $oldKey)));

        /** @var S3Client $s3Client */
        $s3Client = $disk->getClient();

        $s3Client->copyObject([
            'Bucket' => $bucket,
            'Key' => $newKey,
            'CopySource' => "{$bucket}/{$encodedSourceKey}",
        ]);

        $s3Client->deleteObject([
            'Bucket' => $bucket,
            'Key' => $oldKey,
        ]);
    }

    /**
     * Elimina un archivo en Cloudflare R2.
     */
    protected function deleteR2Object(string $key): void
    {
        $disk = Storage::disk('r2');

        if (! method_exists($disk, 'getClient')) {
            $disk->delete($key);

            return;
        }

        if (app()->environment('testing')) {
            return;
        }

        $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

        /** @var S3Client $s3Client */
        $s3Client = $disk->getClient();

        $s3Client->deleteObject([
            'Bucket' => $bucket,
            'Key' => $key,
        ]);
    }

    /**
     * Busca subtítulos acompañantes (.srt, .vtt, .ass, .ssa) en R2 con el mismo prefijo base del video.
     *
     * @return list<string>
     */
    protected function findCompanionSubtitlePaths(string $videoPath): array
    {
        $subtitleExtensions = ['srt', 'vtt', 'ass', 'ssa'];
        $baseNoExt = preg_replace('/\.[^.]+$/', '', $videoPath);
        if (! is_string($baseNoExt) || $baseNoExt === '') {
            return [];
        }

        $prefix = $baseNoExt.'.';
        $matches = [];

        try {
            $disk = Storage::disk('r2');

            if (! method_exists($disk, 'getClient')) {
                $dir = dirname($videoPath);
                foreach ($disk->files($dir) as $filePath) {
                    $normalized = str_replace('\\', '/', $filePath);
                    $ext = strtolower(pathinfo($normalized, PATHINFO_EXTENSION));
                    if (str_starts_with($normalized, $prefix) && in_array($ext, $subtitleExtensions, true)) {
                        $matches[] = $normalized;
                    }
                }

                return $matches;
            }

            if (app()->environment('testing')
                || empty(config('filesystems.disks.r2.endpoint'))
                || empty(config('filesystems.disks.r2.key'))
            ) {
                return [];
            }

            $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

            /** @var S3Client $s3Client */
            $s3Client = $disk->getClient();

            $result = $s3Client->listObjectsV2([
                'Bucket' => $bucket,
                'Prefix' => $prefix,
                '@http' => [
                    'connect_timeout' => 3,
                    'timeout' => 5,
                ],
            ]);

            foreach (($result['Contents'] ?? []) as $obj) {
                $key = (string) ($obj['Key'] ?? '');
                $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
                if ($key !== '' && in_array($ext, $subtitleExtensions, true)) {
                    $matches[] = $key;
                }
            }
        } catch (\Throwable $e) {
            Log::warning("[AdminMediaUpload] No se pudieron buscar subtítulos acompañantes para {$videoPath}: {$e->getMessage()}");
        }

        return $matches;
    }

    /**
     * Sanitiza un segmento de ruta eliminando caracteres inválidos y secuencias de traversal.
     */
    protected function sanitizePathSegment(string $value): string
    {
        $cleaned = (string) preg_replace('/[\/\\\\:*?"<>|]/', '', trim($value));
        $cleaned = str_replace('..', '', $cleaned);

        return trim($cleaned);
    }

    /**
     * Deducción de MIME type para videos modernos, formatos heredados y subtítulos comunes.
     */
    protected function detectMimeType(string $extension): string
    {
        return match (strtolower($extension)) {
            'mkv' => 'video/x-matroska',
            'mp4', 'm4v' => 'video/mp4',
            'webm' => 'video/webm',
            'avi', 'divx' => 'video/x-msvideo',
            'mov' => 'video/quicktime',
            'wmv' => 'video/x-ms-wmv',
            'flv' => 'video/x-flv',
            'mpg', 'mpeg' => 'video/mpeg',
            'ts', 'm2ts' => 'video/mp2t',
            '3gp' => 'video/3gpp',
            'ogv' => 'video/ogg',
            'srt' => 'application/x-subrip',
            'vtt' => 'text/vtt',
            'ass', 'ssa' => 'text/plain',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }
}
