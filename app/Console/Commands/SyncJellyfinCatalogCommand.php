<?php

namespace App\Console\Commands;

use App\Models\MediaCatalog;
use App\Services\JellyfinClientService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncJellyfinCatalogCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'videotv:sync-catalog 
                            {--type= : Filtrar sincronización por tipo (Movie, Series)}
                            {--limit= : Límite de elementos a sincronizar}
                            {--force : Forzar actualización completa de metadatos}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sincroniza películas y series desde Jellyfin Server hacia la tabla media_catalog en PostgreSQL usando upsert';

    public function handle(JellyfinClientService $jellyfin): int
    {
        $this->info('🚀 Iniciando sincronización de catálogo desde Jellyfin Server...');

        $typeFilter = $this->option('type');
        $limit = $this->option('limit') ? (int) $this->option('limit') : null;
        $force = (bool) $this->option('force');

        $params = [
            'Recursive' => 'true',
            'Fields' => 'Overview,Genres,Studios,MediaSources,Path,DateCreated,Taglines,PrimaryImageAspectRatio',
        ];

        if ($force) {
            $this->comment('🔁 Modo --force activo: se sobrescribirán todos los metadatos existentes.');
        }

        if ($typeFilter) {
            $normalizedType = ucfirst(strtolower($typeFilter));
            if (! in_array($normalizedType, ['Movie', 'Series'])) {
                $this->error("❌ Tipo inválido: '{$typeFilter}'. Use 'Movie' o 'Series'.");

                return self::FAILURE;
            }
            $params['IncludeItemTypes'] = $normalizedType;
        } else {
            $params['IncludeItemTypes'] = 'Movie,Series';
        }

        if ($limit) {
            $params['Limit'] = $limit;
        }

        try {
            $this->comment('📡 Consultando ítems en Jellyfin API...');
            $response = $jellyfin->getItems($params);
            $items = $response['Items'] ?? [];
            $totalCount = $response['TotalRecordCount'] ?? count($items);

            $this->info("✨ Se encontraron {$totalCount} elementos en Jellyfin.");

            if (empty($items)) {
                $this->warn('⚠️ No se encontraron elementos en Jellyfin para sincronizar.');

                return self::SUCCESS;
            }

            $bar = $this->output->createProgressBar(count($items));
            $bar->start();

            $recordsToUpsert = [];
            $now = now();
            $existingAdultIds = MediaCatalog::where('is_adult', true)
                ->pluck('jellyfin_item_id')
                ->flip();

            foreach ($items as $item) {
                $itemId = $item['Id'] ?? null;
                if (! $itemId) {
                    $bar->advance();

                    continue;
                }

                $itemType = $item['Type'] ?? 'Movie';
                $genres = is_array($item['Genres'] ?? null) ? $item['Genres'] : [];
                $year = $item['ProductionYear'] ?? null;
                $officialRating = $item['OfficialRating'] ?? null;
                $communityRating = $item['CommunityRating'] ?? null;
                $rating = ($officialRating !== null && $officialRating !== '')
                    ? (string) $officialRating
                    : ($communityRating !== null && $communityRating !== '' ? (string) $communityRating : null);
                $isAdult = $existingAdultIds->has($itemId)
                    || $this->detectAdultContent($item['Path'] ?? null, $officialRating, $genres);

                $metadata = [
                    'RunTimeTicks' => $item['RunTimeTicks'] ?? null,
                    'CommunityRating' => $communityRating,
                    'OfficialRating' => $officialRating,
                    'Studios' => $item['Studios'] ?? [],
                    'Taglines' => $item['Taglines'] ?? [],
                    'Path' => $item['Path'] ?? null,
                    'DateCreated' => $item['DateCreated'] ?? null,
                    'PrimaryImageUrl' => $jellyfin->getPrimaryImageUrl($itemId),
                    'BackdropImageUrl' => $jellyfin->getBackdropImageUrl($itemId),
                    'MediaSources' => array_map(function ($source) {
                        return [
                            'Id' => $source['Id'] ?? null,
                            'Container' => $source['Container'] ?? null,
                            'Bitrate' => $source['Bitrate'] ?? null,
                            'MediaStreams' => array_map(function ($stream) {
                                return [
                                    'Type' => $stream['Type'] ?? null,
                                    'Codec' => $stream['Codec'] ?? null,
                                    'Language' => $stream['Language'] ?? null,
                                    'DisplayTitle' => $stream['DisplayTitle'] ?? null,
                                    'IsDefault' => $stream['IsDefault'] ?? false,
                                    'Index' => $stream['Index'] ?? null,
                                    'Width' => $stream['Width'] ?? null,
                                    'Height' => $stream['Height'] ?? null,
                                    'BitRate' => $stream['BitRate'] ?? null,
                                    'BitDepth' => $stream['BitDepth'] ?? null,
                                    'VideoRange' => $stream['VideoRange'] ?? null,
                                    'IsInterlaced' => $stream['IsInterlaced'] ?? false,
                                    'Channels' => $stream['Channels'] ?? null,
                                ];
                            }, is_array($source['MediaStreams'] ?? null) ? $source['MediaStreams'] : []),
                        ];
                    }, is_array($item['MediaSources'] ?? null) ? $item['MediaSources'] : []),
                ];

                $recordsToUpsert[] = [
                    'jellyfin_item_id' => $itemId,
                    'title' => $item['Name'] ?? 'Sin título',
                    'overview' => $item['Overview'] ?? null,
                    'year' => $year,
                    'rating' => $rating,
                    'genres' => json_encode($genres),
                    'type' => $itemType,
                    'is_adult' => $isAdult,
                    'metadata' => json_encode($metadata),
                    'synced_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $bar->advance();
            }

            $bar->finish();
            $this->newLine();

            // Realizar upsert en lotes de 100 para optimizar rendimiento en PostgreSQL
            $chunks = array_chunk($recordsToUpsert, 100);
            foreach ($chunks as $chunk) {
                MediaCatalog::upsert(
                    $chunk,
                    ['jellyfin_item_id'],
                    ['title', 'overview', 'year', 'rating', 'genres', 'type', 'is_adult', 'metadata', 'synced_at', 'updated_at']
                );
            }

            $this->info('✅ ¡Sincronización completada! '.count($recordsToUpsert).' registros actualizados o insertados en media_catalog.');

            // Mostrar resumen estadístico
            $moviesCount = MediaCatalog::where('type', 'Movie')->count();
            $seriesCount = MediaCatalog::where('type', 'Series')->count();

            $this->table(
                ['Tipo de Contenido', 'Total en Catálogo Local'],
                [
                    ['Películas (Movie)', $moviesCount],
                    ['Series (Series)', $seriesCount],
                    ['Total', $moviesCount + $seriesCount],
                ]
            );

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('❌ Ocurrió un error al sincronizar con Jellyfin: '.$e->getMessage());
            Log::error("[SyncJellyfinCatalog] Error de sincronización: {$e->getMessage()}", [
                'trace' => $e->getTraceAsString(),
            ]);

            return self::FAILURE;
        }
    }

    /**
     * Detecta si un ítem de Jellyfin corresponde al catálogo de adultos (+18)
     * por ruta de carpeta (adult/, adultos/, xxx/, 18+), clasificación oficial o género.
     *
     * @param  list<string>  $genres
     */
    protected function detectAdultContent(?string $path, mixed $officialRating, array $genres): bool
    {
        if (is_string($path) && preg_match('#(^|[\\\\/])(adult|adultos|xxx|18\+)([\\\\/]|$)#i', $path) === 1) {
            return true;
        }

        if (is_string($officialRating) && in_array(strtoupper(trim($officialRating)), ['NC-17', 'X', 'XXX', '18+', '+18', 'ADULT', 'ADULTOS'], true)) {
            return true;
        }

        foreach ($genres as $genre) {
            if (is_string($genre) && preg_match('/^(adult|adultos|erotic|er[oó]tico|xxx|18\+|\+18)$/i', trim($genre)) === 1) {
                return true;
            }
        }

        return false;
    }
}
