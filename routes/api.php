<?php

use App\Http\Controllers\Api\AdminMediaUploadController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\StreamController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas Públicas de Autenticación
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
});

/*
|--------------------------------------------------------------------------
| Rutas Protegidas (Requieren Token Sanctum)
|--------------------------------------------------------------------------
*/
Route::middleware('auth:sanctum')->group(function () {
    // Usuario y sesión
    Route::get('/auth/user', [AuthController::class, 'user']);
    Route::put('/auth/password', [AuthController::class, 'changePassword']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Gestión de perfiles estilo Netflix ("¿Quién está viendo ahora?")
    Route::get('/profiles', [ProfileController::class, 'index']);
    Route::post('/profiles', [ProfileController::class, 'store']);
    Route::put('/profiles/{id}', [ProfileController::class, 'update']);
    Route::delete('/profiles/{id}', [ProfileController::class, 'destroy']);
    Route::post('/profiles/{id}/verify-pin', [ProfileController::class, 'verifyPin']);

    // Gestión de "Mi Lista" (Watchlist por perfil)
    Route::post('/my-list/toggle', [ProfileController::class, 'toggleMyList']);

    // Streaming y Catálogo VideoTV
    Route::get('/home', [StreamController::class, 'home']);
    Route::get('/stream/home', [StreamController::class, 'home']);
    Route::get('/stream/{itemId}/episodes', [StreamController::class, 'episodes']);
    Route::get('/stream/{itemId}', [StreamController::class, 'show']);

    // Avance y sincronización de progreso de reproducción
    Route::post('/progress', [StreamController::class, 'updateProgress']);

    // Administración y Carga de Medios a Cloudflare R2 (skill cloud-storage-rclone)
    Route::prefix('admin/media')->middleware('can:manage-media')->group(function () {
        Route::get('/catalog', [AdminMediaUploadController::class, 'catalog']);
        Route::get('/series', [AdminMediaUploadController::class, 'series']);
        Route::get('/series/episodes', [AdminMediaUploadController::class, 'seriesEpisodes']);
        Route::patch('/series/episodes', [AdminMediaUploadController::class, 'renameSeriesEpisode']);
        Route::delete('/series/episodes', [AdminMediaUploadController::class, 'destroySeriesEpisode']);
        Route::post('/series', [AdminMediaUploadController::class, 'storeSeries']);
        Route::patch('/catalog/{itemId}', [AdminMediaUploadController::class, 'updateCatalogItem']);
        Route::delete('/catalog/{itemId}', [AdminMediaUploadController::class, 'destroyCatalogItem']);
        Route::post('/presigned-upload-url', [AdminMediaUploadController::class, 'generatePresignedUrl']);
        Route::post('/multipart/initiate', [AdminMediaUploadController::class, 'initiateMultipartUpload']);
        Route::post('/multipart/presign-part', [AdminMediaUploadController::class, 'presignMultipartPart']);
        Route::post('/multipart/complete', [AdminMediaUploadController::class, 'completeMultipartUpload']);
        Route::post('/multipart/abort', [AdminMediaUploadController::class, 'abortMultipartUpload']);
        Route::post('/notify-upload-complete', [AdminMediaUploadController::class, 'notifyUploadComplete']);
        Route::post('/sync-catalog', [AdminMediaUploadController::class, 'syncCatalog']);
    });

    // Administración de Usuarios y Privilegios de Catálogo
    Route::prefix('admin/users')->middleware('can:manage-users')->group(function () {
        Route::get('/', [AdminUserController::class, 'index']);
        Route::post('/', [AdminUserController::class, 'store']);
        Route::put('/{id}', [AdminUserController::class, 'update']);
        Route::delete('/{id}', [AdminUserController::class, 'destroy']);
    });
});
