<?php

use App\Modules\PointOfSale\Http\Controllers\PosAuditLogController;
use App\Modules\PointOfSale\Http\Controllers\PosOutletController;
use App\Modules\PointOfSale\Http\Controllers\PosSettingsController;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosAccount;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use App\Modules\PointOfSale\Http\Middleware\ResolvePosOutlet;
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

// Espaces Admin PDV et Caissier : comptes des points de vente seulement (404 pour tout autre compte), MFA obligatoire
// (V2-H03). Périmètre lu côté serveur (PosAccess) : toute route d'un PDV se déclare sous /outlets/{outlet} avec
// ResolvePosOutlet (V2-H04, choix I2), et ses sous-ressources avec ->scopeBindings().
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa', EnsurePosAccount::class])->prefix('pos')->group(function () {
    Route::get('/outlets', [PosOutletController::class, 'index']);

    Route::middleware(ResolvePosOutlet::class)->prefix('outlets/{outlet}')->group(function () {
        Route::get('/', [PosOutletController::class, 'show']);
        Route::get('/audit-logs', [PosAuditLogController::class, 'index']);
    });
});
