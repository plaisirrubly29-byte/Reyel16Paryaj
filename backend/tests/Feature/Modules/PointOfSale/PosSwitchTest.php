<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Modules\PointOfSale\Http\Middleware\EnsurePosEnabled;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Interrupteur PDV_ENABLED (V2-H01, D-22) : tout le module en 404 tant qu'il est éteint, avant l'authentification.
 * Les routes de ce test sont déclarées ici seulement : elles reproduisent les deux groupes de routes du module.
 */
class PosSwitchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', EnsurePosEnabled::class])->get('/api/v1/pos/_switch-probe', fn () => response()->json(['ok' => true]));
        Route::middleware(['api', EnsurePosEnabled::class, 'auth:sanctum'])->get('/api/v1/admin/pos/_switch-probe', fn () => response()->json(['ok' => true]));
    }

    public function test_the_module_is_off_by_default(): void
    {
        $this->assertFalse((bool) config('pos.enabled'));
    }

    public function test_routes_answer_404_while_the_switch_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->getJson('/api/v1/pos/_switch-probe')->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }

    public function test_the_switch_answers_404_before_authentication(): void
    {
        config(['pos.enabled' => false]);

        // Sans session : 404 et non 401, pour ne pas révéler que le module existe.
        $this->getJson('/api/v1/admin/pos/_switch-probe')->assertNotFound();
    }

    public function test_routes_are_reachable_once_the_switch_is_on(): void
    {
        config(['pos.enabled' => true]);

        $this->getJson('/api/v1/pos/_switch-probe')->assertOk()->assertJsonPath('ok', true);
        // Allumé, l'authentification reprend la main.
        $this->getJson('/api/v1/admin/pos/_switch-probe')->assertUnauthorized();
    }
}
