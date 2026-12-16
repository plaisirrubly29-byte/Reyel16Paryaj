<?php

use App\Modules\PointOfSale\Http\Controllers\AdminPosAccountController;
use App\Modules\PointOfSale\Http\Controllers\AdminPosCashSessionController;
use App\Modules\PointOfSale\Http\Controllers\AdminPosOperationController;
use App\Modules\PointOfSale\Http\Controllers\AdminPosOutletController;
use App\Modules\PointOfSale\Http\Controllers\AdminPosRegisterBlockController;
use App\Modules\PointOfSale\Http\Controllers\AdminPosRegisterController;
use App\Modules\PointOfSale\Http\Controllers\PosAlertController;
use App\Modules\PointOfSale\Http\Controllers\PosAuditLogController;
use App\Modules\PointOfSale\Http\Controllers\PosCashSessionController;
use App\Modules\PointOfSale\Http\Controllers\PosDepositController;
use App\Modules\PointOfSale\Http\Controllers\PosOperationController;
use App\Modules\PointOfSale\Http\Controllers\PosOutletController;
use App\Modules\PointOfSale\Http\Controllers\PosPlayerWithdrawalController;
use App\Modules\PointOfSale\Http\Controllers\PosRegisterController;
use App\Modules\PointOfSale\Http\Controllers\PosSettingsController;
use App\Modules\PointOfSale\Http\Controllers\PosStatisticsController;
use App\Modules\PointOfSale\Http\Controllers\PosWithdrawalApprovalController;
use App\Modules\PointOfSale\Http\Controllers\PosWithdrawalController;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosAccount;
use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use App\Modules\PointOfSale\Http\Middleware\ResolvePosOutlet;
use Illuminate\Support\Facades\Route;

/*
| Module : PointOfSale (points de vente, D-22, phase V2-H)
| Routes chargées par routes/api.php sous le préfixe /api/v1. 404 tant que PDV_ENABLED=false.
| Toute route du module se déclare dans l'un de ces trois groupes, jamais en dehors : l'interrupteur passe en premier.
*/

