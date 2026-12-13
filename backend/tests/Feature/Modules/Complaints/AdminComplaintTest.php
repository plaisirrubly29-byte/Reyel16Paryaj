<?php

namespace Tests\Feature\Modules\Complaints;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Complaints\Enums\ComplaintStatus;
use App\Modules\Complaints\Events\StaffRepliedToComplaint;
use App\Modules\Complaints\Models\Complaint;
use App\Modules\Complaints\Models\ComplaintAttachment;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Modules\Betting\BuildsBetTickets;
use Tests\TestCase;

/**
 * V2-G04, côté équipe : file et filtres, fiche complète, réponse ou note interne, transitions de statut avec motif,
 * attribution, pièces jointes auditées, fermeture automatique. Accès par rôle : PermissionMatrixTest.
 */
class AdminComplaintTest extends TestCase
{
    use BuildsBetTickets;
    use RefreshDatabase;

    private User $player;

    private User $support;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('complaints');
        $this->seed(PermissionSeeder::class);
        $this->player = User::factory()->create(['name' => 'Marie Joseph']);
        $this->support = User::factory()->withRole(RoleSlug::Support)->create(['name' => 'Jean Support']);
    }

    private function pdf(string $name = 'preuve.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
    }

    /** @param  array<string, mixed>  $overrides */
    private function complaint(array $overrides = [], ?User $player = null): Complaint
    {
        $id = $this->actingAs($player ?? $this->player)->post('/api/v1/complaints', array_merge([
            'category' => 'bet',
            'subject' => 'Ticket non payé',
            'description' => 'Mon ticket gagnant n’a pas été payé alors que le match est terminé.',
        ], $overrides), ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        return Complaint::findOrFail($id);
    }

    /** @param  array<string, mixed>  $query */
    private function queue(array $query = [], ?User $as = null): TestResponse
    {
        return $this->actingAsVerifiedAdmin($as ?? $this->support)->getJson('/api/v1/admin/complaints?'.http_build_query($query));
    }

    /** @param  list<UploadedFile>  $attachments */
    private function write(Complaint $complaint, string $visibility, string $body = 'Nous vérifions votre ticket.', array $attachments = [], ?User $as = null): TestResponse
    {
        return $this->actingAsVerifiedAdmin($as ?? $this->support)->post("/api/v1/admin/complaints/{$complaint->id}/messages",
            ['body' => $body, 'visibility' => $visibility, 'attachments' => $attachments], ['Accept' => 'application/json']);
    }

    private function setStatus(Complaint $complaint, string $status, string $reason = 'Vérification faite avec la Finance', ?User $as = null): TestResponse
    {
        return $this->actingAsVerifiedAdmin($as ?? $this->support)->postJson("/api/v1/admin/complaints/{$complaint->id}/status",
            ['status' => $status, 'reason' => $reason], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function assign(Complaint $complaint, ?string $assigneeId, ?User $as = null): TestResponse
    {
        return $this->actingAsVerifiedAdmin($as ?? $this->support)->putJson("/api/v1/admin/complaints/{$complaint->id}/assignee",
            ['assignee_id' => $assigneeId]);
    }

    private function playerView(Complaint $complaint): TestResponse
    {
        return $this->asPlayer()->getJson("/api/v1/complaints/{$complaint->id}")->assertOk();
    }

    /** Session neuve : celle d'un administrateur ouverte avant un saut dans le temps aurait expiré (V2-C06). */
    private function asPlayer(): static
    {
        return $this->flushSession()->actingAs($this->player);
    }

    public function test_the_queue_shows_open_complaints_oldest_first_and_closed_ones_newest_first(): void
    {
        $this->travelTo(now()->subDays(3));
        $oldest = $this->complaint();
        $this->travelBack();
        $resolvedFirst = $this->complaint();
        $resolvedSecond = $this->complaint();
        $newest = $this->complaint(player: User::factory()->create(['name' => 'Paul Pierre']));
        $this->setStatus($resolvedFirst, 'resolved')->assertOk();
        $this->setStatus($resolvedSecond, 'resolved')->assertOk();

        $this->queue()
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', (string) $oldest->id)
            ->assertJsonPath('data.0.user.name', 'Marie Joseph')
            ->assertJsonPath('data.0.awaiting_staff', true)
            ->assertJsonPath('data.0.assignee', null)
            ->assertJsonPath('data.1.id', (string) $newest->id)
            ->assertJsonPath('data.1.user.name', 'Paul Pierre');

        $this->queue(['status' => 'resolved'])
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', (string) $resolvedSecond->id)
            ->assertJsonPath('data.1.id', (string) $resolvedFirst->id);
    }

    public function test_the_queue_filters_by_category_player_assignee_waiting_time_and_search(): void
    {
        $other = User::factory()->create();
        $ticket = $this->ticket($this->player);
        $this->travelTo(now()->subHours(30));
        $waiting = $this->complaint(['bet_id' => (string) $ticket->id]);
        $this->travelBack();
        $account = $this->complaint(['category' => 'account'], $other);
        $mine = $this->complaint(['category' => 'other'], $other);
        $this->assign($mine, (string) $this->support->id)->assertOk();

        $ids = fn (TestResponse $r) => collect($r->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([(string) $account->id], $ids($this->queue(['category' => 'account'])));
        $this->assertSame([(string) $waiting->id], $ids($this->queue(['user_id' => $this->player->id])));
        $this->assertSame([(string) $mine->id], $ids($this->queue(['assigned_to' => 'me'])));
        $this->assertSame([(string) $mine->id], $ids($this->queue(['assigned_to' => (string) $this->support->id])));
        $this->assertSame([(string) $waiting->id, (string) $account->id], $ids($this->queue(['assigned_to' => 'none'])));
        $this->assertSame([(string) $waiting->id], $ids($this->queue(['older_than_hours' => 24])));
        // Numéro (même partiel, en minuscules) ou référence du ticket lié.
        $this->assertSame([(string) $account->id], $ids($this->queue(['q' => strtolower($account->number)])));
        $this->assertSame([(string) $waiting->id], $ids($this->queue(['q' => $ticket->reference])));
        $this->assertCount(3, $ids($this->queue(['q' => 'REC-'])));
        $this->assertSame([], $ids($this->queue(['q' => '%'])));

        $this->queue(['assigned_to' => 'quelqu-un'])->assertUnprocessable();
    }

    public function test_a_public_reply_moves_a_new_complaint_in_progress_and_is_signed_customer_service_for_the_player(): void
    {
        Event::fake([StaffRepliedToComplaint::class]);
        $complaint = $this->complaint();

        $this->write($complaint, 'player', 'Nous vérifions votre ticket.', [$this->pdf()])
            ->assertCreated()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.awaiting_staff', false)
            ->assertJsonPath('data.waiting_since', null)
            ->assertJsonPath('data.messages.0.visibility', 'player')
            ->assertJsonPath('data.messages.0.author.type', 'staff')
            ->assertJsonPath('data.messages.0.author.id', (string) $this->support->id)
            ->assertJsonPath('data.messages.0.author.name', 'Jean Support')
            ->assertJsonCount(1, 'data.messages.0.attachments')
            ->assertJsonPath('data.history.1.type', 'replied')
            ->assertJsonPath('data.history.2.type', 'status_changed')
            ->assertJsonPath('data.history.2.to_status', 'in_progress');

        Event::assertDispatched(StaffRepliedToComplaint::class, fn ($e) => $e->complaint->is($complaint));
        $this->assertSame(1, AuditLog::where('action', 'complaint.replied')->where('actor_id', $this->support->id)->count());

        $this->playerView($complaint)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.messages.0.author.name', 'Service client')
            ->assertJsonCount(1, 'data.messages.0.attachments');

        // Le joueur répond : il attend de nouveau l'équipe.
        $this->asPlayer()->postJson("/api/v1/complaints/{$complaint->id}/messages", ['body' => 'Merci, j’attends.'])->assertCreated();
        $this->assertNotNull($complaint->refresh()->awaiting_staff_since);
    }

    public function test_an_internal_note_stays_hidden_from_the_player_and_changes_nothing_for_them(): void
    {
        Event::fake([StaffRepliedToComplaint::class]);
        $complaint = $this->complaint();

        $response = $this->write($complaint, 'internal', 'Joueur déjà signalé pour multi-comptes.', [$this->pdf('note.pdf')])
            ->assertCreated()
            ->assertJsonPath('data.status', 'new')
            ->assertJsonPath('data.awaiting_staff', true)
            ->assertJsonPath('data.messages.0.visibility', 'internal')
            ->assertJsonPath('data.history.1.type', 'note_added');

        Event::assertNotDispatched(StaffRepliedToComplaint::class);
        $this->assertSame(1, AuditLog::where('action', 'complaint.note_added')->count());

        $player = $this->playerView($complaint)->assertJsonCount(0, 'data.messages')->assertJsonCount(1, 'data.history');
        $this->assertStringNotContainsString('multi-comptes', (string) $player->getContent());

        $noteAttachment = $response->json('data.messages.0.attachments.0.id');
        $this->asPlayer()->get("/api/v1/complaints/{$complaint->id}/attachments/{$noteAttachment}")->assertNotFound();
    }

    public function test_the_team_cannot_write_on_a_closed_complaint(): void
    {
        $complaint = $this->complaint();
        $this->setStatus($complaint, 'resolved')->assertOk();
        $this->setStatus($complaint, 'closed', 'Aucune réponse du joueur')->assertOk();

        $this->write($complaint, 'player')->assertConflict()->assertJsonPath('error.code', 'complaint_closed');
        $this->write($complaint, 'internal')->assertConflict()->assertJsonPath('error.code', 'complaint_closed');
    }

    public function test_status_follows_the_allowed_transitions_with_a_reason_and_is_audited(): void
    {
        $complaint = $this->complaint();

        $this->setStatus($complaint, 'closed')->assertConflict()
            ->assertJsonPath('error.code', 'complaint_invalid_transition')
            ->assertJsonPath('error.details.from', 'new')
            ->assertJsonPath('error.details.to', 'closed')
            ->assertJsonPath('error.details.allowed', ['in_progress', 'investigation', 'resolved']);
        $this->setStatus($complaint, 'new')->assertUnprocessable()->assertJsonValidationErrors('status', 'error.details');
        $this->setStatus($complaint, 'investigation', 'abc')->assertUnprocessable()->assertJsonValidationErrors('reason', 'error.details');
        $this->actingAsVerifiedAdmin($this->support)->postJson("/api/v1/admin/complaints/{$complaint->id}/status",
            ['status' => 'investigation', 'reason' => 'Vérification du ledger'])->assertStatus(428);

        $this->setStatus($complaint, 'investigation', 'Écart à vérifier dans le ledger')->assertOk()->assertJsonPath('data.status', 'investigation');
        $this->setStatus($complaint, 'investigation')->assertConflict(); // même statut : pas une transition
        $this->setStatus($complaint, 'resolved', 'Gain versé le 26/11 sur votre portefeuille.')->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolution', 'Gain versé le 26/11 sur votre portefeuille.')
            ->assertJsonPath('data.can_reopen', true)
            ->assertJsonPath('data.awaiting_staff', false); // la résolution répond au joueur

        $log = AuditLog::where('action', 'complaint.status_changed')->latest('id')->firstOrFail();
        $this->assertSame($this->support->id, $log->actor_id);
        $this->assertSame(['status' => 'investigation'], $log->before);
        $this->assertSame(['status' => 'resolved'], $log->after);
        $this->assertSame('Gain versé le 26/11 sur votre portefeuille.', $log->reason);

        // Le joueur voit le motif de la résolution, pas celui de l'investigation.
        $this->playerView($complaint)
            ->assertJsonPath('data.resolution', 'Gain versé le 26/11 sur votre portefeuille.')
            ->assertJsonPath('data.history.1.to_status', 'investigation')
            ->assertJsonPath('data.history.1.reason', null)
            ->assertJsonPath('data.history.2.reason', 'Gain versé le 26/11 sur votre portefeuille.');

        $this->setStatus($complaint, 'closed', 'Réponse acceptée par le joueur')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->setStatus($complaint, 'in_progress', 'Nouvel élément reçu par téléphone')->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.resolved_at', null)
            ->assertJsonPath('data.closed_at', null);
    }

    public function test_a_complaint_is_assigned_only_to_an_administrator_who_can_handle_complaints(): void
    {
        $complaint = $this->complaint();
        $compliance = User::factory()->withRole(RoleSlug::Compliance)->create(['name' => 'Anne Conformité']);
        $finance = User::factory()->withRole(RoleSlug::Finance)->create();

        $this->assign($complaint, (string) $compliance->id)->assertOk()
            ->assertJsonPath('data.assignee.id', (string) $compliance->id)
            ->assertJsonPath('data.assignee.name', 'Anne Conformité')
            ->assertJsonPath('data.history.1.type', 'assigned');

        foreach ([(string) $finance->id, (string) $this->player->id, '999999', 'abc'] as $invalid) {
            $this->assign($complaint, $invalid)->assertUnprocessable()->assertJsonPath('error.code', 'complaint_assignee_invalid');
        }
        $this->actingAsVerifiedAdmin($this->support)->putJson("/api/v1/admin/complaints/{$complaint->id}/assignee", [])
            ->assertUnprocessable()->assertJsonValidationErrors('assignee_id', 'error.details');

        $this->assign($complaint, null)->assertOk()->assertJsonPath('data.assignee', null);

        $log = AuditLog::where('action', 'complaint.assigned')->latest('id')->firstOrFail();
        $this->assertSame(['assigned_to' => (string) $compliance->id], $log->before);
        $this->assertSame(['assigned_to' => null], $log->after);
        $this->assertSame(2, AuditLog::where('action', 'complaint.assigned')->count());

        // L'attribution reste interne, et l'historique garde qui l'a faite.
        $this->playerView($complaint)->assertJsonCount(1, 'data.history');
        $this->assertSame(2, $complaint->events()->where('type', 'assigned')->where('actor_id', $this->support->id)->count());
    }

    public function test_the_full_record_shows_internal_notes_and_staff_identity(): void
    {
        $complaint = $this->complaint();
        $this->write($complaint, 'internal', 'Note : à voir avec la Finance.')->assertCreated();
        $this->assign($complaint, (string) $this->support->id)->assertOk();

        $finance = User::factory()->withRole(RoleSlug::Finance)->create();
        $this->actingAsVerifiedAdmin($finance)->getJson("/api/v1/admin/complaints/{$complaint->id}")
            ->assertOk()
            ->assertJsonPath('data.number', $complaint->number)
            ->assertJsonPath('data.description', $complaint->description)
            ->assertJsonPath('data.messages.0.body', 'Note : à voir avec la Finance.')
            ->assertJsonPath('data.messages.0.author.name', 'Jean Support')
            ->assertJsonPath('data.history.0.actor.type', 'player')
            ->assertJsonPath('data.history.0.actor.id', (string) $this->player->id)
            ->assertJsonPath('data.history.2.type', 'assigned')
            ->assertJsonPath('data.history.2.actor.name', 'Jean Support');

        $this->actingAsVerifiedAdmin($this->support)->getJson('/api/v1/admin/complaints/999999')->assertNotFound();
    }

    public function test_opening_an_attachment_is_audited_including_internal_ones(): void
    {
        $complaint = $this->complaint(['attachments' => [$this->pdf('releve.pdf')]]);
        $noteAttachment = $this->write($complaint, 'internal', 'Pièce interne', [$this->pdf('interne.pdf')])
            ->assertCreated()->json('data.messages.0.attachments.0.id');
        $playerAttachment = ComplaintAttachment::where('complaint_id', $complaint->id)->whereNull('complaint_message_id')->firstOrFail();
        $finance = User::factory()->withRole(RoleSlug::Finance)->create();

        foreach ([$playerAttachment->id, $noteAttachment] as $id) {
            $response = $this->actingAsVerifiedAdmin($finance)->get("/api/v1/admin/complaints/{$complaint->id}/attachments/{$id}")
                ->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringStartsWith('%PDF-1.4', (string) $response->getContent());
        }

        $logs = AuditLog::where('action', 'complaint.attachment_viewed')->get();
        $this->assertCount(2, $logs);
        $this->assertSame($finance->id, $logs[0]->actor_id);
        $this->assertSame((string) $playerAttachment->id, $logs[0]->metadata['attachment_id']);

        // Pièce d'une autre réclamation : introuvable sous celle-ci.
        $other = $this->complaint(['attachments' => [$this->pdf()]], User::factory()->create());
        $otherAttachment = ComplaintAttachment::where('complaint_id', $other->id)->firstOrFail();
        $this->actingAsVerifiedAdmin($finance)->get("/api/v1/admin/complaints/{$complaint->id}/attachments/{$otherAttachment->id}")->assertNotFound();
    }

    public function test_resolved_complaints_close_automatically_after_the_delay_and_can_still_be_reopened_within_the_window(): void
    {
        $stale = $this->complaint();
        $recent = $this->complaint();
        $this->setStatus($stale, 'resolved')->assertOk();
        $this->travel(2)->days();
        $this->setStatus($recent, 'resolved')->assertOk();

        $this->travel(5)->days(); // stale : 7 jours ; recent : 5 jours
        $this->travel(1)->minute();
        // Comme sur le serveur : la tâche planifiée tourne sans utilisateur connecté.
        $this->app['auth']->forgetGuards();
        $this->artisan('complaints:close-resolved')->expectsOutput('1 réclamation(s) fermée(s).')->assertSuccessful();

        $this->assertSame(ComplaintStatus::Closed, $stale->refresh()->status);
        $this->assertNotNull($stale->closed_at);
        $this->assertSame(ComplaintStatus::Resolved, $recent->refresh()->status);

        $this->playerView($stale)
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.can_reopen', true)
            ->assertJsonPath('data.history.2.actor.type', 'system')
            ->assertJsonPath('data.history.2.actor.name', 'Système');
        $log = AuditLog::where('action', 'complaint.status_changed')->latest('id')->firstOrFail();
        $this->assertNull($log->actor_id);
        $this->assertSame(['status' => 'closed'], $log->after);

        // Fermée seule, elle reste rouvrable par le joueur dans les 30 jours suivant la résolution.
        $this->asPlayer()->postJson("/api/v1/complaints/{$stale->id}/reopen", ['reason' => 'Le gain manque toujours'],
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk()->assertJsonPath('data.status', 'in_progress');

        // Rien de plus à fermer au passage suivant.
        $this->artisan('complaints:close-resolved')->doesntExpectOutput('1 réclamation(s) fermée(s).')->assertSuccessful();
    }
}
