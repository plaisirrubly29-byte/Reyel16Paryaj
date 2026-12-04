<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Services\Totp;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Deux protections ajoutées au module IdentityAccess pour les comptes des points de vente (V2-H05-2, J5) : jamais de
 * rôle admin sur un compte PDV ; la réinitialisation du MFA ferme toutes les sessions ouvertes du compte.
 */
class PosAccountProtectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
    }

    /** @return array<string, array{AccountType}> */
    public static function posAccounts(): array
    {
        return ['Admin PDV' => [AccountType::PosAdmin], 'caissier' => [AccountType::Cashier]];
    }

    #[DataProvider('posAccounts')]
    public function test_a_pos_account_never_receives_an_admin_role(AccountType $type): void
    {
        $account = User::factory()->create(['account_type' => $type]);

        $this->actingAsVerifiedAdmin($this->superAdmin)
            ->putJson("/api/v1/admin/users/{$account->id}/roles", ['roles' => ['support'], 'reason' => 'Test des rôles'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'pos_account_no_role');

        $this->assertFalse($account->fresh()->isAdmin());
    }

    public function test_a_player_can_still_be_given_a_role(): void
    {
        $player = User::factory()->create();

        $this->actingAsVerifiedAdmin($this->superAdmin)
            ->putJson("/api/v1/admin/users/{$player->id}/roles", ['roles' => ['support'], 'reason' => 'Test des rôles'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk();
    }

    #[DataProvider('posAccounts')]
    public function test_resetting_the_mfa_closes_every_open_session(AccountType $type): void
    {
        config(['session.driver' => 'database']);
        $account = User::factory()->create(['account_type' => $type]);
        $account->forceFill(['mfa_secret' => Totp::generateSecret(), 'mfa_confirmed_at' => now()])->save();
        $other = User::factory()->create();

        // Deux appareils du compte (dont celui qui a été perdu) et la session d'un autre compte.
        foreach ([[$account, 'perdu'], [$account, 'bureau'], [$other, 'autre']] as [$user, $id]) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        }

        $this->actingAsVerifiedAdmin($this->superAdmin)
            ->deleteJson("/api/v1/admin/users/{$account->id}/mfa", ['reason' => 'Téléphone perdu, identité vérifiée'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertNoContent();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $account->id)->count());
        $this->assertSame(1, DB::table('sessions')->where('user_id', $other->id)->count());
    }
}
