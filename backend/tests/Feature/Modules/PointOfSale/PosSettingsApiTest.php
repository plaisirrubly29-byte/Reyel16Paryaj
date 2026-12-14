<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\PointOfSale\Models\PosSettingVersion;
use App\Modules\PointOfSale\Services\PosSettings;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Paramètres des points de vente (V2-H08, spec § 2.4 et § 5.2) : Super Admin seul, versionnés, audités. */
class PosSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pos.enabled' => true]);
        $this->seed(PermissionSeeder::class);
        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
    }

    /** @param array<string, mixed> $values */
    private function saveSettings(array $values, int $baseVersion = 0, ?User $admin = null, string $reason = 'Seuils fixés après avis juridique'): TestResponse
    {
        return $this->actingAsVerifiedAdmin($admin ?? $this->superAdmin)->putJson('/api/v1/admin/pos/settings', [
            'values' => $values,
            'base_version' => $baseVersion,
            'reason' => $reason,
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_defaults_are_the_cautious_behaviour_of_the_spec(): void
    {
        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/settings')
            ->assertOk()
            ->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.updated_by', null)
            ->assertJsonCount(count(PosSettings::DEFINITIONS), 'data.items')
            ->assertJsonPath('data.items.0.key', 'bearer_max_stake_minor')
            ->assertJsonPath('data.items.0.value', null)
            ->assertJsonPath('data.items.0.currency', 'HTG')
            ->assertJsonPath('data.items.0.unset_behaviour', 'Aucun ticket sans compte ne peut être vendu.');

        $this->assertSame([
            'bearer_max_stake_minor' => null,
            'bearer_id_threshold_minor' => null,
            'withdrawal_approval_threshold_minor' => null,
            'close_tolerance_minor' => 0,
            'claim_period_days' => null,
            'withdrawal_code_ttl_hours' => 24,
            'cancel_level1_minutes' => 10,
            'cancel_alert_threshold' => 5,
            'idle_logout_minutes' => 15,
        ], app(PosSettings::class)->values());
        $this->assertNull(app(PosSettings::class)->money('bearer_max_stake_minor'));
    }

    public function test_an_update_creates_an_audited_version_used_at_once(): void
    {
        $this->saveSettings(['bearer_max_stake_minor' => 5_000_00, 'withdrawal_code_ttl_hours' => 12])
            ->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.updated_by.id', (string) $this->superAdmin->id)
            ->assertJsonPath('data.items.0.value', 5_000_00)
            ->assertJsonPath('data.items.0.default', null);

        $version = PosSettingVersion::sole();
        $this->assertSame([
            'bearer_max_stake_minor' => ['from' => null, 'to' => 5_000_00],
            'withdrawal_code_ttl_hours' => ['from' => 24, 'to' => 12],
        ], $version->changes);

        $settings = app(PosSettings::class);
        $this->assertSame(12, $settings->value('withdrawal_code_ttl_hours'));
        $this->assertSame(5_000_00, $settings->money('bearer_max_stake_minor')?->minor);
        $this->assertSame('HTG', $settings->money('bearer_max_stake_minor')?->currency);

        $log = AuditLog::where('action', AuditAction::PosSettingsUpdated)->sole();
        $this->assertSame('Seuils fixés après avis juridique', $log->reason);
        $this->assertSame(['bearer_max_stake_minor' => null, 'withdrawal_code_ttl_hours' => 24], $log->before);
        $this->assertSame(['bearer_max_stake_minor' => 5_000_00, 'withdrawal_code_ttl_hours' => 12], $log->after);
        $this->assertSame($this->superAdmin->id, $log->actor_id);
    }

    public function test_a_threshold_can_be_unset_again_and_history_is_kept(): void
    {
        $this->saveSettings(['withdrawal_approval_threshold_minor' => 50_000_00])->assertOk();
        $this->saveSettings(['withdrawal_approval_threshold_minor' => null], baseVersion: 1, reason: 'Retour à la validation de tout retrait')->assertOk();

        $this->assertNull(app(PosSettings::class)->value('withdrawal_approval_threshold_minor'));
        // La version 1 n'est pas modifiée par la version 2.
        $this->assertSame(50_000_00, PosSettingVersion::where('version', 1)->sole()->values['withdrawal_approval_threshold_minor']);

        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/settings/versions')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.version', 2)
            ->assertJsonPath('data.0.reason', 'Retour à la validation de tout retrait')
            ->assertJsonPath('data.0.changes.0', [
                'key' => 'withdrawal_approval_threshold_minor',
                'label' => 'Retrait au-delà duquel l\'Admin PDV doit valider',
                'type' => 'money',
                'from' => 50_000_00,
                'to' => null,
            ])
            ->assertJsonPath('data.1.version', 1);
    }

    public function test_a_stale_base_version_is_refused_instead_of_overwriting(): void
    {
        $this->saveSettings(['cancel_level1_minutes' => 5])->assertOk();

        $this->saveSettings(['cancel_level1_minutes' => 15], baseVersion: 0)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'settings_changed')
            ->assertJsonPath('error.details.version', 1);

        $this->assertSame(1, PosSettingVersion::count());
        $this->assertSame(5, app(PosSettings::class)->value('cancel_level1_minutes'));
    }

    public function test_trapped_values_are_refused(): void
    {
        $refused = [
            'negative amount' => [['close_tolerance_minor' => -1], 'values.close_tolerance_minor'],
            'decimal amount' => [['bearer_max_stake_minor' => 12.5], 'values.bearer_max_stake_minor'],
            'amount as text' => [['bearer_max_stake_minor' => '100'], 'values.bearer_max_stake_minor'],
            'amount as boolean' => [['bearer_id_threshold_minor' => true], 'values.bearer_id_threshold_minor'],
            'huge amount' => [['bearer_max_stake_minor' => 10_000_000_001], 'values.bearer_max_stake_minor'],
            'zero delay' => [['claim_period_days' => 0], 'values.claim_period_days'],
            'zero code validity' => [['withdrawal_code_ttl_hours' => 0], 'values.withdrawal_code_ttl_hours'],
            'unset a value that has a default' => [['withdrawal_code_ttl_hours' => null], 'values.withdrawal_code_ttl_hours'],
            'unknown key (outlet)' => [['pdv_id' => 3], 'values'],
            'unknown key (role)' => [['role' => 'super_admin'], 'values'],
        ];

        foreach ($refused as $case => [$values, $error]) {
            $this->saveSettings($values)->assertUnprocessable()->assertJsonValidationErrors($error, 'error.details');
        }

        $this->saveSettings(['close_tolerance_minor' => 0])->assertUnprocessable()->assertJsonPath('error.code', 'no_change');
        $this->saveSettings(['close_tolerance_minor' => 100_00], reason: '')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->saveSettings([])->assertUnprocessable()->assertJsonValidationErrors('values', 'error.details');

        $this->assertSame(0, PosSettingVersion::count());
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosSettingsUpdated)->count());
    }

    public function test_only_the_super_admin_can_change_the_settings(): void
    {
        $compliance = User::factory()->withRole(RoleSlug::Compliance)->create();
        $operations = User::factory()->withRole(RoleSlug::Operations)->create();
        $player = User::factory()->create();

        $this->actingAsVerifiedAdmin($compliance)->getJson('/api/v1/admin/pos/settings')->assertOk();
        $this->saveSettings(['cancel_alert_threshold' => 3], admin: $compliance)->assertForbidden();
        $this->actingAsVerifiedAdmin($operations)->getJson('/api/v1/admin/pos/settings')->assertForbidden();
        $this->saveSettings(['cancel_alert_threshold' => 3], admin: $operations)->assertForbidden();
        $this->actingAs($player)->putJson('/api/v1/admin/pos/settings', [
            'values' => ['cancel_alert_threshold' => 3], 'base_version' => 0, 'reason' => 'Tentative d\'un joueur',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertForbidden();

        $this->assertSame(0, PosSettingVersion::count());
    }

    public function test_mfa_and_authentication_are_required(): void
    {
        $this->getJson('/api/v1/admin/pos/settings')->assertUnauthorized();

        // Super Admin connecté sans code MFA saisi, MFA des admins exigé (comme en Production) : refusé.
        config(['identity.mfa.admin_required' => true]);
        $this->actingAs($this->superAdmin)->withHeader('Origin', config('app.frontend_url'))
            ->getJson('/api/v1/admin/pos/settings')->assertForbidden();
    }

    public function test_the_routes_do_not_exist_while_the_module_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson('/api/v1/admin/pos/settings')->assertNotFound();
        $this->saveSettings(['cancel_alert_threshold' => 3])->assertNotFound();

        $this->assertSame(0, PosSettingVersion::count());
    }

    public function test_saving_locks_no_append_only_row(): void
    {
        // En Production, le compte de l'application n'a que SELECT et INSERT sur les tables en ajout seul : un
        // FOR UPDATE y serait refusé (voir AppendOnlyLocksTest).
        $locks = [];
        DB::listen(function (QueryExecuted $query) use (&$locks) {
            if (preg_match('/from\s+"?pos_setting_versions"?\b.*\bfor\s+(update|share|no key update|key share)\b/is', $query->sql)) {
                $locks[] = $query->sql;
            }
        });

        $settings = app(PosSettings::class);
        $settings->update($this->superAdmin, ['claim_period_days' => 30], 'Délai de réclamation fixé', 0);
        $settings->update($this->superAdmin, ['claim_period_days' => 60], 'Délai de réclamation allongé', 1);

        $this->assertSame([], $locks);
    }

    public function test_versions_cannot_be_changed_deleted_or_truncated_in_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Déclencheurs PostgreSQL : base PostgreSQL requise.');
        }

        app(PosSettings::class)->update($this->superAdmin, ['claim_period_days' => 30], 'Délai de réclamation fixé', 0);

        foreach ([
            'UPDATE pos_setting_versions SET reason = \'modifié\'',
            'DELETE FROM pos_setting_versions',
            'TRUNCATE pos_setting_versions',
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('ajout seul', $e->getMessage());
            }
        }

        $this->assertSame(1, PosSettingVersion::count());
    }
}
