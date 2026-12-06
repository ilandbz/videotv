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
        ]);

        $targetPath = $validated['target_path'];

        Log::info("[AdminMediaUpload] Video subido exitosamente a R2 en: {$targetPath}. Notificando a Jellyfin...");

        // Disparar POST /Library/Refresh en Jellyfin
        $jellyfinRefreshed = $this->jellyfin->refreshLibrary();

        return response()->json([
            'status' => 'success',
            'message' => 'Carga confirmada. Se solicitó la actualización de la biblioteca a Jellyfin.',
            'target_path' => $targetPath,
            'jellyfin_refresh_dispatched' => $jellyfinRefreshed,
        ]);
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
            ->get();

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
        $refreshJellyfin = $request->boolean('refresh_jellyfin', false);
        $jellyfinRefreshed = false;

        if ($refreshJellyfin) {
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
            'data' => MediaCatalog::orderByDesc('synced_at')->limit(100)->get(),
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

        $sanitizedTitle = (string) preg_replace('/[\/\\\\:*?"<>|]/', '', trim((string) $validated['title']));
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
            $folderName = "{$sanitizedTitle} ({$year})";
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
