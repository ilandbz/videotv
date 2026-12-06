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

        $rawType = strtolower($validated['type']);
        $normalizedType = match ($rawType) {
            'series', 'show' => 'show',
            'adult' => 'adult',
            default => 'movie',
        };

        // Sanitizar título eliminando caracteres no válidos para rutas de archivos
        $sanitizedTitle = (string) preg_replace('/[\/\\\\:*?"<>|]/', '', trim($validated['title']));
        $year = $validated['year'];
        $extension = strtolower(pathinfo($validated['filename'], PATHINFO_EXTENSION) ?: 'mkv');
        $contentType = $validated['content_type'] ?? $this->detectMimeType($extension);
        $expiresMinutes = (int) ($validated['expires_in_minutes'] ?? 30);
        $isSubtitle = in_array($extension, ['srt', 'vtt'], true);
        $subtitleSuffix = $isSubtitle && ! empty($validated['subtitle_language'])
            ? '.'.strtolower($validated['subtitle_language'])
            : '';

        // Construir la ruta de destino según las especificaciones de Jellyfin y Rclone
        if ($normalizedType === 'movie' || $normalizedType === 'adult') {
            $libraryPrefix = $normalizedType === 'adult' ? 'adult' : 'movies';
            // Estructura: movies|adult/Nombre (Año)/Nombre (Año).ext (o Nombre (Año).es.srt)
            $folderName = "{$sanitizedTitle} ({$year})";
            if ($isSubtitle) {
                $finalFileName = "{$folderName}{$subtitleSuffix}.{$extension}";
            } else {
                $cleanFileName = pathinfo($validated['filename'], PATHINFO_FILENAME);
                $finalFileName = Str::contains($cleanFileName, "({$year})")
                    ? "{$cleanFileName}.{$extension}"
                    : "{$folderName}.{$extension}";
            }

            $targetPath = "{$libraryPrefix}/{$folderName}/{$finalFileName}";
        } else {
            // Estructura: shows/Nombre (Año)/Season 01/Nombre - S01E01 - Titulo.ext
            $libraryPrefix = 'shows';
            $folderName = "{$sanitizedTitle} ({$year})";
            $seasonNumber = str_pad((string) $validated['season'], 2, '0', STR_PAD_LEFT);
            $episodeNumber = str_pad((string) $validated['episode'], 2, '0', STR_PAD_LEFT);
            $seasonFolder = "Season {$seasonNumber}";

            $epCode = "S{$seasonNumber}E{$episodeNumber}";
            $episodeTitle = ! empty($validated['episode_title']) ? ' - '.trim($validated['episode_title']) : '';
            $finalFileName = "{$sanitizedTitle} - {$epCode}{$episodeTitle}{$subtitleSuffix}.{$extension}";

            $targetPath = "shows/{$folderName}/{$seasonFolder}/{$finalFileName}";
        }

        try {
            $disk = Storage::disk('r2');
            $bucket = config('filesystems.disks.r2.bucket', 'videotv-media');

            // Obtener el cliente S3 subyacente para generar la Presigned URL PUT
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
                'jellyfin_spec' => [
                    'library' => $libraryPrefix,
                    'folder' => $folderName,
                    'file' => $finalFileName,
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error("[PresignedUpload] Error al generar Presigned URL para R2: {$e->getMessage()}");

            if (! app()->environment(['local', 'testing'])) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No se pudo generar la URL prefirmada de carga en Cloudflare R2.',
                ], 503);
            }

            // En entornos locales o de pruebas sin credenciales R2, devolver URL simulada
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
                'jellyfin_spec' => [
                    'library' => $libraryPrefix,
                    'folder' => $folderName,
                    'file' => $finalFileName,
                ],
                'note' => 'Generado en modo de respaldo. Configure CLOUDFLARE_R2_* en .env para producción.',
            ]);
        }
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
     * Deducción de MIME type para videos y subtítulos comunes.
     */
    protected function detectMimeType(string $extension): string
    {
        return match (strtolower($extension)) {
            'mkv' => 'video/x-matroska',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'avi' => 'video/x-msvideo',
            'mov' => 'video/quicktime',
            'srt' => 'application/x-subrip',
            'vtt' => 'text/vtt',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }
}
