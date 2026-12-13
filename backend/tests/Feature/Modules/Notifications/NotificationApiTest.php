<?php

namespace Tests\Feature\Modules\Notifications;

use App\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Mail\PlayerNotificationMail;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\PlayerNotification;
use App\Modules\Notifications\Services\PlayerNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * V2-E04 : messagerie du joueur (liste, non lues, lecture) et choix des canaux ; e-mail envoyé seulement si le joueur
 * l'a choisi et que son adresse est confirmée.
 */
class NotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $player;

    private PlayerNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->player = User::factory()->create(['email' => 'marie@example.com', 'email_verified_at' => null]);
        $this->notifier = app(PlayerNotifier::class);
    }

    public function test_the_player_reads_their_own_notifications_newest_first_with_the_unread_count(): void
    {
        $other = User::factory()->create();
        $this->notifier->depositCredited($this->player, 'pay_abc', 1_500_00, 'HTG');
        $this->notifier->kycApproved($this->player);
        $this->notifier->kycApproved($other);

        $this->actingAs($this->player)->getJson('/api/v1/me/notifications')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonPath('data.0.type', 'kyc_approved')
            ->assertJsonPath('data.0.link', ['type' => 'kyc', 'id' => null])
            ->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.1.type', 'deposit_credited')
            ->assertJsonPath('data.1.title', 'Dépôt crédité')
            ->assertJsonPath('data.1.body', 'Votre dépôt de 1 500,00 HTG a été crédité sur votre solde.')
            ->assertJsonPath('data.1.link', ['type' => 'payment', 'id' => 'pay_abc']);

        $this->actingAs($this->player)->getJson('/api/v1/me/notifications/unread-count')
            ->assertOk()->assertExactJson(['data' => ['count' => 2]]);
    }

    public function test_notifications_are_marked_read_one_by_one_or_all_at_once(): void
    {
        $this->notifier->kycApproved($this->player);
        $this->notifier->depositCredited($this->player, 'pay_1', 100_00, 'HTG');
        $this->notifier->depositCredited($this->player, 'pay_2', 200_00, 'HTG');
        [$first] = PlayerNotification::orderBy('id')->pluck('id')->all();

        $readAt = $this->actingAs($this->player)->postJson("/api/v1/me/notifications/{$first}/read")
            ->assertOk()->assertJsonPath('data.id', (string) $first)->json('data.read_at');
        $this->assertNotNull($readAt);
        // Déjà lue : la date de lecture ne change pas.
        $this->travel(5)->minutes();
        $this->actingAs($this->player)->postJson("/api/v1/me/notifications/{$first}/read")->assertJsonPath('data.read_at', $readAt);

        $this->actingAs($this->player)->getJson('/api/v1/me/notifications?unread=true')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.unread_count', 2);

        $this->actingAs($this->player)->postJson('/api/v1/me/notifications/read-all')
            ->assertOk()->assertExactJson(['data' => ['marked' => 2]]);
        $this->actingAs($this->player)->getJson('/api/v1/me/notifications/unread-count')->assertJsonPath('data.count', 0);
        $this->actingAs($this->player)->getJson('/api/v1/me/notifications?unread=false')->assertJsonCount(3, 'data');
    }

    public function test_another_accounts_notification_does_not_exist(): void
    {
        $this->notifier->kycApproved(User::factory()->create());
        $id = PlayerNotification::sole()->id;

        $this->actingAs($this->player)->postJson("/api/v1/me/notifications/{$id}/read")->assertNotFound();
        $this->assertNull(PlayerNotification::sole()->read_at);
        $this->actingAs($this->player)->postJson('/api/v1/me/notifications/read-all')->assertJsonPath('data.marked', 0);
    }

    public function test_a_guest_has_no_access(): void
    {
        $this->getJson('/api/v1/me/notifications')->assertUnauthorized();
        $this->getJson('/api/v1/me/notifications/unread-count')->assertUnauthorized();
        $this->putJson('/api/v1/me/notification-preferences', [])->assertUnauthorized();
    }

    public function test_default_channels_are_in_app_and_email_and_sms_only_where_allowed(): void
    {
        $preferences = collect($this->actingAs($this->player)->getJson('/api/v1/me/notification-preferences')
            ->assertOk()->json('data'))->keyBy('type');

        $this->assertSame(array_map(fn (NotificationType $t) => $t->value, NotificationType::cases()), $preferences->keys()->all());
        $this->assertSame([
            'type' => 'withdrawal_paid', 'in_app' => true, 'email' => true, 'sms' => false,
            // Adresse pas encore confirmée (V2-C02) ; SMS pas encore branché (V2-C01).
            'email_available' => false, 'sms_available' => false,
        ], $preferences['withdrawal_paid']);

        $this->player->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($this->player)->getJson('/api/v1/me/notification-preferences')
            ->assertJsonPath('data.0.email_available', true)
            ->assertJsonPath('data.0.sms_available', false);
    }

    public function test_the_player_changes_some_channels_and_the_others_keep_their_setting(): void
    {
        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => [
            ['type' => 'deposit_credited', 'email' => false],
            ['type' => 'kyc_rejected', 'sms' => true],
        ]])->assertOk();

        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => [
            ['type' => 'kyc_rejected', 'email' => false], // sms déjà choisi : gardé
        ]])->assertOk();

        $preferences = collect($this->actingAs($this->player)->getJson('/api/v1/me/notification-preferences')->json('data'))->keyBy('type');
        $this->assertFalse($preferences['deposit_credited']['email']);
        $this->assertSame(['email' => false, 'sms' => true], ['email' => $preferences['kyc_rejected']['email'], 'sms' => $preferences['kyc_rejected']['sms']]);
        $this->assertTrue($preferences['ticket_won']['email']);
        $this->assertSame(2, NotificationPreference::count());
    }

    public function test_sms_is_refused_where_it_is_not_offered_and_invalid_input_is_rejected(): void
    {
        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => [
            ['type' => 'kyc_rejected', 'sms' => true],
            ['type' => 'ticket_won', 'sms' => true],
        ]])->assertUnprocessable()
            ->assertJsonPath('error.code', 'notification_channel_unavailable')
            ->assertJsonPath('error.details.type', 'ticket_won');
        $this->assertSame(0, NotificationPreference::count()); // rien d'enregistré, même le type valide

        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('preferences', 'error.details');
        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => [['type' => 'inconnu']]])
            ->assertUnprocessable()->assertJsonValidationErrors('preferences.0.type', 'error.details');
        $this->actingAs($this->player)->putJson('/api/v1/me/notification-preferences', ['preferences' => [
            ['type' => 'ticket_won', 'email' => false], ['type' => 'ticket_won', 'email' => true],
        ]])->assertUnprocessable()->assertJsonValidationErrors('preferences.0.type', 'error.details');
        $this->actingAs($this->player)->getJson('/api/v1/me/notifications?unread=peut-etre')->assertUnprocessable();
    }

    public function test_an_email_is_sent_only_to_a_confirmed_address_and_when_the_player_wants_it(): void
    {
        // Adresse non confirmée : messagerie seulement.
        $this->notifier->kycApproved($this->player);
        Notification::assertNothingSent();

        $this->player->forceFill(['email_verified_at' => now()])->save();
        $this->notifier->kycApproved($this->player);
        Notification::assertSentTo($this->player, PlayerNotificationMail::class, function (PlayerNotificationMail $mail) {
            $message = $mail->toMail($this->player);

            return $message->subject === 'Identité vérifiée'
                && $message->introLines === ['Votre identité est vérifiée : dépôts et retraits sont ouverts.']
                && str_ends_with((string) $message->actionUrl, '/messages');
        });

        // Le joueur coupe l'e-mail pour ce type : la messagerie le reçoit toujours.
        NotificationPreference::create(['user_id' => $this->player->id, 'type' => NotificationType::KycApproved, 'email' => false, 'sms' => false]);
        $this->notifier->kycApproved($this->player);
        Notification::assertSentToTimes($this->player, PlayerNotificationMail::class, 1);

        // E-mails coupés pour toute la plateforme.
        config(['notifications.email_enabled' => false]);
        $this->notifier->depositCredited($this->player, 'pay_x', 100_00, 'HTG');
        Notification::assertSentToTimes($this->player, PlayerNotificationMail::class, 1);

        $this->assertSame(4, PlayerNotification::where('user_id', $this->player->id)->count());
    }

    public function test_old_notifications_are_pruned_after_the_retention_period(): void
    {
        $this->notifier->kycApproved($this->player);
        $this->travel(91)->days();
        $this->notifier->depositCredited($this->player, 'pay_recent', 100_00, 'HTG');

        $this->artisan('model:prune', ['--model' => [PlayerNotification::class]])->assertSuccessful();

        $this->assertSame(['deposit_credited'], PlayerNotification::pluck('type')->map->value->all());
    }
}
