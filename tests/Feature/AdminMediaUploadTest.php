<?php

namespace Tests\Feature;

use App\Models\MediaCatalog;
use App\Models\User;
use Database\Seeders\InitialAdminAndProfilesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMediaUploadTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialAdminAndProfilesSeeder::class);
        $this->user = User::where('email', 'admin@videotv.app')->firstOrFail();
    }

    public function test_generates_presigned_upload_url_for_movie_following_jellyfin_structure(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'movie',
            'title' => 'Inception',
            'year' => 2010,
            'filename' => 'Inception.mkv',
            'content_type' => 'video/x-matroska',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('method', 'PUT')
            ->assertJsonPath('target_path', 'movies/Inception (2010)/Inception (2010).mkv')
            ->assertJsonPath('jellyfin_spec.library', 'movies')
            ->assertJsonPath('jellyfin_spec.folder', 'Inception (2010)')
            ->assertJsonPath('jellyfin_spec.file', 'Inception (2010).mkv');

        $this->assertNotEmpty($response->json('upload_url'));
    }

    public function test_generates_presigned_upload_url_for_series_episode_following_jellyfin_structure(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'show',
            'title' => 'Breaking Bad',
            'year' => 2008,
            'season' => 1,
            'episode' => 1,
            'episode_title' => 'Pilot',
            'filename' => 'raw_episode.mkv',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('method', 'PUT')
            ->assertJsonPath('target_path', 'shows/Breaking Bad (2008)/Season 01/Breaking Bad - S01E01 - Pilot.mkv')
            ->assertJsonPath('jellyfin_spec.library', 'shows')
            ->assertJsonPath('jellyfin_spec.folder', 'Breaking Bad (2008)')
            ->assertJsonPath('jellyfin_spec.file', 'Breaking Bad - S01E01 - Pilot.mkv');
    }

    public function test_notifies_upload_complete_and_triggers_jellyfin_library_refresh(): void
    {
        Http::fake([
            '*/Library/Refresh*' => Http::response([], 204),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/admin/media/notify-upload-complete', [
            'target_path' => 'movies/Inception (2010)/Inception (2010).mkv',
            'title' => 'Inception',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('jellyfin_refresh_dispatched', true);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), '/Library/Refresh');
        });
    }

    public function test_sanitizes_invalid_path_characters_in_movie_title(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'movie',
            'title' => 'Spider-Man: No Way/Home?',
            'year' => 2021,
            'filename' => 'spider.mkv',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('target_path', 'movies/Spider-Man No WayHome (2021)/Spider-Man No WayHome (2021).mkv');
    }

    public function test_rejects_non_admin_user_for_media_upload_endpoints(): void
    {
        $regularUser = User::factory()->create(['is_admin' => false]);

        $this->actingAs($regularUser)
            ->postJson('/api/admin/media/presigned-upload-url', [
                'type' => 'movie',
                'title' => 'Inception',
                'year' => 2010,
                'filename' => 'Inception.mkv',
            ])
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->postJson('/api/admin/media/notify-upload-complete', [
                'target_path' => 'movies/Inception (2010)/Inception (2010).mkv',
            ])
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->getJson('/api/admin/media/catalog')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->postJson('/api/admin/media/sync-catalog')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->getJson('/api/admin/media/series')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->getJson('/api/admin/media/series/episodes?folder_name=Breaking+Bad+%282008%29')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->patchJson('/api/admin/media/series/episodes', [
                'r2_path' => 'shows/Breaking Bad (2008)/Season 01/Breaking Bad - S01E01.mp4',
                'folder_name' => 'Breaking Bad (2008)',
                'series_title' => 'Breaking Bad',
                'season' => 1,
                'episode' => 2,
            ])
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->deleteJson('/api/admin/media/series/episodes', [
                'r2_path' => 'shows/Breaking Bad (2008)/Season 01/Breaking Bad - S01E01.mp4',
            ])
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->postJson('/api/admin/media/series', [
                'title' => 'Breaking Bad',
                'year' => 2008,
            ])
            ->assertStatus(403);
    }

    public function test_generates_presigned_upload_url_for_subtitle_with_language_code(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'movie',
            'title' => 'Dias de Santiago',
            'year' => 2004,
            'filename' => 'subtitle.srt',
            'subtitle_language' => 'es',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('target_path', 'movies/Dias de Santiago (2004)/Dias de Santiago (2004).es.srt');
    }

    public function test_admin_can_list_sync_and_delete_catalog_items(): void
    {
        Http::fake([
            '*/Library/Refresh*' => Http::response([], 204),
            '*/Items*' => Http::response([
                'TotalRecordCount' => 1,
                'Items' => [
                    [
                        'Id' => 'd8a5c1e7c3d109f4619293b36bcbf1d2',
                        'Name' => 'Días de Santiago',
                        'Overview' => 'Película peruana dirigida por Josué Méndez.',
                        'ProductionYear' => 2004,
                        'OfficialRating' => 'PE-14',
                        'Genres' => ['Drama'],
                        'Type' => 'Movie',
                        'MediaSources' => [],
                    ],
                ],
            ], 200),
        ]);

        $syncResponse = $this->actingAs($this->user)->postJson('/api/admin/media/sync-catalog', [
            'refresh_jellyfin' => true,
        ]);

        $syncResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('jellyfin_refresh_dispatched', true);

        $this->actingAs($this->user)
            ->getJson('/api/admin/media/catalog')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->actingAs($this->user)
            ->deleteJson('/api/admin/media/catalog/d8a5c1e7c3d109f4619293b36bcbf1d2')
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseMissing('media_catalog', [
            'jellyfin_item_id' => 'd8a5c1e7c3d109f4619293b36bcbf1d2',
        ]);
    }

    public function test_multipart_upload_lifecycle_supports_large_4k_files_and_legacy_avi_mime(): void
    {
        Http::fake([
            '*/Library/Refresh*' => Http::response([], 204),
        ]);

        // 12 GB 4K movie upload via multipart endpoints
        $initResponse = $this->actingAs($this->user)->postJson('/api/admin/media/multipart/initiate', [
            'type' => 'movie',
            'title' => 'Dune Part Two',
            'year' => 2024,
            'filename' => 'dune_4k.mkv',
            'file_size' => 12 * 1024 * 1024 * 1024,
        ]);

        $initResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('target_path', 'movies/Dune Part Two (2024)/Dune Part Two (2024).mkv');

        $uploadId = (string) $initResponse->json('upload_id');
        $targetPath = (string) $initResponse->json('target_path');
        $this->assertNotEmpty($uploadId);
        $this->assertGreaterThan(1, (int) $initResponse->json('parts_count'));

        $partResponse = $this->actingAs($this->user)->postJson('/api/admin/media/multipart/presign-part', [
            'target_path' => $targetPath,
            'upload_id' => $uploadId,
            'part_number' => 1,
        ]);

        $partResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('part_number', 1);
        $this->assertNotEmpty($partResponse->json('upload_url'));

        $completeResponse = $this->actingAs($this->user)->postJson('/api/admin/media/multipart/complete', [
            'target_path' => $targetPath,
            'upload_id' => $uploadId,
            'title' => 'Dune Part Two',
            'parts' => [
                ['part_number' => 1, 'etag' => '"etag-part-1"'],
            ],
        ]);

        $completeResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('parts_completed', 1)
            ->assertJsonPath('jellyfin_refresh_dispatched', true);

        $abortResponse = $this->actingAs($this->user)->postJson('/api/admin/media/multipart/abort', [
            'target_path' => $targetPath,
            'upload_id' => $uploadId,
        ]);

        $abortResponse->assertStatus(200)
            ->assertJsonPath('status', 'success');

        // Legacy AVI MIME detection
        $aviResponse = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'show',
            'title' => 'The Mask The Animated Series',
            'year' => 1995,
            'season' => 1,
            'episode' => 1,
            'episode_title' => 'The Terrible Twos',
            'filename' => 'mask_1x01.avi',
        ]);

        $aviResponse->assertStatus(200)
            ->assertJsonPath('headers.Content-Type', 'video/x-msvideo')
            ->assertJsonPath('target_path', 'shows/The Mask The Animated Series (1995)/Season 01/The Mask The Animated Series - S01E01 - The Terrible Twos.avi');
    }

    public function test_admin_can_list_available_series_merged_from_catalog_and_r2_and_create_new_series(): void
    {
        MediaCatalog::query()->delete();
        Storage::fake('r2');
        Storage::disk('r2')->makeDirectory('shows/Breaking Bad (2008)');
        Storage::disk('r2')->makeDirectory('shows/Dark (2017)');

        MediaCatalog::create([
            'jellyfin_item_id' => '11111111111111111111111111111111',
            'title' => 'Breaking Bad',
            'year' => 2008,
            'type' => 'Series',
            'is_adult' => false,
            'metadata' => [
                'Path' => '/mnt/media/shows/Breaking Bad (2008)',
                'PrimaryImageUrl' => 'https://jellyfin.local/Items/1111/Images/Primary',
            ],
            'synced_at' => now(),
        ]);

        MediaCatalog::create([
            'jellyfin_item_id' => '22222222222222222222222222222222',
            'title' => 'Inception',
            'year' => 2010,
            'type' => 'Movie',
            'is_adult' => false,
            'metadata' => [],
            'synced_at' => now(),
        ]);

        // Listar series disponibles (fusiona catálogo PostgreSQL + carpetas en R2 y excluye películas)
        $listResponse = $this->actingAs($this->user)->getJson('/api/admin/media/series');

        $listResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'Breaking Bad')
            ->assertJsonPath('data.0.folder_name', 'Breaking Bad (2008)')
            ->assertJsonPath('data.0.source', 'catalog+r2')
            ->assertJsonPath('data.1.title', 'Dark')
            ->assertJsonPath('data.1.year', 2017)
            ->assertJsonPath('data.1.source', 'r2');

        // Crear una nueva serie que aún no existe
        $createResponse = $this->actingAs($this->user)->postJson('/api/admin/media/series', [
            'title' => 'Better Call Saul',
            'year' => 2015,
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('already_exists', false)
            ->assertJsonPath('data.title', 'Better Call Saul')
            ->assertJsonPath('data.year', 2015)
            ->assertJsonPath('data.folder_name', 'Better Call Saul (2015)');

        $this->assertTrue(Storage::disk('r2')->exists('shows/Better Call Saul (2015)'));

        // Reintentar crear la misma serie devuelve la existente sin duplicar
        $duplicateResponse = $this->actingAs($this->user)->postJson('/api/admin/media/series', [
            'title' => 'better call saul',
            'year' => 2015,
        ]);

        $duplicateResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('already_exists', true)
            ->assertJsonPath('data.folder_name', 'Better Call Saul (2015)');

        // Subir episodio usando series_folder existente conserva la carpeta exacta
        $presignResponse = $this->actingAs($this->user)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'show',
            'title' => 'Dragon Ball Z',
            'year' => 1989,
            'series_folder' => 'Dragon Ball Z',
            'season' => 1,
            'episode' => 2,
            'episode_title' => 'El hermano de Goku',
            'filename' => 'ep02.mp4',
        ]);

        $presignResponse->assertStatus(200)
            ->assertJsonPath('target_path', 'shows/Dragon Ball Z/Season 01/Dragon Ball Z - S01E02 - El hermano de Goku.mp4')
            ->assertJsonPath('jellyfin_spec.folder', 'Dragon Ball Z');
    }

    public function test_admin_can_inspect_series_episodes_comparing_r2_files_and_jellyfin_and_trigger_series_refresh(): void
    {
        Storage::fake('r2');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E01.mp4', 'video-ep-1');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4', 'video-ep-2');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.es.srt', 'subtitle');

        $seriesId = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

        Http::fake([
            "*/Shows/{$seriesId}/Episodes*" => Http::response([
                'Items' => [
                    [
                        'Id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
                        'Name' => 'Episodio 1',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 1,
                        'Path' => '/media/shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E01.mp4',
                    ],
                ],
            ], 200),
            "*/Items/{$seriesId}/Refresh*" => Http::response([], 204),
            '*/Library/Refresh*' => Http::response([], 204),
        ]);

        $response = $this->actingAs($this->user)->getJson('/api/admin/media/series/episodes?'.http_build_query([
            'folder_name' => 'Los Tres Chiflados (2026)',
            'jellyfin_item_id' => $seriesId,
        ]));

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data.r2_episodes')
            ->assertJsonCount(1, 'data.jellyfin_episodes')
            ->assertJsonCount(1, 'data.pending_r2_episodes')
            ->assertJsonPath('data.pending_r2_episodes.0.code', 'S01E02')
            ->assertJsonPath('data.next_season', 1)
            ->assertJsonPath('data.next_episode', 3);

        $notifyResponse = $this->actingAs($this->user)->postJson('/api/admin/media/notify-upload-complete', [
            'target_path' => 'shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4',
            'title' => 'Los Tres Chiflados',
            'series_item_id' => $seriesId,
        ]);

        $notifyResponse->assertStatus(200)
            ->assertJsonPath('jellyfin_refresh_dispatched', true)
            ->assertJsonPath('series_refresh_dispatched', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), "/Items/{$seriesId}/Refresh"));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/Library/Refresh'));
    }

    public function test_admin_can_detect_duplicate_episodes_and_rename_or_delete_individual_episodes_in_r2(): void
    {
        Storage::fake('r2');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E01.mp4', 'ep1');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4', 'ep2-mp4');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mkv', 'ep2-mkv');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mkv.es.srt', 'ignore');
        Storage::disk('r2')->put('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.es.srt', 'sub-ep2');

        $seriesId = 'cccccccccccccccccccccccccccccccc';

        Http::fake([
            "*/Shows/{$seriesId}/Episodes*" => Http::response([
                'Items' => [
                    [
                        'Id' => 'ep111111111111111111111111111111',
                        'Name' => 'Episodio 1',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 1,
                        'Path' => '/media/shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E01.mp4',
                    ],
                    [
                        'Id' => 'ep222222222222222222222222222221',
                        'Name' => 'Episodio 2',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 2,
                        'Path' => '/media/shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4',
                    ],
                    [
                        'Id' => 'ep222222222222222222222222222222',
                        'Name' => 'Episodio 2',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 2,
                        'Path' => '/media/shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mkv',
                    ],
                ],
            ], 200),
            "*/Items/{$seriesId}/Refresh*" => Http::response([], 204),
            '*/Library/Refresh*' => Http::response([], 204),
        ]);

        // 1. Verificar que ambos S01E02 aparecen por separado y marcados como duplicados
        $listResponse = $this->actingAs($this->user)->getJson('/api/admin/media/series/episodes?'.http_build_query([
            'folder_name' => 'Los Tres Chiflados (2026)',
            'jellyfin_item_id' => $seriesId,
        ]));

        $listResponse->assertStatus(200)
            ->assertJsonCount(3, 'data.managed_episodes')
            ->assertJsonPath('data.managed_episodes.0.is_duplicate', false)
            ->assertJsonPath('data.managed_episodes.1.is_duplicate', true)
            ->assertJsonPath('data.managed_episodes.2.is_duplicate', true);

        // 2. Renumerar el duplicado .mkv a S01E04 con título personalizado
        $renameResponse = $this->actingAs($this->user)->patchJson('/api/admin/media/series/episodes', [
            'r2_path' => 'shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mkv',
            'folder_name' => 'Los Tres Chiflados (2026)',
            'series_title' => 'Los Tres Chiflados',
            'season' => 1,
            'episode' => 4,
            'episode_title' => 'Especial',
            'series_item_id' => $seriesId,
        ]);

        $renameResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('new_path', 'shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E04 - Especial.mkv')
            ->assertJsonPath('jellyfin_refresh_dispatched', true);

        $this->assertFalse(Storage::disk('r2')->exists('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mkv'));
        $this->assertTrue(Storage::disk('r2')->exists('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E04 - Especial.mkv'));

        // 3. Eliminar el S01E02.mp4 y confirmar que borra el video + subtítulo acompañante .es.srt
        $deleteResponse = $this->actingAs($this->user)->deleteJson('/api/admin/media/series/episodes', [
            'r2_path' => 'shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4',
            'series_item_id' => $seriesId,
        ]);

        $deleteResponse->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('jellyfin_refresh_dispatched', true);

        $this->assertFalse(Storage::disk('r2')->exists('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.mp4'));
        $this->assertFalse(Storage::disk('r2')->exists('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E02.es.srt'));
        $this->assertTrue(Storage::disk('r2')->exists('shows/Los Tres Chiflados (2026)/Season 01/Los Tres Chiflados - S01E01.mp4'));

        // 4. Rechazar rutas inválidas fuera de shows/ o con traversal
        $this->actingAs($this->user)
            ->deleteJson('/api/admin/media/series/episodes', [
                'r2_path' => 'movies/Inception (2010)/Inception (2010).mkv',
            ])
            ->assertStatus(422);

        $this->actingAs($this->user)
            ->deleteJson('/api/admin/media/series/episodes', [
                'r2_path' => 'shows/../movies/Inception.mkv',
            ])
            ->assertStatus(422);
    }
}
