<?php

namespace Tests\Feature;

use App\Models\MediaCatalog;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\InitialAdminAndProfilesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogPrivilegesAndAdultContentTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected MediaCatalog $adultItem;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialAdminAndProfilesSeeder::class);
        $this->admin = User::where('email', 'admin@videotv.app')->firstOrFail();

        $this->adultItem = MediaCatalog::create([
            'jellyfin_item_id' => '99a2b3c4d5e67890123456789abcdef9',
            'title' => 'Noche Privada (+18)',
            'overview' => 'Contenido exclusivo para cuentas autorizadas mayores de edad.',
            'year' => 2025,
            'rating' => 'NC-17',
            'genres' => ['Adultos'],
            'type' => 'Movie',
            'is_adult' => true,
            'metadata' => [
                'OfficialRating' => 'NC-17',
                'MediaSources' => [],
            ],
            'synced_at' => now(),
        ]);
    }

    public function test_movies_only_user_cannot_see_or_stream_series_or_adult_content(): void
    {
        $moviesOnlyUser = User::factory()->create([
            'is_admin' => false,
            'catalog_permissions' => [
                'movies' => true,
                'series' => false,
                'adult' => false,
            ],
        ]);
        $profile = Profile::create([
            'user_id' => $moviesOnlyUser->id,
            'name' => 'Principal',
            'is_kids' => false,
        ]);

        $homeResponse = $this->actingAs($moviesOnlyUser)
            ->withHeader('X-Profile-Id', $profile->id)
            ->getJson('/api/stream/home');

        $homeResponse->assertStatus(200)
            ->assertJsonPath('catalog_permissions.movies', true)
            ->assertJsonPath('catalog_permissions.series', false)
            ->assertJsonPath('catalog_permissions.adult', false)
            ->assertJsonCount(0, 'data.series')
            ->assertJsonCount(0, 'data.adult');

        $this->assertGreaterThan(0, count($homeResponse->json('data.movies')));

        // Acceso directo a una serie debe ser bloqueado con 403
        $seriesItem = MediaCatalog::where('type', 'Series')->firstOrFail();
        $this->actingAs($moviesOnlyUser)
            ->withHeader('X-Profile-Id', $profile->id)
            ->getJson("/api/stream/{$seriesItem->jellyfin_item_id}")
            ->assertStatus(403);

        // Acceso directo a video adulto debe ser bloqueado con 403
        $this->actingAs($moviesOnlyUser)
            ->withHeader('X-Profile-Id', $profile->id)
            ->getJson("/api/stream/{$this->adultItem->jellyfin_item_id}")
            ->assertStatus(403);
    }

    public function test_adult_enabled_user_can_view_and_stream_adult_content_except_on_kids_profile(): void
    {
        Http::fake([
            '*/Items/*/PlaybackInfo*' => Http::response(['PlaySessionId' => 'adult_sess', 'MediaSources' => []], 200),
            '*/Sessions/Playing*' => Http::response([], 200),
        ]);

        $adultUser = User::factory()->create([
            'is_admin' => false,
            'catalog_permissions' => [
                'movies' => true,
                'series' => true,
                'adult' => true,
            ],
        ]);

        $adultProfile = Profile::create([
            'user_id' => $adultUser->id,
            'name' => 'Adulto',
            'is_kids' => false,
        ]);

        $kidsProfile = Profile::create([
            'user_id' => $adultUser->id,
            'name' => 'Niños',
            'is_kids' => true,
        ]);

        // En perfil normal: ve catálogo adulto y puede reproducirlo
        $homeAdult = $this->actingAs($adultUser)
            ->withHeader('X-Profile-Id', $adultProfile->id)
            ->getJson('/api/stream/home');

        $homeAdult->assertStatus(200)
            ->assertJsonPath('catalog_permissions.adult', true)
            ->assertJsonCount(1, 'data.adult')
            ->assertJsonPath('data.adult.0.jellyfin_item_id', $this->adultItem->jellyfin_item_id);

        $this->actingAs($adultUser)
            ->withHeader('X-Profile-Id', $adultProfile->id)
            ->getJson("/api/stream/{$this->adultItem->jellyfin_item_id}")
            ->assertStatus(200);

        // En perfil Kids: catálogo adulto oculto y streaming bloqueado con 403
        $homeKids = $this->actingAs($adultUser)
            ->withHeader('X-Profile-Id', $kidsProfile->id)
            ->getJson('/api/stream/home');

        $homeKids->assertStatus(200)
            ->assertJsonPath('catalog_permissions.adult', false)
            ->assertJsonCount(0, 'data.adult');

        $this->actingAs($adultUser)
            ->withHeader('X-Profile-Id', $kidsProfile->id)
            ->getJson("/api/stream/{$this->adultItem->jellyfin_item_id}")
            ->assertStatus(403);
    }

    public function test_admin_can_presign_adult_upload_and_toggle_adult_flag_on_catalog_items(): void
    {
        // Presigned URL para carpeta adult/
        $presignResponse = $this->actingAs($this->admin)->postJson('/api/admin/media/presigned-upload-url', [
            'type' => 'adult',
            'title' => 'Coleccion Privada',
            'year' => 2026,
            'filename' => 'video.mp4',
        ]);

        $presignResponse->assertStatus(200)
            ->assertJsonPath('target_path', 'adult/Coleccion Privada (2026)/Coleccion Privada (2026).mp4')
            ->assertJsonPath('jellyfin_spec.library', 'adult');

        // Alternar is_adult en un ítem existente
        $standardMovie = MediaCatalog::where('is_adult', false)->where('type', 'Movie')->firstOrFail();

        $this->actingAs($this->admin)
            ->patchJson("/api/admin/media/catalog/{$standardMovie->jellyfin_item_id}", [
                'is_adult' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.is_adult', true);

        $this->assertTrue($standardMovie->fresh()->is_adult);
    }

    public function test_adult_catalog_is_disabled_by_default_even_for_admins_until_explicitly_enabled(): void
    {
        $adminProfile = $this->admin->profiles()->where('name', 'Principal')->firstOrFail();

        // Por defecto, incluso el admin tiene adult=false
        $this->actingAs($this->admin)
            ->withHeader('X-Profile-Id', $adminProfile->id)
            ->getJson('/api/stream/home')
            ->assertStatus(200)
            ->assertJsonPath('catalog_permissions.adult', false)
            ->assertJsonCount(0, 'data.adult');

        $this->actingAs($this->admin)
            ->withHeader('X-Profile-Id', $adminProfile->id)
            ->getJson("/api/stream/{$this->adultItem->jellyfin_item_id}")
            ->assertStatus(403);

        // Un nuevo usuario admin creado sin permisos explícitos también nace con adult=false
        $newAdminResponse = $this->actingAs($this->admin)->postJson('/api/admin/users', [
            'name' => 'Otro Admin',
            'email' => 'admin2@videotv.app',
            'password' => 'AdminPass123',
            'is_admin' => true,
        ]);

        $newAdminResponse->assertStatus(201)
            ->assertJsonPath('data.catalog_permissions.adult', false);

        // Cuando se habilita explícitamente desde la configuración de usuarios, ya puede acceder
        $this->actingAs($this->admin)
            ->putJson("/api/admin/users/{$this->admin->id}", [
                'name' => $this->admin->name,
                'email' => $this->admin->email,
                'is_admin' => true,
                'subscription_status' => 'active',
                'catalog_permissions' => [
                    'movies' => true,
                    'series' => true,
                    'adult' => true,
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.catalog_permissions.adult', true);

        $this->actingAs($this->admin->fresh())
            ->withHeader('X-Profile-Id', $adminProfile->id)
            ->getJson('/api/stream/home')
            ->assertStatus(200)
            ->assertJsonPath('catalog_permissions.adult', true)
            ->assertJsonCount(1, 'data.adult');
    }

    public function test_sync_catalog_detects_adult_items_by_path_and_preserves_manual_flags(): void
    {
        $manualMovie = MediaCatalog::where('jellyfin_item_id', 'a1b2c3d4e5f67890123456789abcdef0')->firstOrFail();
        $manualMovie->update(['is_adult' => true]);

        Http::fake([
            '*/Items*' => Http::response([
                'TotalRecordCount' => 2,
                'Items' => [
                    [
                        'Id' => 'a1b2c3d4e5f67890123456789abcdef0',
                        'Name' => 'Big Buck Bunny',
                        'ProductionYear' => 2008,
                        'OfficialRating' => 'G',
                        'Path' => '/mnt/media/movies/Big Buck Bunny (2008)/Big Buck Bunny (2008).mp4',
                        'Genres' => ['Animación'],
                        'Type' => 'Movie',
                    ],
                    [
                        'Id' => 'aa11bb22cc33dd44ee55ff6677889900',
                        'Name' => 'Video Exclusivo',
                        'ProductionYear' => 2026,
                        'Path' => '/mnt/media/adult/Video Exclusivo (2026)/Video Exclusivo (2026).mp4',
                        'Genres' => [],
                        'Type' => 'Movie',
                    ],
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('videotv:sync-catalog');
        $this->assertEquals(0, $exitCode);

        // Conserva marca manual is_adult=true
        $this->assertTrue(MediaCatalog::findOrFail('a1b2c3d4e5f67890123456789abcdef0')->is_adult);
        // Detecta automáticamente carpeta /adult/
        $this->assertTrue(MediaCatalog::findOrFail('aa11bb22cc33dd44ee55ff6677889900')->is_adult);
    }
}
