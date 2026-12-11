<?php

use App\Modules\PointOfSale\Http\Controllers\PosSettingsController;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use Illuminate\Support\Facades\Route;

/*
| Module : PointOfSale (points de vente, D-22, phase V2-H)
| Routes chargées par routes/api.php sous le préfixe /api/v1. 404 tant que PDV_ENABLED=false.
| Toute route du module se déclare dans l'un de ces deux groupes, jamais en dehors : l'interrupteur passe en premier.
*/

// Super Admin : PDV, Admin PDV, caissiers, blocages, paramètres (permissions pos.*, lignes de la matrice).
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa'])->prefix('admin/pos')->group(function () {
    // Paramètres des points de vente (V2-H08) : modification réservée au Super Admin (settings.update), avec motif.
    Route::get('/settings', [PosSettingsController::class, 'show'])->middleware('permission:settings.view');
    Route::get('/settings/versions', [PosSettingsController::class, 'versions'])->middleware('permission:settings.view');
    Route::put('/settings', [PosSettingsController::class, 'update'])->middleware(['permission:settings.update', 'idempotent']);
});

// Espaces Admin PDV et Caissier : périmètre limité aux PDV attribués, lu côté serveur. MFA obligatoire (V2-H03).
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa'])->prefix('pos')->group(function () {
    // Routes ajoutées à partir de V2-H06.
});
