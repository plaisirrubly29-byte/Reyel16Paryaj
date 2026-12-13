<?php

namespace Tests\Feature\Modules\Notifications;

use App\Models\User;
use App\Modules\Betting\Enums\BetTicketStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\Lottery\Contracts\LotteryProvider;
use App\Modules\Lottery\Providers\FakeLotteryProvider;
use App\Modules\Lottery\Services\LotterySyncService;
use App\Modules\Notifications\Models\PlayerNotification;
use App\Modules\Settlement\Enums\ResultStatus;
use App\Modules\Settlement\Services\ResultRecorder;
use App\Modules\Settlement\Services\SettlementService;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Modules\Betting\BuildsBetTickets;
use Tests\TestCase;

/**
 * V2-E04 : chaque événement du joueur crée une notification dans sa messagerie, au bon moment et une seule fois —
 * gain d'un ticket, correction de résultat, dépôt crédité, retrait versé ou échoué, KYC validé ou refusé.
 * (Réponse à une réclamation : branchée avec le module Complaints, #232.)
 */
class NotificationTriggersTest extends TestCase
{
    use BuildsBetTickets;
    use RefreshDatabase;

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['wallet.simulated' => true]);
        $this->player = User::factory()->create();
    }

    /** @return list<string> types reçus par le joueur, dans l'ordre */
    private function received(?User $player = null): array
    {
        return PlayerNotification::where('user_id', ($player ?? $this->player)->id)->orderBy('id')->pluck('type')->map->value->all();
    }

    public function test_a_winning_ticket_is_notified_once_and_a_losing_one_is_not(): void
    {
        $ledger = app(LedgerService::class);
        $ledger->creditSimulated($ledger->walletFor($this->player), Money::ofMinor(1000_00, 'HTG'), 'test:credit');
        $market = $this->market();
        $won = $this->ticket($this->player);
        $this->select($won, $market, 'home');
        $lost = $this->ticket($this->player);
        $this->select($lost, $market, 'away');

        $this->travelTo($market->event->starts_at->addHours(2));
        app(ResultRecorder::class)->record($market->event->fresh(), ResultStatus::Final, '2', '1', source: 'theodds');

        $this->assertSame(['ticket_won'], $this->received());
        $notification = PlayerNotification::sole();
        $this->assertSame("Votre ticket {$won->reference} est gagnant : 205,00 HTG ont été crédités sur votre solde.", $notification->body);
        $this->assertSame(['bet', (string) $won->id], [$notification->link_type, $notification->link_id]);

        // Relancer le règlement ne renvoie rien.
        app(SettlementService::class)->settleTicket($won->fresh());
        $this->assertSame(['ticket_won'], $this->received());
    }

    public function test_a_notification_failure_never_blocks_the_settlement(): void
    {
        $market = $this->market();
        $ticket = $this->ticket($this->player);
        $this->select($ticket, $market, 'home');
        Schema::drop('player_notifications'); // panne simulée : toute écriture de notification échoue
        Log::spy();

        $this->travelTo($market->event->starts_at->addHours(2));
        app(ResultRecorder::class)->record($market->event->fresh(), ResultStatus::Final, '2', '1', source: 'theodds');

        $this->assertSame(BetTicketStatus::Won, $ticket->fresh()->status);
        $ledger = app(LedgerService::class);
        $this->assertSame(205_00, $ledger->balance($ledger->walletFor($this->player))->minor); // gain payé malgré la panne
        Log::shouldHaveReceived('error')->withArgs(fn (string $message) => $message === 'notifications.send_failed')->once();
    }

    public function test_a_result_correction_that_changes_the_ticket_is_notified(): void
    {
        $market = $this->market();
        $ticket = $this->ticket($this->player);
        $this->select($ticket, $market, 'home');
        $this->travelTo($market->event->starts_at->addHours(2));
        app(ResultRecorder::class)->record($market->event->fresh(), ResultStatus::Final, '2', '1', source: 'theodds');

        // Le score est corrigé : le ticket gagnant devient perdant, le gain est repris.
        $this->seed(PermissionSeeder::class);
        $admin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $event = $market->event->fresh();
        $corrected = app(ResultRecorder::class)->record($event, ResultStatus::Final, '0', '1', source: 'manual', reason: 'Erreur de saisie', enteredBy: $admin);
        app(SettlementService::class)->reevaluate($event, $corrected, apply: true, actor: $admin, reason: 'Erreur de saisie');

        $this->assertSame(['ticket_won', 'ticket_corrected'], $this->received());
        $this->assertStringContainsString($ticket->reference, PlayerNotification::latest('id')->first()->body);
    }

    public function test_a_winning_lottery_ticket_is_notified_but_not_a_losing_one(): void
    {
        config(['lottery.enabled' => true, 'lottery.sales.enabled' => true]);
        // 4 novembre 2026, 14:00 à New York : New York Midi (14:30) ferme à 14:25.
        $this->travelTo(CarbonImmutable::parse('2026-11-04 19:00:00', 'UTC'));
        $fake = (new FakeLotteryProvider)->withoutResults();
        $this->app->instance(LotteryProvider::class, $fake);
        app(LotterySyncService::class)->sync(1);
        $ledger = app(LedgerService::class);
        $ledger->creditSimulated($ledger->walletFor($this->player), Money::ofMinor(1000_00, 'HTG'), 'test:'.Str::uuid());
        $sell = fn (string $number) => $this->actingAs($this->player)->postJson('/api/v1/lottery/tickets', [
            'draw' => 'ny_midday',
            'plays' => [['game' => 'bolet', 'option' => null, 'numbers' => [$number], 'stake' => ['minor' => 10_00, 'currency' => 'HTG']]],
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        $winner = $sell('45');
        $sell('99');
        $this->travelTo(CarbonImmutable::parse('2026-11-04 20:00:00', 'UTC'));
        $fake->setResult('ny_midday', '2026-11-04', '07', '45', '12', '407', null);
        $this->artisan('lottery:sync', ['--days' => 1])->assertSuccessful();

        $this->assertSame(['ticket_won'], $this->received());
        $notification = PlayerNotification::sole();
        $this->assertSame(['lottery_ticket', (string) $winner], [$notification->link_type, $notification->link_id]);
        $this->assertStringContainsString('200,00 HTG', $notification->body); // bolet au 2e lot : 20 × 10,00
    }

    public function test_a_confirmed_deposit_is_notified(): void
    {
        config(['payments.providers.fake.enabled' => true, 'payments.providers.fake.secret' => 'secret-de-test']);
        $reference = $this->actingAs($this->player)->postJson('/api/v1/payments/deposits',
            ['provider' => 'fake', 'method' => 'moncash', 'amount_minor' => 1_500_00], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertCreated()->json('data.reference');
        $this->assertSame([], $this->received()); // ouvrir un dépôt ne notifie rien

        $this->post("/api/v1/payments/fake/checkout/{$reference}", ['decision' => 'approve'])->assertStatus(303);

        $this->assertSame(['deposit_credited'], $this->received());
        $this->assertSame($reference, PlayerNotification::sole()->link_id);
    }

    public function test_a_paid_or_failed_withdrawal_is_notified(): void
    {
        config([
            'payments.providers.fake.enabled' => true,
            'payments.providers.fake.secret' => 'secret-de-test',
            'payments.withdrawals.enabled' => true,
            'payments.withdrawals.provider' => 'fake',
            'payments.withdrawals.require_kyc' => false,
        ]);
        $ledger = app(LedgerService::class);
        $ledger->creditSimulated($ledger->walletFor($this->player), Money::ofMinor(1_000_00, 'HTG'), 'test:gains');
        $withdraw = fn (string $recipient) => $this->actingAs($this->player)->postJson('/api/v1/payments/withdrawals',
            ['provider' => 'fake', 'method' => 'moncash', 'recipient' => $recipient, 'amount_minor' => 400_00],
            ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.reference');

        $paid = $withdraw('34123456');
        $this->artisan('payments:payouts')->assertSuccessful();
        $failed = $withdraw('34120000'); // refusé par le prestataire simulé
        $this->artisan('payments:payouts')->assertSuccessful();

        $this->assertSame(['withdrawal_paid', 'withdrawal_failed'], $this->received());
        $this->assertSame([$paid, $failed], PlayerNotification::orderBy('id')->pluck('link_id')->all());
        $this->assertSame('Votre retrait de 400,00 HTG n\'a pas pu être versé : le montant a été rendu à votre solde.',
            PlayerNotification::latest('id')->first()->body);
    }

    public function test_kyc_decisions_are_notified_with_the_reason_of_a_refusal(): void
    {
        Storage::fake('kyc');
        $this->seed(PermissionSeeder::class);
        $compliance = User::factory()->withRole(RoleSlug::Compliance)->create();
        $png = fn (string $name) => UploadedFile::fake()->createWithContent($name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==').Str::random(8));
        $submit = fn () => $this->actingAs($this->player->refresh())->post('/api/v1/me/kyc', [
            'document_type' => 'cin', 'front' => $png('recto.png'), 'back' => $png('verso.png'), 'selfie' => $png('selfie.png'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $decide = fn (string $decision, string $reason) => $this->actingAsVerifiedAdmin($compliance)
            ->postJson('/api/v1/admin/kyc/'.KycSubmission::latest('id')->value('id')."/{$decision}", ['reason' => $reason],
                ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

        $submit();
        $decide('reject', 'Photo de la pièce illisible');
        $this->flushSession();
        $submit();
        $decide('approve', 'Pièce lisible, photo conforme');

        $this->assertSame(['kyc_rejected', 'kyc_approved'], $this->received());
        $this->assertSame('Votre dossier n\'a pas été accepté : Photo de la pièce illisible. Vous pouvez envoyer un nouveau dossier.',
            PlayerNotification::orderBy('id')->first()->body);
    }
}
