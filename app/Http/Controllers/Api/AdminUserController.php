<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    /**
     * Lista todos los usuarios con sus privilegios de catálogo y métricas generales.
     * GET /api/admin/users
     */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $users = User::query()
            ->withCount('profiles')
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.strtolower($search).'%';
                $query->where(function ($sub) use ($like) {
                    $sub->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                });
            })
            ->orderByDesc('is_admin')
            ->orderBy('name')
            ->get();

        $allUsers = User::all();
        $adultEnabledCount = $allUsers->filter(fn (User $u): bool => $u->canAccessCatalog('adult'))->count();

        return response()->json([
            'status' => 'success',
            'summary' => [
                'total' => $allUsers->count(),
                'active' => $allUsers->where('subscription_status', 'active')->count(),
                'suspended' => $allUsers->where('subscription_status', '!=', 'active')->count(),
                'admins' => $allUsers->where('is_admin', true)->count(),
                'adult_enabled' => $adultEnabledCount,
            ],
            'data' => $users->map(fn (User $user): array => $this->serializeAdminUser($user))->values(),
        ]);
    }

    /**
     * Crea un nuevo usuario junto con su perfil inicial y privilegios de catálogo.
     * POST /api/admin/users
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'is_admin' => ['nullable', 'boolean'],
            'subscription_status' => ['nullable', 'string', 'in:active,suspended'],
            'catalog_permissions' => ['nullable', 'array'],
            'catalog_permissions.movies' => ['nullable', 'boolean'],
            'catalog_permissions.series' => ['nullable', 'boolean'],
            'catalog_permissions.adult' => ['nullable', 'boolean'],
        ]);

        $isAdmin = (bool) ($validated['is_admin'] ?? false);
        $permissions = $this->normalizePermissions($validated['catalog_permissions'] ?? null, $isAdmin);

        $user = DB::transaction(function () use ($validated, $isAdmin, $permissions): User {
            $created = User::create([
                'name' => trim($validated['name']),
                'email' => strtolower(trim($validated['email'])),
                'password' => $validated['password'],
                'is_admin' => $isAdmin,
                'subscription_status' => $validated['subscription_status'] ?? 'active',
                'catalog_permissions' => $permissions,
                'settings' => [
                    'theme' => 'dark',
                    'max_concurrent_streams' => 4,
                ],
            ]);

            $avatarSeed = urlencode($created->name);
            $created->profiles()->create([
                'name' => 'Principal',
                'avatar_url' => "https://api.dicebear.com/7.x/bottts/svg?seed={$avatarSeed}&backgroundColor=e50914",
                'is_kids' => false,
                'pin' => null,
                'preferences' => [
                    'audio_language' => 'es',
                    'subtitle_language' => 'es',
                    'autoplay_next_episode' => true,
                    'max_streaming_quality' => '1080p',
                ],
            ]);

            return $created;
        });

        $user->loadCount('profiles');

        return response()->json([
            'status' => 'success',
            'message' => 'Usuario creado correctamente.',
            'data' => $this->serializeAdminUser($user),
        ], 201);
    }

    /**
     * Actualiza datos, rol, estado, contraseña (opcional) y privilegios de catálogo de un usuario.
     * PUT /api/admin/users/{id}
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $user = User::withCount('profiles')->find($id);

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Usuario no encontrado.',
            ], 404);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8'],
            'is_admin' => ['nullable', 'boolean'],
            'subscription_status' => ['nullable', 'string', 'in:active,suspended'],
            'catalog_permissions' => ['nullable', 'array'],
            'catalog_permissions.movies' => ['nullable', 'boolean'],
            'catalog_permissions.series' => ['nullable', 'boolean'],
            'catalog_permissions.adult' => ['nullable', 'boolean'],
        ]);

        $actingUser = $request->user();
        $targetIsAdmin = array_key_exists('is_admin', $validated)
            ? (bool) $validated['is_admin']
            : (bool) $user->is_admin;
        $targetStatus = $validated['subscription_status'] ?? $user->subscription_status;

        if ($actingUser && $actingUser->id === $user->id) {
            if (! $targetIsAdmin) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No puedes quitarte el rol de administrador a tu propia cuenta.',
                ], 422);
            }

            if ($targetStatus !== 'active') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'No puedes suspender tu propia cuenta de administrador.',
                ], 422);
            }
        }

        if ($user->is_admin && ! $targetIsAdmin && User::where('is_admin', true)->count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Debe existir al menos un usuario administrador en el sistema.',
            ], 422);
        }

        $updatePayload = [
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'is_admin' => $targetIsAdmin,
            'subscription_status' => $targetStatus,
            'catalog_permissions' => $this->normalizePermissions(
                $validated['catalog_permissions'] ?? $user->effectiveCatalogPermissions(),
                $targetIsAdmin
            ),
        ];

        if (! empty($validated['password'])) {
            $updatePayload['password'] = $validated['password'];
        }

        $user->update($updatePayload);

        if ($targetStatus !== 'active') {
            $user->tokens()->delete();
        }

        $user->refresh()->loadCount('profiles');

        return response()->json([
            'status' => 'success',
            'message' => 'Usuario actualizado correctamente.',
            'data' => $this->serializeAdminUser($user),
        ]);
    }

    /**
     * Elimina un usuario y sus perfiles asociados.
     * DELETE /api/admin/users/{id}
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = User::find($id);

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Usuario no encontrado.',
            ], 404);
        }

        if ($request->user()?->id === $user->id) {
            return response()->json([
                'status' => 'error',
                'message' => 'No puedes eliminar tu propia cuenta mientras estás conectado.',
            ], 422);
        }

        if ($user->is_admin && User::where('is_admin', true)->count() <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'No puedes eliminar al único administrador del sistema.',
            ], 422);
        }

        $email = $user->email;
        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'status' => 'success',
            'message' => "Usuario {$email} eliminado correctamente.",
        ]);
    }

    /**
     * Normaliza el arreglo de permisos de catálogo.
     *
     * @param  array<string, mixed>|null  $permissions
     * @return array{movies: bool, series: bool, adult: bool}
     */
    protected function normalizePermissions(?array $permissions, bool $isAdmin): array
    {
        $defaults = $isAdmin
            ? ['movies' => true, 'series' => true, 'adult' => true]
            : User::DEFAULT_CATALOG_PERMISSIONS;

        $input = is_array($permissions) ? $permissions : [];

        return [
            'movies' => array_key_exists('movies', $input) ? (bool) $input['movies'] : $defaults['movies'],
            'series' => array_key_exists('series', $input) ? (bool) $input['series'] : $defaults['series'],
            'adult' => array_key_exists('adult', $input) ? (bool) $input['adult'] : $defaults['adult'],
        ];
    }

    /**
     * Serializa un usuario para el panel de administración.
     *
     * @return array<string, mixed>
     */
    protected function serializeAdminUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_admin' => (bool) $user->is_admin,
            'subscription_status' => $user->subscription_status,
            'catalog_permissions' => $user->effectiveCatalogPermissions(),
            'profiles_count' => (int) ($user->profiles_count ?? $user->profiles()->count()),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
