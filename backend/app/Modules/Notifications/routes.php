<?php

use App\Modules\Notifications\Http\Controllers\NotificationController;
use Illuminate\Support\Facades\Route;

/*
| Module : Notifications (V2-E04)
| Routes chargées par routes/api.php sous le préfixe /api/v1.
| Joueur connecté : sa messagerie et ses canaux seulement (404 pour la notification d'un autre compte).
*/

Route::middleware(['auth:sanctum', 'active'])->prefix('me')->group(function () {
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->whereNumber('notification');
    Route::get('/notification-preferences', [NotificationController::class, 'preferences']);
    Route::put('/notification-preferences', [NotificationController::class, 'updatePreferences']);
});
