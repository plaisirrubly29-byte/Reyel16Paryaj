<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosWithdrawalApprovals;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/**
 * Validation d'un retrait au guichet par l'Admin du PDV (V2-H12, spec § 2.4, décidé le 10/12) : demande du caissier,
 * validation (code MFA + motif) ou refus (motif), jamais sur sa propre demande, rattachée au PDV (remplacement de
 * l'Admin), affichée dans les alertes.
 */
class PosWithdrawalApprovalTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private const REASON = 'Pièce et visage vérifiés';

    private User $superAdmin;

    private User $admin;

    private string $secret;

    private User $cashier;

    private User $player;

    private PosOutlet $outlet;

    private PosRegister $register;

    private User $otherAdmin;

    private PosOutlet $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'payments.withdrawals.enabled' => true, 'pos.withdrawal_codes.key' => self::KEY]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->secret = Totp::generateSecret();
        $this->admin = $this->posAdmin('Paul Admin', $this->secret);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->player = User::factory()->create(['name' => 'Marie Dupont', 'kyc_status' => KycStatus::Approved]);
        $this->player->profile()->create(['first_name' => 'Marie', 'last_name' => 'Dupont', 'birth_date' => '1990-01-01', 'country' => 'HT']);
        KycSubmission::create(['user_id' => $this->player->id, 'document_type' => 'cin', 'status' => 'approved',
            'decided_by' => $this->superAdmin->id, 'decided_at' => now()->subDay(), 'decision_reason' => 'Pièce lisible']);

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active', 'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->otherAdmin = $this->posAdmin('Autre Admin', Totp::generateSecret());
        $this->other = PosOutlet::create(['code' => 'PDV-0002', 'name' => 'Pétion-Ville', 'status' => 'active', 'admin_user_id' => $this->otherAdmin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = $this->registerFor($this->cashier, 'C1');
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 10_000);
    }

    public function test_the_cashier_asks_once_and_sees_the_request_waiting(): void
    {
        $code = $this->issue(1_500_00);

        $first = $this->ask($code)->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount_minor', 1_500_00);
        // Une seconde demande renvoie la même : pas de doublon.
        $this->ask($code)->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, PosWithdrawalApproval::count());

        $this->lookup($code)->assertOk()->assertJsonPath('data.approval.status', 'pending')->assertJsonPath('data.approval.decided_by', null);
        $log = AuditLog::where('action', AuditAction::PosWithdrawalApprovalRequested)->sole();
        $this->assertSame($this->cashier->id, $log->actor_id);
        // Le code en clair n'est écrit nulle part.
        $this->assertStringNotContainsString($code, json_encode(DB::table('pos_withdrawal_approvals')->get()));
    }

    public function test_no_request_below_the_threshold(): void
    {
        DB::table('pos_setting_versions')->insert(['version' => 1, 'values' => json_encode(['withdrawal_approval_threshold_minor' => 2_000_00]),
            'changes' => '{}', 'reason' => 'Seuil de test', 'created_by' => $this->superAdmin->id, 'created_at' => now()]);

        $this->ask($this->issue(2_000_00))->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_approval_not_required');
        $this->ask($this->issue(2_000_01))->assertCreated();
    }

    public function test_a_wrong_code_counts_like_a_lookup(): void
    {
        $this->ask('9999999999')->assertStatus(422)->assertJsonPath('error.code', 'withdrawal_code_invalid');
        $this->assertSame(1, AuditLog::where('action', AuditAction::PosWithdrawalCodeRefused)->count());
        $this->assertSame(0, PosWithdrawalApproval::count());
    }

    public function test_the_outlet_admin_approves_with_his_mfa_code_and_a_reason(): void
    {
        $code = $this->issue(1_500_00);
        $id = $this->ask($code)->json('data.id');

        $this->decide($id, 'approve')->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.decided_by', 'Paul Admin')
            ->assertJsonPath('data.reason', self::REASON);

        $this->lookup($code)->assertOk()->assertJsonPath('data.approval.status', 'approved')->assertJsonPath('data.approval.decided_by', 'Paul Admin');
        $this->assertTrue(app(PosWithdrawalApprovals::class)->isApproved(PosWithdrawalCode::sole()));
        $log = AuditLog::where('action', AuditAction::PosWithdrawalApprovalApproved)->sole();
        $this->assertSame([$this->admin->id, self::REASON], [$log->actor_id, $log->reason]);

        // Déjà traitée ; et une nouvelle demande renvoie la validation.
        $this->decide($id, 'refuse')->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_approval_decided');
        $this->ask($code)->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_a_wrong_or_replayed_mfa_code_approves_nothing(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');

        $this->decide($id, 'approve', mfa: '000000')->assertStatus(422)->assertJsonPath('error.code', 'invalid_mfa_code');
        $this->assertSame('pending', PosWithdrawalApproval::sole()->status);

        $mfa = $this->totp();
        $this->decide($id, 'approve', mfa: $mfa)->assertOk();
        $second = $this->ask($this->issue(1_600_00))->json('data.id');
        $this->decide($second, 'approve', mfa: $mfa)->assertStatus(422)->assertJsonPath('error.code', 'invalid_mfa_code');
    }

    public function test_a_reason_is_required_and_the_mfa_code_has_six_digits(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');

        $this->decide($id, 'approve', reason: 'Ok')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->decide($id, 'approve', mfa: '12345')->assertUnprocessable()->assertJsonValidationErrors('code', 'error.details');
        $this->decide($id, 'refuse', reason: '')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->assertSame('pending', PosWithdrawalApproval::sole()->status);
    }

    public function test_a_refusal_lets_the_cashier_ask_again(): void
    {
        $code = $this->issue(1_500_00);
        $id = $this->ask($code)->json('data.id');

        $this->decide($id, 'refuse', reason: 'Visage différent de la photo')->assertOk()->assertJsonPath('data.status', 'refused');
        $this->lookup($code)->assertJsonPath('data.approval.status', 'refused')->assertJsonPath('data.approval.reason', 'Visage différent de la photo');
        $this->assertFalse(app(PosWithdrawalApprovals::class)->isApproved(PosWithdrawalCode::sole()));
        $this->assertNull($this->admin->fresh()->mfa_last_used_step); // refus : pas de code MFA

        $this->ask($code)->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame(2, PosWithdrawalApproval::count());
    }

    public function test_nobody_approves_his_own_request(): void
    {
        $own = $this->registerFor($this->admin, 'C2');
        app(PosCashSessionService::class)->open($this->admin, $own, 0);
        $id = $this->ask($this->issue(1_500_00), $own, $this->admin)->assertCreated()->json('data.id');

        $this->decide($id, 'approve')->assertForbidden()->assertJsonPath('error.code', 'withdrawal_approval_own');
        $this->decide($id, 'refuse')->assertForbidden();
        $this->assertNull($this->admin->fresh()->mfa_last_used_step);
        $this->assertFalse($this->alerts()->json('data.withdrawal_approvals.0.can_decide'));

        // Les deux tentatives sont enregistrées (spec § 14), avec la demande visée.
        $refusals = AuditLog::where('action', AuditAction::PosAdminActionRefused)->orderBy('id')->get();
        $this->assertSame([['approve', 'withdrawal_approval_own'], ['refuse', 'withdrawal_approval_own']],
            $refusals->map(fn (AuditLog $log) => [$log->metadata['action'], $log->metadata['code']])->all());
        $this->assertSame((int) $id, (int) $refusals[0]->metadata['approval_id']);
    }

    public function test_an_admin_who_read_the_code_at_his_register_never_decides(): void
    {
        $code = $this->issue(1_500_00);
        $id = $this->ask($code)->assertCreated()->json('data.id');

        // Le client passe à la caisse où l'Admin sert aussi : sa relecture lui renvoie la demande de Jean.
        $own = $this->registerFor($this->admin, 'C2');
        app(PosCashSessionService::class)->open($this->admin, $own, 0);
        $this->ask($code, $own, $this->admin)->assertOk()->assertJsonPath('data.id', $id);

        $this->assertFalse($this->alerts()->json('data.withdrawal_approvals.0.can_decide'));
        $this->decide($id, 'approve')->assertForbidden()->assertJsonPath('error.code', 'withdrawal_approval_own');
        $this->assertNull($this->admin->fresh()->mfa_last_used_step);
        $this->assertSame('pending', PosWithdrawalApproval::sole()->status);
    }

    public function test_the_cashier_of_another_register_follows_the_request_once_he_read_the_code(): void
    {
        $code = $this->issue(1_500_00);
        $id = $this->ask($code)->json('data.id');

        $colleague = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Rose Caissière']);
        PosStaff::create(['user_id' => $colleague->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $second = $this->registerFor($colleague, 'C2');
        app(PosCashSessionService::class)->open($colleague, $second, 0);

        // Sans avoir lu le code : 404, comme une demande inexistante.
        $this->state($id, register: $second, by: $colleague)->assertNotFound();

        // Le client passe à la caisse C2 : la demande de C1 est renvoyée et l'écran de C2 la suit jusqu'à la décision.
        $this->ask($code, $second, $colleague)->assertOk()->assertJsonPath('data.id', $id);
        $this->state($id, register: $second, by: $colleague)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->decide($id, 'approve')->assertOk();
        $this->state($id, register: $second, by: $colleague)->assertOk()->assertJsonPath('data.status', 'approved');

        // La route n'est pas liée à la caisse : une caisse d'un autre PDV dans l'adresse reste refusée.
        $foreign = PosRegister::create(['outlet_id' => $this->other->id, 'code' => 'C9', 'name' => 'Caisse C9', 'status' => 'active']);
        $this->state($id, register: $foreign, by: $colleague)->assertNotFound();
    }

    public function test_an_expired_or_cancelled_withdrawal_cannot_be_approved_and_leaves_the_alerts(): void
    {
        $code = $this->issue(1_500_00);
        $id = $this->ask($code)->assertJsonPath('data.still_valid', true)->json('data.id');
        $this->assertCount(1, $this->alerts()->json('data.withdrawal_approvals'));

        PaymentTransaction::sole()->forceFill(['status' => PaymentStatus::Cancelled])->save();

        // L'écran du caissier l'apprend : la demande reste « pending » en base, mais n'est plus valable.
        $this->state($id, poll: true)->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.still_valid', false);

        $this->decide($id, 'approve')->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_code_unusable');
        $this->assertSame([], $this->alerts()->json('data.withdrawal_approvals'));
        $this->assertFalse(app(PosWithdrawalApprovals::class)->isApproved(PosWithdrawalCode::sole()));
        // Le refus reste possible : la demande est close proprement.
        $this->decide($id, 'refuse', reason: 'Retrait annulé par le joueur')->assertOk();
    }

    public function test_only_the_admin_of_this_outlet_decides(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');

        $this->decide($id, 'approve', user: $this->cashier)->assertForbidden();
        $this->decide($id, 'approve', user: $this->otherAdmin)->assertNotFound();
        // Demande d'un autre PDV appelée depuis son propre PDV : introuvable.
        $this->decide($id, 'approve', user: $this->otherAdmin, outlet: $this->other)->assertNotFound();
        $this->assertSame('pending', PosWithdrawalApproval::sole()->status);
    }

    public function test_a_new_outlet_admin_receives_the_pending_requests(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');
        $newSecret = Totp::generateSecret();
        $newAdmin = $this->posAdmin('Nouvelle Admin', $newSecret);
        $this->outlet->forceFill(['admin_user_id' => $newAdmin->id])->save();

        $this->decide($id, 'approve', user: $this->admin)->assertNotFound();
        $this->assertCount(1, $this->alerts($newAdmin)->json('data.withdrawal_approvals'));
        $this->decide($id, 'approve', user: $newAdmin, mfa: Totp::codeAt($newSecret, intdiv(time(), Totp::PERIOD)))->assertOk()
            ->assertJsonPath('data.decided_by', 'Nouvelle Admin');
    }

    public function test_the_alert_shows_what_the_admin_must_compare(): void
    {
        $this->ask($this->issue(1_500_00));

        $alerts = $this->alerts()->assertJsonPath('meta.count', 1);
        $item = $alerts->json('data.withdrawal_approvals.0');
        $this->assertSame([1_500_00, 'HTG', 'Marie Dupont', '1990-01-01', 'Carte d’identification nationale (CIN)', 'C1', 'Jean Caissier', true], [
            $item['amount_minor'], $item['currency'], $item['customer']['full_name'], $item['customer']['birth_date'],
            $item['document'], $item['register']['code'], $item['requested_by']['name'], $item['can_decide'],
        ]);
        $this->assertArrayNotHasKey('phone', $item['customer']);
    }

    public function test_a_decision_never_changes_and_a_request_is_never_deleted(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');
        $this->decide($id, 'refuse', reason: 'Pièce non présentée')->assertOk();
        $approval = PosWithdrawalApproval::sole();

        $this->assertThrows(fn () => $approval->delete(), LogicException::class);
        $this->assertThrows(fn () => $approval->forceFill(['status' => 'approved'])->save(), LogicException::class);

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ([
            "UPDATE pos_withdrawal_approvals SET status = 'approved'",
            'DELETE FROM pos_withdrawal_approvals',
            'TRUNCATE pos_withdrawal_approvals',
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('se décide une seule fois', $e->getMessage());
            }
        }
        // Deux demandes en attente pour le même code : refusées par l'index unique, même sans passer par le service.
        $code = PosWithdrawalCode::sole();
        $row = ['withdrawal_code_id' => $code->id, 'outlet_id' => $this->outlet->id, 'register_id' => $this->register->id,
            'requested_by' => $this->cashier->id, 'amount_minor' => 100, 'currency' => 'HTG', 'status' => 'pending'];
        DB::table('pos_withdrawal_approvals')->insert($row);
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('pos_withdrawal_approvals')->insert($row)), QueryException::class);
    }

    public function test_the_cashier_follows_the_decision_without_writing_anything(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');
        $before = AuditLog::count();

        $this->state($id)->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.decided_by', null);
        $this->decide($id, 'approve')->assertOk();
        $after = AuditLog::count();

        $state = $this->state($id, poll: true)->assertOk()->assertJsonPath('data.status', 'approved')->json('data');
        $this->assertSame('Paul Admin', $state['decided_by']);
        // Seulement l'état : ni le client, ni le code, ni la référence.
        $this->assertSame(['id', 'status', 'amount_minor', 'currency', 'requested_at', 'decided_by', 'decided_at', 'reason', 'still_valid'], array_keys($state));
        $this->assertTrue($state['still_valid']);
        // Lire l'état n'écrit rien dans le journal.
        $this->assertSame($after, AuditLog::count());
        $this->assertGreaterThan($before, $after);
    }

    public function test_the_state_stays_on_its_register_and_needs_the_withdrawal_permission(): void
    {
        $id = $this->ask($this->issue(1_500_00))->json('data.id');

        // Autre caisse du même PDV : comme une demande inexistante.
        $colleague = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $colleague->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $c2 = $this->registerFor($colleague, 'C2');
        $this->state($id, register: $c2, by: $colleague)->assertNotFound();
        $this->state('999999')->assertNotFound();

        // Attribué à la caisse mais sans la permission « Retrait » : refusé et tracé.
        $viewer = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $viewer->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $assignment = PosRegisterAssignment::create(['register_id' => $this->register->id, 'user_id' => $viewer->id, 'assigned_by' => $this->superAdmin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::View, 'granted_by' => $this->superAdmin->id]);
        $this->state($id, by: $viewer)->assertForbidden()->assertJsonPath('error.code', 'operation_not_permitted');

        // Admin d'un autre PDV : introuvable.
        $this->forget();
        $this->actingAsVerifiedAdmin($this->otherAdmin)
            ->getJson("/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/withdrawal-approvals/{$id}")->assertNotFound();
    }

    // ---------------------------------------------------------------- Aides

    private function posAdmin(string $name, string $secret): User
    {
        return User::factory()->create(['account_type' => AccountType::PosAdmin, 'name' => $name, 'mfa_secret' => $secret, 'mfa_confirmed_at' => now()]);
    }

    private function registerFor(User $user, string $code): PosRegister
    {
        $register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => $code, 'name' => "Caisse {$code}", 'status' => 'active']);
        $assignment = PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $this->superAdmin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->superAdmin->id]);

        return $register;
    }

    private function issue(int $amount): string
    {
        $transaction = PaymentTransaction::create(['user_id' => $this->player->id, 'provider' => PosWithdrawalCodes::PROVIDER, 'direction' => PaymentDirection::Payout,
            'status' => PaymentStatus::Pending, 'amount_minor' => $amount, 'currency' => 'HTG', 'reference' => 'wd_'.Str::lower(Str::random(12))]);

        return app(PosWithdrawalCodes::class)->issue($transaction, $this->outlet);
    }

    /** Code MFA de l'application, à l'heure réelle comme le contrôle (Totp::verify). */
    private function totp(): string
    {
        return Totp::codeAt($this->secret, intdiv(time(), Totp::PERIOD));
    }

    private function lookup(string $code): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($this->cashier)
            ->postJson("/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/withdrawal-codes/lookup", ['code' => $code]);
    }

    private function ask(string $code, ?PosRegister $register = null, ?User $by = null): TestResponse
    {
        $this->forget();
        $register ??= $this->register;

        return $this->actingAsVerifiedAdmin($by ?? $this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$register->id}/withdrawal-approvals", ['code' => $code],
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function state(string $id, bool $poll = false, ?PosRegister $register = null, ?User $by = null): TestResponse
    {
        $this->forget();
        $register ??= $this->register;

        return $this->actingAsVerifiedAdmin($by ?? $this->cashier)
            ->getJson("/api/v1/pos/outlets/{$this->outlet->id}/registers/{$register->id}/withdrawal-approvals/{$id}".($poll ? '?poll=1' : ''));
    }

    private function decide(string $id, string $decision, ?string $mfa = null, ?string $reason = null, ?User $user = null, ?PosOutlet $outlet = null): TestResponse
    {
        $this->forget();
        $user ??= $this->admin;
        $outlet ??= $this->outlet;
        $body = ['reason' => $reason ?? self::REASON] + ($decision === 'approve' ? ['code' => $mfa ?? $this->totp()] : []);

        return $this->actingAsVerifiedAdmin($user)->postJson("/api/v1/pos/outlets/{$outlet->id}/withdrawal-approvals/{$id}/{$decision}", $body,
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function alerts(?User $user = null): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($user ?? $this->admin)->getJson("/api/v1/pos/outlets/{$this->outlet->id}/alerts")->assertOk();
    }

    private function forget(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
