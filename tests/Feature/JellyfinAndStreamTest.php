<?php

namespace Tests\Feature;

use App\Models\MediaCatalog;
use App\Models\Profile;
use App\Models\User;
use App\Models\WatchHistory;
use App\Services\JellyfinClientService;
use Database\Seeders\InitialAdminAndProfilesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JellyfinAndStreamTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Profile $adultProfile;

    protected Profile $kidsProfile;

    protected MediaCatalog $movie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialAdminAndProfilesSeeder::class);

        $this->user = User::where('email', 'admin@videotv.app')->firstOrFail();
        $this->adultProfile = $this->user->profiles()->where('name', 'Principal')->firstOrFail();
        $this->kidsProfile = $this->user->profiles()->where('name', 'Kids')->firstOrFail();
        $this->movie = MediaCatalog::firstOrFail();
    }

    public function test_jellyfin_service_builds_correct_authorization_header(): void
    {
        $service = app(JellyfinClientService::class);
        $header = $service->buildAuthorizationHeader('custom-token-123');

        $this->assertStringStartsWith('MediaBrowser ', $header);
        $this->assertStringContainsString('Client="VideoTV"', $header);
        $this->assertStringContainsString('Device="Web"', $header);
        $this->assertStringContainsString('Version="1.0.0"', $header);
        $this->assertStringContainsString('Token="custom-token-123"', $header);
    }

    public function test_jellyfin_service_generates_image_and_master_playlist_urls(): void
    {
        $service = app(JellyfinClientService::class);
        $primaryUrl = $service->getPrimaryImageUrl('item123');
        $backdropUrl = $service->getBackdropImageUrl('item123');
        $manifestUrl = $service->getMasterPlaylistUrl('item123', ['PlaySessionId' => 'sess_456']);

        $this->assertStringContainsString('/Items/item123/Images/Primary', $primaryUrl);
        $this->assertStringContainsString('/Items/item123/Images/Backdrop', $backdropUrl);
        $this->assertStringContainsString('/Videos/item123/master.m3u8', $manifestUrl);
        $this->assertStringContainsString('PlaySessionId=sess_456', $manifestUrl);
    }

    public function test_sync_catalog_artisan_command_upserts_items(): void
    {
        // Mock Jellyfin HTTP responses
        Http::fake([
            '*/Items*' => Http::response([
                'TotalRecordCount' => 2,
                'Items' => [
                    [
                        'Id' => 'b1b2c3d4e5f67890123456789abcdef1',
                        'Name' => 'Interstellar',
                        'Overview' => 'Un grupo de científicos exploran un agujero de gusano.',
                        'ProductionYear' => 2014,
                        'OfficialRating' => 'PG-13',
                        'Genres' => ['Ciencia Ficción', 'Aventura', 'Drama'],
                        'Type' => 'Movie',
                        'RunTimeTicks' => 101400000000,
                        'MediaSources' => [
                            [
                                'Id' => 'b1b2c3d4e5f67890123456789abcdef1',
                                'Container' => 'mkv',
                                'MediaStreams' => [
                                    ['Type' => 'Audio', 'Codec' => 'aac', 'Language' => 'spa', 'DisplayTitle' => 'Español Latino (5.1)'],
                                    ['Type' => 'Subtitle', 'Codec' => 'subrip', 'Language' => 'spa', 'DisplayTitle' => 'Español'],
                                ],
                            ],
                        ],
                    ],
                    [
                        'Id' => 'c1b2c3d4e5f67890123456789abcdef2',
                        'Name' => 'Stranger Things',
                        'Overview' => 'Un misterio sobrenatural en Hawkins, Indiana.',
                        'ProductionYear' => 2016,
                        'OfficialRating' => 'TV-14',
                        'Genres' => ['Ciencia Ficción', 'Drama', 'Terror'],
                        'Type' => 'Series',
                        'MediaSources' => [],
                    ],
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('videotv:sync-catalog');
        $this->assertEquals(0, $exitCode);

        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'Recursive=true')
                && ! str_contains($request->url(), 'Recursive=1')
                && ! str_contains($request->url(), 'RunTimeTicks')
                && ! str_contains($request->url(), 'OfficialRating')
                && ! str_contains($request->url(), 'CommunityRating');
        });

        // Verificar inserción en PostgreSQL
        $interstellar = MediaCatalog::find('b1b2c3d4e5f67890123456789abcdef1');
        $this->assertNotNull($interstellar);
        $this->assertEquals('Interstellar', $interstellar->title);
        $this->assertEquals('Movie', $interstellar->type);
        $this->assertContains('Ciencia Ficción', $interstellar->genres);

        $series = MediaCatalog::find('c1b2c3d4e5f67890123456789abcdef2');
        $this->assertNotNull($series);
        $this->assertEquals('Stranger Things', $series->title);
        $this->assertEquals('Series', $series->type);
    }

    public function test_sync_catalog_handles_items_without_official_or_community_rating(): void
    {
        Http::fake([
            '*/Items*' => Http::response([
                'TotalRecordCount' => 2,
                'Items' => [
                    [
                        'Id' => 'd1b2c3d4e5f67890123456789abcdef3',
                        'Name' => 'The Mask The Animated Series',
                        'ProductionYear' => 2026,
                        'Type' => 'Series',
                    ],
                    [
                        'Id' => 'e1b2c3d4e5f67890123456789abcdef4',
                        'Name' => 'Indie Film',
                        'ProductionYear' => 2025,
                        'CommunityRating' => 8.1,
                        'Type' => 'Movie',
                    ],
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('videotv:sync-catalog');
        $this->assertEquals(0, $exitCode);

        $unratedSeries = MediaCatalog::find('d1b2c3d4e5f67890123456789abcdef3');
        $this->assertNotNull($unratedSeries);
        $this->assertNull($unratedSeries->rating);
        $this->assertEquals([], $unratedSeries->genres);
        $this->assertNull($unratedSeries->metadata['OfficialRating']);
        $this->assertNull($unratedSeries->metadata['CommunityRating']);

        $communityRatedMovie = MediaCatalog::find('e1b2c3d4e5f67890123456789abcdef4');
        $this->assertNotNull($communityRatedMovie);
        $this->assertEquals('8.1', $communityRatedMovie->rating);
        $this->assertEquals(8.1, $communityRatedMovie->metadata['CommunityRating']);
    }

    public function test_home_endpoint_returns_grouped_catalog_and_respects_profile(): void
    {
        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson('/api/stream/home');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'profile' => ['id', 'name', 'is_kids', 'avatar_url'],
                'data' => [
                    'featured',
                    'continue_watching',
                    'my_list',
                    'movies',
                    'series',
                    'genres',
                ],
            ]);

        $this->assertEquals($this->adultProfile->id, $response->json('profile.id'));
    }

    public function test_show_endpoint_returns_streaming_details_and_hls_url(): void
    {
        Http::fake([
            '*/Items/*/PlaybackInfo*' => Http::response([
                'PlaySessionId' => 'session_test_999',
                'MediaSources' => [
                    [
                        'Id' => $this->movie->jellyfin_item_id,
                        'Container' => 'mp4',
                        'MediaStreams' => [
                            ['Type' => 'Audio', 'Codec' => 'aac', 'Language' => 'es', 'DisplayTitle' => 'Español', 'Index' => 1],
                            ['Type' => 'Subtitle', 'Codec' => 'vtt', 'Language' => 'es', 'DisplayTitle' => 'Subtítulos Español', 'Index' => 2],
                        ],
                    ],
                ],
            ], 200),
            '*/Sessions/Playing*' => Http::response([], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson("/api/stream/{$this->movie->jellyfin_item_id}");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.media.jellyfin_item_id', $this->movie->jellyfin_item_id);

        $stream = $response->json('data.stream');
        $this->assertStringContainsString('master.m3u8', $stream['hls_manifest_url']);
        $this->assertStringContainsString('DeviceId=', $stream['hls_manifest_url']);
        $this->assertStringContainsString('/Videos/'.$this->movie->jellyfin_item_id.'/stream', $stream['direct_stream_url']);
        $this->assertCount(1, $stream['audio_tracks']);
        $this->assertCount(1, $stream['subtitle_tracks']);
    }

    public function test_update_progress_saves_to_database_and_calls_jellyfin(): void
    {
        Http::fake([
            '*/Sessions/Playing/Progress*' => Http::response([], 200),
        ]);

        $payload = [
            'profile_id' => $this->adultProfile->id,
            'jellyfin_item_id' => $this->movie->jellyfin_item_id,
            'position_seconds' => 450,
            'position_ticks' => 4500000000,
            'percentage' => 75.5,
            'completed' => false,
            'is_paused' => false,
            'play_session_id' => 'session_123',
        ];

        $response = $this->actingAs($this->user)
            ->postJson('/api/progress', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.position_seconds', 450)
            ->assertJsonPath('data.percentage', 75.5)
            ->assertJsonPath('data.completed', false);

        // Verificar actualización en la base de datos PostgreSQL
        $history = WatchHistory::where('profile_id', $this->adultProfile->id)
            ->where('jellyfin_item_id', $this->movie->jellyfin_item_id)
            ->first();

        $this->assertNotNull($history);
        $this->assertEquals(450, $history->position_seconds);
        $this->assertEquals(75.5, $history->percentage);
        $this->assertFalse($history->completed);
    }

    public function test_update_progress_rejects_unauthorized_profile(): void
    {
        // Crear otro usuario con su propio perfil
        $otherUser = User::factory()->create();
        $otherProfile = Profile::create([
            'user_id' => $otherUser->id,
            'name' => 'Otro Perfil',
        ]);

        $payload = [
            'profile_id' => $otherProfile->id,
            'jellyfin_item_id' => $this->movie->jellyfin_item_id,
            'position_seconds' => 100,
            'percentage' => 10,
        ];

        // Intentar actualizar usando la cuenta principal pero con el perfil de otro usuario
        $response = $this->actingAs($this->user)
            ->postJson('/api/progress', $payload);

        $response->assertStatus(403);
    }

    public function test_kids_profile_blocks_pg13_and_tv14_direct_stream_access(): void
    {
        $pg13Movie = MediaCatalog::where('rating', 'PG-13')->firstOrFail();

        $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->kidsProfile->id)
            ->getJson("/api/stream/{$pg13Movie->jellyfin_item_id}")
            ->assertStatus(403);
    }

    public function test_show_endpoint_recommends_direct_play_for_4k_mp4_and_exposes_high_bitrate_presets(): void
    {
        Http::fake([
            '*/Items/*/PlaybackInfo*' => Http::response([
                'PlaySessionId' => 'session_4k_001',
                'MediaSources' => [
                    [
                        'Id' => $this->movie->jellyfin_item_id,
                        'Container' => 'mov,mp4,m4a,3gp,3g2,mj2',
                        'Path' => '/media/movies/Sample 4K (2025)/Sample 4K (2025).mp4',
                        'Bitrate' => 38000000,
                        'SupportsDirectPlay' => true,
                        'MediaStreams' => [
                            [
                                'Type' => 'Video',
                                'Codec' => 'h264',
                                'Width' => 3840,
                                'Height' => 2160,
                                'BitDepth' => 8,
                                'IsInterlaced' => false,
                                'VideoRange' => 'SDR',
                                'BitRate' => 36000000,
                                'Index' => 0,
                            ],
                            [
                                'Type' => 'Audio',
                                'Codec' => 'aac',
                                'Language' => 'es',
                                'DisplayTitle' => 'Español AAC 5.1',
                                'Channels' => 6,
                                'IsDefault' => true,
                                'Index' => 1,
                            ],
                        ],
                    ],
                ],
            ], 200),
            '*/Sessions/Playing*' => Http::response([], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson("/api/stream/{$this->movie->jellyfin_item_id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.stream.recommended_mode', 'direct')
            ->assertJsonPath('data.stream.can_direct_play', true)
            ->assertJsonPath('data.stream.video_info.is_4k', true)
            ->assertJsonPath('data.stream.video_info.resolution_label', '4K UHD')
            ->assertJsonPath('data.stream.video_info.is_legacy_format', false);

        $presetIds = collect($response->json('data.stream.quality_presets'))->pluck('id')->all();
        $this->assertContains('original', $presetIds);
        $this->assertContains('2160p', $presetIds);
        $this->assertContains('compat', $presetIds);
    }

    public function test_show_endpoint_forces_compatible_hls_transcoding_for_avi_and_legacy_codecs(): void
    {
        Http::fake([
            '*/Items/*/PlaybackInfo*' => Http::response([
                'PlaySessionId' => 'session_avi_001',
                'MediaSources' => [
                    [
                        'Id' => $this->movie->jellyfin_item_id,
                        'Container' => 'avi',
                        'Path' => '/media/movies/The Mask (1995)/The Mask (1995).avi',
                        'SupportsDirectPlay' => false,
                        'MediaStreams' => [
                            [
                                'Type' => 'Video',
                                'Codec' => 'mpeg4',
                                'Width' => 640,
                                'Height' => 480,
                                'IsInterlaced' => true,
                                'Index' => 0,
                            ],
                            [
                                'Type' => 'Audio',
                                'Codec' => 'mp3',
                                'Language' => 'es',
                                'DisplayTitle' => 'Español MP3 2.0',
                                'Index' => 1,
                            ],
                        ],
                    ],
                ],
            ], 200),
            '*/Sessions/Playing*' => Http::response([], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson("/api/stream/{$this->movie->jellyfin_item_id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.stream.recommended_mode', 'compat_hls')
            ->assertJsonPath('data.stream.can_direct_play', false)
            ->assertJsonPath('data.stream.video_info.is_legacy_format', true)
            ->assertJsonPath('data.stream.container', 'avi');

        $hlsUrl = (string) $response->json('data.stream.hls_manifest_url');
        $this->assertStringContainsString('AllowVideoStreamCopy=false', $hlsUrl);
        $this->assertStringContainsString('AllowAudioStreamCopy=false', $hlsUrl);
        $this->assertStringContainsString('RequireAvc=true', $hlsUrl);
        $this->assertStringContainsString('DeInterlace=true', $hlsUrl);

        $progressiveUrl = (string) $response->json('data.stream.progressive_transcode_url');
        $this->assertStringContainsString('/Videos/'.$this->movie->jellyfin_item_id.'/stream.mp4', $progressiveUrl);
        $this->assertStringContainsString('VideoCodec=h264', $progressiveUrl);
        $this->assertStringContainsString('AudioCodec=aac', $progressiveUrl);
    }

    public function test_show_endpoint_resolves_series_item_to_first_playable_episode(): void
    {
        $series = MediaCatalog::create([
            'jellyfin_item_id' => '99887766554433221100aabbccddeeff',
            'title' => 'The Mask The Animated Series',
            'year' => 1995,
            'type' => 'Series',
            'is_adult' => false,
            'genres' => ['Animación'],
            'metadata' => [],
            'synced_at' => now(),
        ]);

        $episodeOneId = '11223344556677889900aabbccddeeff';

        Http::fake([
            '*/Shows/*/Episodes*' => Http::response([
                'Items' => [
                    [
                        'Id' => $episodeOneId,
                        'Name' => 'The Terrible Twos',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 1,
                        'Overview' => 'Episodio piloto.',
                    ],
                ],
            ], 200),
            "*/Items/{$episodeOneId}/PlaybackInfo*" => Http::response([
                'PlaySessionId' => 'session_ep1',
                'MediaSources' => [
                    [
                        'Id' => $episodeOneId,
                        'Container' => 'avi',
                        'MediaStreams' => [
                            ['Type' => 'Video', 'Codec' => 'mpeg4', 'Width' => 640, 'Height' => 480, 'Index' => 0],
                            ['Type' => 'Audio', 'Codec' => 'mp3', 'Language' => 'es', 'DisplayTitle' => 'Español', 'Index' => 1],
                        ],
                    ],
                ],
            ], 200),
            '*/Sessions/Playing*' => Http::response([], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson("/api/stream/{$series->jellyfin_item_id}");

        $response->assertStatus(200)
            ->assertJsonPath('data.playable_item_id', $episodeOneId)
            ->assertJsonPath('data.active_episode.title', 'The Terrible Twos')
            ->assertJsonPath('data.stream.recommended_mode', 'compat_hls');

        $this->assertStringContainsString("/Videos/{$episodeOneId}/master.m3u8", (string) $response->json('data.stream.hls_manifest_url'));
    }

    public function test_episodes_endpoint_lists_sorted_series_episodes_without_starting_playback(): void
    {
        $series = MediaCatalog::create([
            'jellyfin_item_id' => '887766554433221100aabbccddeeff99',
            'title' => 'Los Tres Chiflados',
            'year' => 1965,
            'type' => 'Series',
            'is_adult' => false,
            'genres' => ['Comedia'],
            'metadata' => [],
            'synced_at' => now(),
        ]);

        Http::fake([
            "*/Shows/{$series->jellyfin_item_id}/Episodes*" => Http::response([
                'Items' => [
                    [
                        'Id' => 'ep000000000000000000000000000002',
                        'Name' => 'Segundo Capítulo',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 2,
                        'Overview' => 'Episodio 2',
                        'RunTimeTicks' => 12000000000,
                    ],
                    [
                        'Id' => 'ep000000000000000000000000000001',
                        'Name' => 'Primer Capítulo',
                        'ParentIndexNumber' => 1,
                        'IndexNumber' => 1,
                        'Overview' => 'Episodio 1',
                        'RunTimeTicks' => 11000000000,
                    ],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($this->user)
            ->withHeader('X-Profile-Id', $this->adultProfile->id)
            ->getJson("/api/stream/{$series->jellyfin_item_id}/episodes");

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data.episodes')
            ->assertJsonPath('data.episodes.0.episode', 1)
            ->assertJsonPath('data.episodes.0.title', 'Primer Capítulo')
            ->assertJsonPath('data.episodes.1.episode', 2)
            ->assertJsonPath('data.episodes.1.title', 'Segundo Capítulo');

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'PlaybackInfo'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'Sessions/Playing'));
    }
}
