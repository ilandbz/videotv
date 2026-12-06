<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Inicia sesión y genera un Sanctum Bearer token.
     * POST /api/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Las credenciales proporcionadas son incorrectas.'],
            ]);
        }

        if (! $user->isAccountActive()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Tu cuenta se encuentra suspendida. Contacta al administrador.',
            ], 403);
        }

        $token = $user->createToken('videotv_auth_token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'token' => $token,
            'user' => $this->serializeUser($user),
            'profiles' => $user->profiles()->get(['id', 'name', 'avatar_url', 'is_kids', 'pin', 'preferences']),
        ]);
    }

    /**
     * Obtiene el usuario autenticado con sus perfiles disponibles.
     * GET /api/auth/user
     */
    public function user(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'status' => 'success',
            'user' => $this->serializeUser($user),
            'profiles' => $user->profiles()->get(),
        ]);
    }

    /**
     * Permite al usuario autenticado cambiar su propia contraseña.
     * PUT /api/auth/password
     */
    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', 'different:current_password'],
        ], [
            'password.different' => 'La nueva contraseña debe ser diferente a la contraseña actual.',
            'password.confirmed' => 'La confirmación de la nueva contraseña no coincide.',
            'password.min' => 'La nueva contraseña debe tener al menos 8 caracteres.',
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['La contraseña actual es incorrecta.'],
            ]);
        }

        $user->update([
            'password' => $validated['password'],
        ]);

        $currentToken = $user->currentAccessToken();
        $currentTokenId = is_object($currentToken) && isset($currentToken->id) ? $currentToken->id : null;

        if ($currentTokenId !== null) {
            $user->tokens()->where('id', '!=', $currentTokenId)->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Contraseña actualizada correctamente.',
        ]);
    }

    /**
     * Cierra la sesión y revoca el token actual.
     * POST /api/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    /**
     * Serializa la estructura pública del usuario autenticado.
     *
     * @return array<string, mixed>
     */
    protected function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'subscription_status' => $user->subscription_status,
            'is_admin' => (bool) $user->is_admin,
            'catalog_permissions' => $user->effectiveCatalogPermissions(),
            'settings' => $user->settings,
        ];
    }
}
