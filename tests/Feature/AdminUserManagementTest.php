<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\InitialAdminAndProfilesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(InitialAdminAndProfilesSeeder::class);
        $this->admin = User::where('email', 'admin@videotv.app')->firstOrFail();
    }

    public function test_authenticated_user_can_change_own_password_and_other_tokens_are_revoked(): void
    {
        $user = User::factory()->create([
            'email' => 'cliente@videotv.app',
            'password' => 'PasswordOld123',
        ]);

        $otherToken = $user->createToken('old-device')->plainTextToken;
        $currentToken = $user->createToken('current-device')->plainTextToken;

        $this->assertDatabaseCount('personal_access_tokens', 2);

        // Contraseña actual incorrecta debe fallar con 422
        $this->withToken($currentToken)
            ->putJson('/api/auth/password', [
                'current_password' => 'WrongPass123',
                'password' => 'NewSecret999',
                'password_confirmation' => 'NewSecret999',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Misma contraseña que la actual debe fallar con 422
        $this->withToken($currentToken)
            ->putJson('/api/auth/password', [
                'current_password' => 'PasswordOld123',
                'password' => 'PasswordOld123',
                'password_confirmation' => 'PasswordOld123',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Cambio exitoso
        $this->withToken($currentToken)
            ->putJson('/api/auth/password', [
                'current_password' => 'PasswordOld123',
                'password' => 'NewSecret999',
                'password_confirmation' => 'NewSecret999',
            ])
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $user->refresh();
        $this->assertTrue(Hash::check('NewSecret999', $user->password));
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertNotEmpty($otherToken);

        // Puede iniciar sesión con la nueva clave
        $this->postJson('/api/auth/login', [
            'email' => 'cliente@videotv.app',
            'password' => 'NewSecret999',
        ])->assertStatus(200);
    }

    public function test_admin_can_list_create_update_and_delete_users_with_catalog_permissions(): void
    {
        // Crear usuario
        $createResponse = $this->actingAs($this->admin)->postJson('/api/admin/users', [
            'name' => 'María Gómez',
            'email' => 'maria@videotv.app',
            'password' => 'SecretPass123',
            'is_admin' => false,
            'subscription_status' => 'active',
            'catalog_permissions' => [
                'movies' => true,
                'series' => false,
                'adult' => true,
            ],
        ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('data.email', 'maria@videotv.app')
            ->assertJsonPath('data.catalog_permissions.movies', true)
            ->assertJsonPath('data.catalog_permissions.series', false)
            ->assertJsonPath('data.catalog_permissions.adult', true)
            ->assertJsonPath('data.profiles_count', 1);

        $createdUserId = $createResponse->json('data.id');

        // Listar usuarios (admin tiene adult=false por defecto, solo María tiene adult=true)
        $this->actingAs($this->admin)
            ->getJson('/api/admin/users')
            ->assertStatus(200)
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.adult_enabled', 1);

        // Actualizar privilegios y restablecer clave
        $updateResponse = $this->actingAs($this->admin)->putJson("/api/admin/users/{$createdUserId}", [
            'name' => 'María Gómez Actualizada',
            'email' => 'maria@videotv.app',
            'password' => 'ResetPass456',
            'is_admin' => false,
            'subscription_status' => 'active',
            'catalog_permissions' => [
                'movies' => false,
                'series' => true,
                'adult' => false,
            ],
        ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('data.name', 'María Gómez Actualizada')
            ->assertJsonPath('data.catalog_permissions.movies', false)
            ->assertJsonPath('data.catalog_permissions.series', true)
            ->assertJsonPath('data.catalog_permissions.adult', false);

        $updatedUser = User::findOrFail($createdUserId);
        $this->assertTrue(Hash::check('ResetPass456', $updatedUser->password));

        // Eliminar usuario
        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/users/{$createdUserId}")
            ->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseMissing('users', ['id' => $createdUserId]);
    }

    public function test_non_admin_cannot_access_admin_users_endpoints(): void
    {
        $regularUser = User::factory()->create(['is_admin' => false]);

        $this->actingAs($regularUser)->getJson('/api/admin/users')->assertStatus(403);
        $this->actingAs($regularUser)->postJson('/api/admin/users', [
            'name' => 'Test',
            'email' => 'test@videotv.app',
            'password' => 'password123',
        ])->assertStatus(403);
        $this->actingAs($regularUser)->deleteJson("/api/admin/users/{$this->admin->id}")->assertStatus(403);
    }

    public function test_admin_cannot_demote_suspend_or_delete_self(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/admin/users/{$this->admin->id}", [
                'name' => $this->admin->name,
                'email' => $this->admin->email,
                'is_admin' => false,
                'subscription_status' => 'active',
            ])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->putJson("/api/admin/users/{$this->admin->id}", [
                'name' => $this->admin->name,
                'email' => $this->admin->email,
                'is_admin' => true,
                'subscription_status' => 'suspended',
            ])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->deleteJson("/api/admin/users/{$this->admin->id}")
            ->assertStatus(422);
    }

    public function test_suspending_user_revokes_tokens_and_blocks_login(): void
    {
        $user = User::factory()->create([
            'email' => 'suspendido@videotv.app',
            'password' => 'Password123',
            'subscription_status' => 'active',
        ]);
        $user->createToken('web-session');

        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->actingAs($this->admin)
            ->putJson("/api/admin/users/{$user->id}", [
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => false,
                'subscription_status' => 'suspended',
            ])
            ->assertStatus(200);

        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->postJson('/api/auth/login', [
            'email' => 'suspendido@videotv.app',
            'password' => 'Password123',
        ])->assertStatus(403);
    }
}