// Super Admin : PDV, Admin PDV, caissiers, blocages, paramètres (permissions pos.*, lignes de la matrice).
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa'])->prefix('admin/pos')->group(function () {
    // Paramètres des points de vente (V2-H08) : modification réservée au Super Admin (pos.manage, V2-H05), avec motif.
    Route::get('/settings', [PosSettingsController::class, 'show'])->middleware('permission:pos.view');
    Route::get('/settings/versions', [PosSettingsController::class, 'versions'])->middleware('permission:pos.view');
    Route::put('/settings', [PosSettingsController::class, 'update'])->middleware(['permission:pos.manage', 'idempotent']);

    // Points de vente et Admin PDV (V2-H05) : créés inactifs ; statut et Admin PDV avec motif.
    Route::get('/outlets', [AdminPosOutletController::class, 'index'])->middleware('permission:pos.view');
    Route::post('/outlets', [AdminPosOutletController::class, 'store'])->middleware(['permission:pos.manage', 'idempotent']);
    Route::get('/outlets/{outlet}', [AdminPosOutletController::class, 'show'])->whereNumber('outlet')->middleware('permission:pos.view');
    Route::patch('/outlets/{outlet}', [AdminPosOutletController::class, 'update'])->whereNumber('outlet')->middleware(['permission:pos.manage', 'idempotent']);
    Route::post('/outlets/{outlet}/status', [AdminPosOutletController::class, 'status'])->whereNumber('outlet')->middleware(['permission:pos.manage', 'idempotent']);
    Route::put('/outlets/{outlet}/admin', [AdminPosOutletController::class, 'admin'])->whereNumber('outlet')->middleware(['permission:pos.manage', 'idempotent']);

    // Comptes Admin PDV et caissiers (V2-H05-2) : créés par le Super Admin seul (spec § 1.2), lien email pour le mot
    // de passe ; transfert et statut d'un caissier avec motif.
    Route::get('/accounts', [AdminPosAccountController::class, 'index'])->middleware('permission:pos.view');
    Route::post('/accounts', [AdminPosAccountController::class, 'store'])->middleware(['permission:pos.manage', 'idempotent']);
    Route::get('/accounts/{account}', [AdminPosAccountController::class, 'show'])->whereNumber('account')->middleware('permission:pos.view');
    Route::post('/accounts/{account}/transfer', [AdminPosAccountController::class, 'transfer'])->whereNumber('account')->middleware(['permission:pos.manage', 'idempotent']);
    Route::post('/accounts/{account}/status', [AdminPosAccountController::class, 'status'])->whereNumber('account')->middleware(['permission:pos.manage', 'idempotent']);

    // Caisses d'un PDV (V2-H06) : consultation ; attribution d'une caisse à l'Admin de ce PDV, par le Super Admin seul
    // (K4), avec motif. Caisse cherchée dans ce PDV seulement.
    Route::get('/outlets/{outlet}/registers', [AdminPosRegisterController::class, 'index'])->whereNumber('outlet')->middleware('permission:pos.view');
    Route::scopeBindings()->whereNumber(['outlet', 'register', 'user'])->group(function () {
        Route::put('/outlets/{outlet}/registers/{register}/assignments/{user}', [AdminPosRegisterController::class, 'assign'])->middleware(['permission:pos.manage', 'idempotent']);
        Route::delete('/outlets/{outlet}/registers/{register}/assignments/{user}', [AdminPosRegisterController::class, 'unassign'])->middleware(['permission:pos.manage', 'idempotent']);
    });

    // Blocages d'une caisse (V2-H07, spec § 6) : historique ; caisse entière ou une opération, levée ; motif obligatoire.
    Route::scopeBindings()->whereNumber(['outlet', 'register', 'block'])->group(function () {
        Route::get('/outlets/{outlet}/registers/{register}/blocks', [AdminPosRegisterBlockController::class, 'index'])->middleware('permission:pos.view');
        Route::post('/outlets/{outlet}/registers/{register}/blocks', [AdminPosRegisterBlockController::class, 'store'])->middleware(['permission:pos.manage', 'idempotent']);
        Route::post('/outlets/{outlet}/registers/{register}/blocks/{block}/lift', [AdminPosRegisterBlockController::class, 'lift'])->middleware(['permission:pos.manage', 'idempotent']);
    });

    // Sessions de caisse de tous les PDV (V2-H09) : consultation, filtre « écarts » ; fermeture forcée avec motif.
    Route::get('/sessions', [AdminPosCashSessionController::class, 'index'])->middleware('permission:pos.view');
    Route::get('/sessions/{session}', [AdminPosCashSessionController::class, 'show'])->whereNumber('session')->middleware('permission:pos.view');
    Route::post('/sessions/{session}/force-close', [AdminPosCashSessionController::class, 'forceClose'])->whereNumber('session')->middleware(['permission:pos.manage', 'idempotent']);

    // Journal des opérations au guichet de tous les PDV (V2-H20) : lecture seule, opérations réussies seulement.
    Route::get('/operations', [AdminPosOperationController::class, 'index'])->middleware('permission:pos.view');
    Route::get('/statistics', [PosStatisticsController::class, 'global'])->middleware('permission:pos.view'); // V2-H19
    Route::post('/statistics/export', [PosStatisticsController::class, 'exportGlobal'])->middleware(['permission:pos.view', 'throttle:pos-operations']); // Excel (.xlsx), tracé
    Route::get('/alerts', [PosAlertController::class, 'global'])->middleware('permission:pos.view'); // alertes de tous les PDV, lecture seule
});

