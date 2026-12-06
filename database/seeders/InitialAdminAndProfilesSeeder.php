<?php

namespace Database\Seeders;

use App\Models\MediaCatalog;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class InitialAdminAndProfilesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // 1. Usuario Administrador Principal
        $admin = User::updateOrCreate(
            ['email' => 'admin@videotv.app'],
            [
                'name' => 'Admin VideoTV',
                'password' => Hash::make('admin123456'),
                'subscription_status' => 'active',
                'is_admin' => true,
                'catalog_permissions' => [
                    'movies' => true,
                    'series' => true,
                    'adult' => true,
                ],
                'settings' => [
                    'theme' => 'dark',
                    'billing_cycle' => 'monthly',
                    'max_concurrent_streams' => 4,
                ],
            ]
        );

        // 2. Perfil 1: Perfil Adulto / Principal
        $profileAdult = Profile::firstOrCreate(
            [
                'user_id' => $admin->id,
                'name' => 'Principal',
            ],
            [
                'avatar_url' => 'https://api.dicebear.com/7.x/bottts/svg?seed=Principal&backgroundColor=e50914',
                'is_kids' => false,
                'pin' => null,
                'preferences' => [
                    'audio_language' => 'es',
                    'subtitle_language' => 'es',
                    'autoplay_next_episode' => true,
                    'max_streaming_quality' => '1080p',
                ],
            ]
        );

        // 3. Perfil 2: Perfil Infantil (Kids) con PIN
        $profileKids = Profile::firstOrCreate(
            [
                'user_id' => $admin->id,
                'name' => 'Kids',
            ],
            [
                'avatar_url' => 'https://api.dicebear.com/7.x/bottts/svg?seed=Kids&backgroundColor=0071eb',
                'is_kids' => true,
                'pin' => '1234',
                'preferences' => [
                    'audio_language' => 'es',
                    'subtitle_language' => 'none',
                    'autoplay_next_episode' => false,
                    'content_rating_limit' => 'G',
                ],
            ]
        );

        $defaultMediaSources = function (string $id) {
            return [
                [
                    'Id' => $id,
                    'Container' => 'mkv',
                    'Bitrate' => 12500000,
                    'MediaStreams' => [
                        [
                            'Index' => 1,
                            'Type' => 'Audio',
                            'Codec' => 'eac3',
                            'Language' => 'es',
                            'DisplayTitle' => 'Español Latino (Dolby Digital+ 5.1)',
                            'Channels' => 6,
                            'IsDefault' => true,
                        ],
                        [
                            'Index' => 2,
                            'Type' => 'Audio',
                            'Codec' => 'aac',
                            'Language' => 'en',
                            'DisplayTitle' => 'English Original (Stereo 2.0)',
                            'Channels' => 2,
                            'IsDefault' => false,
                        ],
                        [
                            'Index' => 3,
                            'Type' => 'Audio',
                            'Codec' => 'aac',
                            'Language' => 'ja',
                            'DisplayTitle' => 'Português / Multi (AAC 5.1)',
                            'Channels' => 6,
                            'IsDefault' => false,
                        ],
                        [
                            'Index' => 10,
                            'Type' => 'Subtitle',
                            'Codec' => 'vtt',
                            'Language' => 'es',
                            'DisplayTitle' => 'Español (Latinoamérica)',
                            'IsDefault' => true,
                        ],
                        [
                            'Index' => 11,
                            'Type' => 'Subtitle',
                            'Codec' => 'vtt',
                            'Language' => 'en',
                            'DisplayTitle' => 'English [CC]',
                            'IsDefault' => false,
                        ],
                    ],
                ],
            ];
        };

        // 4. Elemento principal de prueba en media_catalog
        $sampleMovie = MediaCatalog::updateOrCreate(
            ['jellyfin_item_id' => 'a1b2c3d4e5f67890123456789abcdef0'],
            [
                'title' => 'Big Buck Bunny (Prueba HLS)',
                'overview' => 'Un clásico corto de animación de código abierto ideal para pruebas de streaming y video adaptativo HLS en alta definición.',
                'year' => 2008,
                'rating' => 'G',
                'genres' => ['Animación', 'Comedia', 'Cortometraje'],
                'type' => 'Movie',
                'metadata' => [
                    'RunTimeTicks' => 5960000000,
                    'OfficialRating' => 'G',
                    'CommunityRating' => 8.4,
                    'Width' => 1920,
                    'Height' => 1080,
                    'PrimaryImageUrl' => 'https://images.unsplash.com/photo-1585110396000-c9ffd4e4b308?auto=format&fit=crop&w=600&q=85',
                    'BackdropImageUrl' => 'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=1920&q=85',
                    'DemoHlsUrl' => 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8',
                    'NextEpisodeId' => 'f1a2b3c4d5e67890123456789abcdef1',
                    'MediaSources' => $defaultMediaSources('a1b2c3d4e5f67890123456789abcdef0'),
                ],
                'synced_at' => now()->subMinutes(10),
            ]
        );

        // Asignar primer elemento a favoritos y progreso del perfil adulto (para mantener orden en tests)
        $profileAdult->myList()->firstOrCreate(
            ['jellyfin_item_id' => $sampleMovie->jellyfin_item_id],
            ['added_at' => now()->subMinutes(10)]
        );

        $profileAdult->watchHistory()->updateOrCreate(
            ['jellyfin_item_id' => $sampleMovie->jellyfin_item_id],
            [
                'position_ticks' => 1200000000,
                'position_seconds' => 120,
                'percentage' => 20.13,
                'completed' => false,
                'last_watched_at' => now(),
            ]
        );

        // 5. Catálogo adicional de Películas y Series para la experiencia completa tipo Netflix
        $additionalCatalog = [
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef1',
                'title' => 'Cyberpunk: Neo Tokyo 2099',
                'overview' => 'En una metrópolis controlada por megacorporaciones cuánticas, un hacker renegado descubre una IA capaz de reescribir los recuerdos humanos.',
                'year' => 2026,
                'rating' => 'TV-MA',
                'genres' => ['Ciencia Ficción', 'Acción', 'Drama'],
                'type' => 'Series',
                'primary' => 'https://images.unsplash.com/photo-1605810230434-7631ac76ec81?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'f1a2b3c4d5e67890123456789abcdef2',
                'community_rating' => 9.5,
                'runtime_ticks' => 32400000000,
            ],
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef2',
                'title' => 'Horizonte de Sucesos',
                'overview' => 'La primera misión tripulada más allá del sistema solar intercepta una señal de socorro proveniente de una nave que aún no ha sido construida.',
                'year' => 2025,
                'rating' => 'PG-13',
                'genres' => ['Ciencia Ficción', 'Drama'],
                'type' => 'Movie',
                'primary' => 'https://images.unsplash.com/photo-1451187580459-43490279c0fa?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1446776811953-b23d57bd21aa?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'f1a2b3c4d5e67890123456789abcdef3',
                'community_rating' => 9.1,
                'runtime_ticks' => 88800000000,
            ],
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef3',
                'title' => 'El Último Samurái del Norte',
                'overview' => 'Una épica historia de honor y supervivencia en las montañas nevadas de Hokkaido durante el ocaso de la era feudal.',
                'year' => 2024,
                'rating' => 'R',
                'genres' => ['Acción', 'Drama'],
                'type' => 'Movie',
                'primary' => 'https://images.unsplash.com/photo-1514539079130-25950c84af65?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1493976040374-85c8e12f0c0e?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'f1a2b3c4d5e67890123456789abcdef4',
                'community_rating' => 8.8,
                'runtime_ticks' => 79200000000,
            ],
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef4',
                'title' => 'Guardianes del Bosque Mágico',
                'overview' => 'Dos pequeños exploradores descubren un portal oculto en el jardín que los lleva a un reino habitado por criaturas luminosas.',
                'year' => 2025,
                'rating' => 'G',
                'genres' => ['Animación', 'Comedia'],
                'type' => 'Movie',
                'primary' => 'https://images.unsplash.com/photo-1534447677768-be436bb09401?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1518709268805-4e9042af9f23?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'f1a2b3c4d5e67890123456789abcdef5',
                'community_rating' => 8.9,
                'runtime_ticks' => 54000000000,
            ],
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef5',
                'title' => 'Código Silencioso (Temporada 1)',
                'overview' => 'Un equipo internacional de criptógrafos compite contra el reloj para desactivar un ataque global a la red financiera.',
                'year' => 2026,
                'rating' => 'TV-14',
                'genres' => ['Acción', 'Drama'],
                'type' => 'Series',
                'primary' => 'https://images.unsplash.com/photo-1526374965328-7f61d4dc18c5?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1550751827-4bd374c3f58b?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'f1a2b3c4d5e67890123456789abcdef6',
                'community_rating' => 9.2,
                'runtime_ticks' => 30000000000,
            ],
            [
                'jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef6',
                'title' => 'Aventuras Espaciales Junior',
                'overview' => 'Una tripulación de jóvenes cadetes viaja por los planetas del sistema solar aprendiendo ciencia y trabajo en equipo.',
                'year' => 2024,
                'rating' => 'TV-Y7',
                'genres' => ['Animación', 'Ciencia Ficción', 'Comedia'],
                'type' => 'Series',
                'primary' => 'https://images.unsplash.com/photo-1614730321146-b6fa6a46bcb4?auto=format&fit=crop&w=600&q=85',
                'backdrop' => 'https://images.unsplash.com/photo-1451187580459-43490279c0fa?auto=format&fit=crop&w=1920&q=85',
                'next_id' => 'a1b2c3d4e5f67890123456789abcdef0',
                'community_rating' => 8.7,
                'runtime_ticks' => 15000000000,
            ],
        ];

        foreach ($additionalCatalog as $index => $item) {
            MediaCatalog::updateOrCreate(
                ['jellyfin_item_id' => $item['jellyfin_item_id']],
                [
                    'title' => $item['title'],
                    'overview' => $item['overview'],
                    'year' => $item['year'],
                    'rating' => $item['rating'],
                    'genres' => $item['genres'],
                    'type' => $item['type'],
                    'metadata' => [
                        'RunTimeTicks' => $item['runtime_ticks'],
                        'OfficialRating' => $item['rating'],
                        'CommunityRating' => $item['community_rating'],
                        'Width' => 1920,
                        'Height' => 1080,
                        'PrimaryImageUrl' => $item['primary'],
                        'BackdropImageUrl' => $item['backdrop'],
                        'DemoHlsUrl' => 'https://test-streams.mux.dev/x36xhzz/x36xhzz.m3u8',
                        'NextEpisodeId' => $item['next_id'],
                        'MediaSources' => $defaultMediaSources($item['jellyfin_item_id']),
                    ],
                    'synced_at' => now()->subMinutes(5 - min($index, 4)),
                ]
            );
        }

        // Agregar un par de elementos adicionales a "Seguir viendo" y "Mi Lista"
        $profileAdult->watchHistory()->updateOrCreate(
            ['jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef1'],
            [
                'position_ticks' => 2100000000,
                'position_seconds' => 210,
                'percentage' => 64.5,
                'completed' => false,
                'last_watched_at' => now()->subMinutes(20),
            ]
        );

        $profileAdult->myList()->firstOrCreate(
            ['jellyfin_item_id' => 'f1a2b3c4d5e67890123456789abcdef2'],
            ['added_at' => now()->subMinutes(5)]
        );
    }
}
