<?php

namespace Tests\Feature\Modules\Admin;

use App\Models\User;
use App\Modules\Admin\Http\Resources\TicketVerificationCopyResource;
use App\Modules\Admin\Models\TicketVerificationCopy;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Betting\Enums\BetTicketStatus;
use App\Modules\Betting\Models\BetTicket;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Modules\Betting\BuildsBetTickets;
use Tests\TestCase;

/** Copie de vérification d'un ticket, non encaissable : Super Admin seul, motif et format, auditée. */
class TicketVerificationCopyApiTest extends TestCase
{
    use BuildsBetTickets;
    use RefreshDatabase;

    private User $superAdmin;

    private BetTicket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create(['name' => 'Rose Admin']);
        $player = User::factory()->create(['name' => 'Ana Joueuse', 'phone' => '34123456', 'email' => 'ana@example.com']);
        // Ticket gagnant : la copie ne doit jamais permettre d'encaisser ce gain.
        $this->ticket = $this->ticket($player, ['status' => BetTicketStatus::Won, 'payout_minor' => 205_00, 'settled_at' => now()]);
        $this->select($this->ticket, $this->market());
    }

    /** @param array<string, mixed> $body */
    private function printCopy(array $body = ['format' => 'a4', 'reason' => 'Litige avec le joueur'], ?User $admin = null): TestResponse
    {
        return $this->actingAsVerifiedAdmin($admin ?? $this->superAdmin)
            ->postJson("/api/v1/admin/tickets/{$this->ticket->id}/verification-copies", $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function test_a_copy_is_numbered_recorded_and_audited_with_reason_and_format(): void
    {
        $this->printCopy()
            ->assertCreated()
            ->assertJsonPath('data.copy.number', 1)
            ->assertJsonPath('data.copy.format', 'a4')
            ->assertJsonPath('data.copy.reason', 'Litige avec le joueur')
            ->assertJsonPath('data.copy.printed_by.name', 'Rose Admin')
            ->assertJsonPath('data.ticket.reference', $this->ticket->reference)
            ->assertJsonPath('data.ticket.status', 'won')
            ->assertJsonPath('data.ticket.payout', ['minor' => 205_00, 'currency' => 'HTG'])
            ->assertJsonPath('data.ticket.selections.0.event.name', 'Everton – Chelsea')
            ->assertJsonPath('data.ticket.counter_payment', null);

        $this->printCopy(['format' => '58mm', 'reason' => 'Contrôle interne'])->assertCreated()->assertJsonPath('data.copy.number', 2);

        $this->assertSame([1, 2], TicketVerificationCopy::orderBy('id')->pluck('copy_number')->all());

        $logs = AuditLog::where('action', AuditAction::TicketCopyPrinted)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('Litige avec le joueur', $logs[0]->reason);
        $this->assertSame(['copy_number' => 1, 'format' => 'a4'], $logs[0]->after);
        $this->assertSame(['copy_number' => 2, 'format' => '58mm'], $logs[1]->after);
        $this->assertSame($this->superAdmin->id, $logs[0]->actor_id);
    }

    public function test_the_copy_contains_no_payment_secret_and_only_a_masked_account(): void
    {
        $response = $this->printCopy()->assertCreated();

        // Liste fermée : exactement ces champs, rien de plus (pas de code de vérification, QR, jeton ni secret).
        $this->assertSame(['copy', 'ticket'], array_keys($response->json('data')));
        $this->assertSame([
            'reference', 'type', 'status', 'live', 'placed_at', 'settled_at', 'stake', 'total_odds', 'potential_payout',
            'payout', 'rules_version', 'player', 'selections', 'counter_payment',
        ], array_keys($response->json('data.ticket')));
        $this->assertSame(['name', 'account'], array_keys($response->json('data.ticket.player')));
        $this->assertSame(TicketVerificationCopyResource::maskedAccount($this->ticket->user_id), $response->json('data.ticket.player.account'));
        $this->assertStringStartsWith('••••', $response->json('data.ticket.player.account'));

        // Aucun champ, à aucun niveau, qui ressemble à un secret de paiement ou à une donnée de contact.
        $keys = [];
        $data = $response->json('data');
        $collect = function (array $node) use (&$collect, &$keys): void {
            foreach ($node as $key => $value) {
                $keys[] = strtolower((string) $key);
                if (is_array($value)) {
                    $collect($value);
                }
            }
        };
        $collect($data);
        foreach ($keys as $key) {
            $this->assertDoesNotMatchRegularExpression('/verification|qr|secret|token|code|hash|placement|wallet|phone|email/', $key, "Champ interdit dans la copie : {$key}");
        }

        $json = $response->getContent();
        foreach (['34123456', 'ana@example.com'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, "La copie contient « {$forbidden} »");
        }
    }

    public function test_printing_never_changes_the_ticket(): void
    {
        $before = $this->ticket->fresh()->getAttributes();

        $this->printCopy()->assertCreated();

        $this->assertSame($before, $this->ticket->fresh()->getAttributes());
        $this->assertSame(BetTicketStatus::Won, $this->ticket->fresh()->status);
    }

    public function test_reason_and_a_known_format_are_required(): void
    {
        $this->printCopy(['format' => 'a4'])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->printCopy(['format' => 'a4', 'reason' => '   '])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->printCopy(['format' => 'a4', 'reason' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->printCopy(['reason' => 'Litige avec le joueur'])->assertUnprocessable()->assertJsonValidationErrors('format', 'error.details');
        $this->printCopy(['format' => 'a5', 'reason' => 'Litige avec le joueur'])->assertUnprocessable()->assertJsonValidationErrors('format', 'error.details');

        $this->assertSame(0, TicketVerificationCopy::count());
        $this->assertSame(0, AuditLog::where('action', AuditAction::TicketCopyPrinted)->count());
    }

    public function test_only_the_super_admin_can_print_a_copy(): void
    {
        foreach ([RoleSlug::Operations, RoleSlug::Finance, RoleSlug::Support, RoleSlug::Compliance] as $role) {
            $this->printCopy(admin: User::factory()->withRole($role)->create())->assertForbidden();
        }

        $this->actingAs(User::factory()->create())
            ->postJson("/api/v1/admin/tickets/{$this->ticket->id}/verification-copies", ['format' => 'a4', 'reason' => 'Tentative d\'un joueur'],
                ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden();

        $this->assertSame(0, TicketVerificationCopy::count());
    }

    public function test_an_unknown_ticket_gives_404(): void
    {
        $this->actingAsVerifiedAdmin($this->superAdmin)
            ->postJson('/api/v1/admin/tickets/999999/verification-copies', ['format' => 'a4', 'reason' => 'Litige avec le joueur'],
                ['Idempotency-Key' => (string) Str::uuid()])
            ->assertNotFound();
    }

    public function test_copies_cannot_be_changed_deleted_or_truncated_in_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Déclencheurs PostgreSQL : base PostgreSQL requise.');
        }

        $this->printCopy()->assertCreated();

        foreach ([
            'UPDATE ticket_verification_copies SET reason = \'modifié\'',
            'DELETE FROM ticket_verification_copies',
            'TRUNCATE ticket_verification_copies',
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("Accepté : {$statement}");
            } catch (QueryException $e) {
                $this->assertStringContainsString('ajout seul', $e->getMessage());
            }
        }

        $this->assertSame(1, TicketVerificationCopy::count());
    }
}