// Espaces Admin PDV et Caissier : comptes des points de vente seulement (404 pour tout autre compte), MFA obligatoire
// (V2-H03). Périmètre lu côté serveur (PosAccess) : toute route d'un PDV se déclare sous /outlets/{outlet} avec
// ResolvePosOutlet (V2-H04, choix I2), et ses sous-ressources avec ->scopeBindings().
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active', 'mfa', EnsurePosAccount::class])->prefix('pos')->group(function () {
    Route::get('/outlets', [PosOutletController::class, 'index']);

    Route::middleware(ResolvePosOutlet::class)->prefix('outlets/{outlet}')->group(function () {
        Route::get('/', [PosOutletController::class, 'show']);
        Route::get('/audit-logs', [PosAuditLogController::class, 'index']);
        Route::get('/alerts', [PosAlertController::class, 'index']); // alertes de l'Admin du PDV (spec § 2.5, § 8)
        // Décision de l'Admin de ce PDV sur une demande de validation d'un retrait : code MFA + motif, ou motif.
        Route::post('/withdrawal-approvals/{approval}/approve', [PosWithdrawalApprovalController::class, 'approve'])->whereNumber('approval')->middleware(['throttle:pos-operations', 'idempotent']);
        Route::post('/withdrawal-approvals/{approval}/refuse', [PosWithdrawalApprovalController::class, 'refuse'])->whereNumber('approval')->middleware(['throttle:pos-operations', 'idempotent']);
        Route::get('/statistics', [PosStatisticsController::class, 'outlet']); // V2-H19 : Admin de ce PDV
        Route::post('/statistics/export', [PosStatisticsController::class, 'exportOutlet'])->middleware('throttle:pos-operations'); // Excel (.xlsx), Admin de ce PDV, tracé

        // Caisses, caissiers et attributions (V2-H06) : Admin de ce PDV seulement ; « mes caisses » pour tout compte.
        Route::get('/my-registers', [PosRegisterController::class, 'mine']);
        Route::get('/staff', [PosRegisterController::class, 'staff']);
        Route::get('/blocks', [PosRegisterController::class, 'blocks']); // V2-H07 : blocages en cours, lecture seule
        Route::get('/registers', [PosRegisterController::class, 'index']);
        Route::post('/registers', [PosRegisterController::class, 'store'])->middleware('idempotent');
        Route::scopeBindings()->whereNumber(['register', 'user'])->group(function () {
            Route::patch('/registers/{register}', [PosRegisterController::class, 'update'])->middleware('idempotent');
            Route::post('/registers/{register}/status', [PosRegisterController::class, 'status'])->middleware('idempotent');
            Route::put('/registers/{register}/assignments/{user}', [PosRegisterController::class, 'assign'])->middleware('idempotent');
            Route::delete('/registers/{register}/assignments/{user}', [PosRegisterController::class, 'unassign'])->middleware('idempotent');

            // Session de caisse du compte connecté sur cette caisse (V2-H09) : ouvrir, consulter, fermer.
            // Ouvrir, fermer et forcer la fermeture déplacent des espèces : même limite que les opérations (spec § 14.5).
            Route::get('/registers/{register}/session', [PosCashSessionController::class, 'current']);
            Route::post('/registers/{register}/session', [PosCashSessionController::class, 'open'])->middleware(['throttle:pos-operations', 'idempotent']);
            Route::post('/registers/{register}/session/close', [PosCashSessionController::class, 'close'])->middleware(['throttle:pos-operations', 'idempotent']);
            // Dépôt au guichet (V2-H11) : recherche du compte par téléphone (jeton), puis dépôt. Limite de débit par compte.
            Route::post('/registers/{register}/customers/lookup', [PosDepositController::class, 'lookup'])->middleware('throttle:pos-operations');
            Route::post('/registers/{register}/deposits', [PosDepositController::class, 'store'])->middleware(['throttle:pos-operations', 'idempotent']);
            // Retrait en point de vente (V2-H12) : lecture du code dicté par le client, avant le paiement. Limite de débit
            // par compte, et blocage de la caisse après trop de codes faux (PosWithdrawalCodes).
            Route::post('/registers/{register}/withdrawal-codes/lookup', [PosWithdrawalController::class, 'lookup'])->middleware('throttle:pos-operations');
            // Levée du blocage de la saisie des codes par l'Admin de ce PDV : code MFA + motif (décidé le 09/12).
            Route::post('/registers/{register}/withdrawal-codes/unlock', [PosWithdrawalController::class, 'unlock'])->middleware(['throttle:pos-operations', 'idempotent']);
            // Validation d'un retrait par l'Admin PDV (spec § 2.4, décidé le 10/12) : demande du caissier.
            Route::post('/registers/{register}/withdrawal-approvals', [PosWithdrawalApprovalController::class, 'store'])->middleware(['throttle:pos-operations', 'idempotent']);
            // État d'une demande, lecture seule (écran du caissier qui attend la décision).
            // Sans liaison à la caisse de l'adresse : le client a pu changer de caisse (contrôles dans show()).
            Route::get('/registers/{register}/withdrawal-approvals/{approval}', [PosWithdrawalApprovalController::class, 'show'])->whereNumber('approval')->withoutScopedBindings();
        });

        // Journal des opérations au guichet de ce PDV, pour son Admin (V2-H21) : lecture seule, opérations réussies.
        Route::get('/operations', [PosOperationController::class, 'index']);

        // Sessions du PDV, pour son Admin (V2-H09) : liste, fiche avec mouvements, fermeture forcée avec motif.
        Route::get('/sessions', [PosCashSessionController::class, 'index']);
        Route::scopeBindings()->whereNumber('session')->group(function () {
            Route::get('/sessions/{session}', [PosCashSessionController::class, 'show']);
            Route::post('/sessions/{session}/force-close', [PosCashSessionController::class, 'forceClose'])->middleware(['throttle:pos-operations', 'idempotent']);
        });
    });
});

// Joueur : retrait en point de vente (V2-H12, 1re partie). Comptes des PDV refusés par EnsurePosAccountScope (403),
// admins par PayoutService::reserve (not_a_player). Pas de « mfa » : comme les retraits MonCash et NatCash du joueur.
// Pas de middleware « idempotent » sur la demande : il garderait en base la réponse, donc le code en clair.
Route::middleware([EnsurePosEnabled::class, 'auth:sanctum', 'active'])->prefix('payments')->group(function () {
    Route::get('/point-of-sale/outlets', [PosPlayerWithdrawalController::class, 'outlets']);
    Route::post('/withdrawals/point-of-sale', [PosPlayerWithdrawalController::class, 'store'])->middleware('throttle:payments-withdrawal');
});
