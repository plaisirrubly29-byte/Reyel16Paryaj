<?php

namespace Tests\Feature\Modules\IdentityAccess;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Administration sur son sous-domaine (ADMIN_HOST, ex. bo.reyel16paryaj.com). */
class AdminHostTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = 'http://bo.example.test';

    private const SITE = 'http://example.test';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['identity.admin_host' => 'bo.example.test']);
        // Les deux noms sont first-party (SANCTUM_STATEFUL_DOMAINS en Production) : la connexion ouvre une session.
        config(['sanctum.stateful' => [...config('sanctum.stateful'), 'example.test', 'bo.example.test']]);
    }

    private function staff(): User
    {
        return User::factory()->withRole(RoleSlug::SuperAdmin)->create(['phone' => '34000001', 'password' => 'motdepasse123']);
    }

    private function player(): User
    {
        return User::factory()->create(['phone' => '34000002', 'password' => 'motdepasse123']);
    }

    /** Connexion depuis la page servie par $site (en-tête Origin du navigateur). */
    private function login(string $site, string $phone): TestResponse
    {
        return $this->withHeader('Origin', $site)->postJson($site.'/api/v1/auth/login', ['phone' => $phone, 'password' => 'motdepasse123']);
    }

    public function test_the_admin_api_only_answers_on_the_admin_host(): void
    {
        $admin = $this->staff();

        $this->actingAsVerifiedAdmin($admin)->getJson(self::SITE.'/api/v1/admin/alerts')->assertNotFound();
        $this->app['auth']->forgetGuards();
        // Sans session non plus : « introuvable », pas « non connecté » (rien ne trahit l'API sur le site des joueurs).
        $this->getJson(self::SITE.'/api/v1/admin/alerts')->assertNotFound();
        $this->actingAsVerifiedAdmin($admin)->getJson(self::ADMIN.'/api/v1/admin/alerts')->assertOk();
    }

    public function test_staff_log_in_on_the_admin_host_only(): void
    {
        $this->staff();

        $this->login(self::SITE, '34000001')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'admin_site_required');
        $this->assertGuest('web');

        $this->login(self::ADMIN, '34000001')
            ->assertOk()
            ->assertJsonPath('data.is_admin', true);
    }

    public function test_players_cannot_log_in_or_register_on_the_admin_host(): void
    {
        $this->player();

        // Même réponse qu'un mauvais identifiant : rien ne révèle le compte sur le sous-domaine.
        $this->login(self::ADMIN, '34000002')
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_credentials');
        $this->assertGuest('web');

        $this->postJson(self::ADMIN.'/api/v1/auth/register', [])->assertNotFound();

        $this->login(self::SITE, '34000002')->assertOk();
    }

    public function test_without_admin_host_there_is_a_single_site(): void
    {
        config(['identity.admin_host' => '']);
        $admin = $this->staff();

        $this->login(self::SITE, '34000001')->assertOk();
        $this->actingAsVerifiedAdmin($admin)->getJson(self::SITE.'/api/v1/admin/alerts')->assertOk();
    }
}
