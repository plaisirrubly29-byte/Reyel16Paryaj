<?php

namespace App\Modules\Notifications\Services;

use App\Models\User;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Mail\PlayerNotificationMail;
use App\Modules\Notifications\Models\NotificationPreference;
use App\Modules\Notifications\Models\PlayerNotification;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifications du joueur (V2-E04, D-15). Appelé par les modules qui produisent les événements (règlement, borlette,
 * paiements, KYC, réclamations), en général dans leur transaction :
 *
 * - la notification de la messagerie est écrite dans la même transaction (annulée avec elle) ;
 * - l'e-mail part en file d'attente **après** la validation de la transaction, seulement si le joueur l'a choisi et
 *   que son adresse est confirmée ; le SMS viendra avec V2-C01.
 *
 * Contenu limité au nécessaire (D-15 §6) : ni solde ni mot de passe ; le détail est sur la page liée.
 * Une notification ne doit jamais faire échouer l'opération qui la produit : toute erreur est journalisée et ignorée.
 */
class PlayerNotifier
{
    public function ticketWon(User $player, string $reference, string $ticketId, int $payoutMinor, string $currency, bool $lottery = false): void
    {
        $this->send($player, NotificationType::TicketWon, __('Ticket gagnant'),
            __('Votre ticket :reference est gagnant : :amount ont été crédités sur votre solde.', [
                'reference' => $reference, 'amount' => self::money($payoutMinor, $currency),
            ]), $lottery ? 'lottery_ticket' : 'bet', $ticketId);
    }

    public function ticketCorrected(User $player, string $reference, string $ticketId): void
    {
        $this->send($player, NotificationType::TicketCorrected, __('Résultat corrigé'),
            __('Un résultat lié à votre ticket :reference a été corrigé : son règlement et votre solde ont été mis à jour.', [
                'reference' => $reference,
            ]), 'bet', $ticketId);
    }

    public function depositCredited(User $player, string $paymentReference, int $amountMinor, string $currency): void
    {
        $this->send($player, NotificationType::DepositCredited, __('Dépôt crédité'),
            __('Votre dépôt de :amount a été crédité sur votre solde.', ['amount' => self::money($amountMinor, $currency)]),
            'payment', $paymentReference);
    }

    public function withdrawalPaid(User $player, string $paymentReference, int $amountMinor, string $currency): void
    {
        $this->send($player, NotificationType::WithdrawalPaid, __('Retrait versé'),
            __('Votre retrait de :amount a été versé.', ['amount' => self::money($amountMinor, $currency)]),
            'payment', $paymentReference);
    }

    public function withdrawalFailed(User $player, string $paymentReference, int $amountMinor, string $currency): void
    {
        $this->send($player, NotificationType::WithdrawalFailed, __('Retrait non versé'),
            __('Votre retrait de :amount n\'a pas pu être versé : le montant a été rendu à votre solde.', [
                'amount' => self::money($amountMinor, $currency),
            ]), 'payment', $paymentReference);
    }

    public function kycApproved(User $player): void
    {
        $this->send($player, NotificationType::KycApproved, __('Identité vérifiée'),
            __('Votre identité est vérifiée : dépôts et retraits sont ouverts.'), 'kyc', null);
    }

    public function kycRejected(User $player, string $reason): void
    {
        $this->send($player, NotificationType::KycRejected, __('Vérification d\'identité refusée'),
            __('Votre dossier n\'a pas été accepté : :reason. Vous pouvez envoyer un nouveau dossier.', ['reason' => $reason]),
            'kyc', null);
    }

    public function complaintReplied(User $player, string $number, string $complaintId): void
    {
        $this->send($player, NotificationType::ComplaintReplied, __('Réponse à votre réclamation'),
            __('Le service client a répondu à votre réclamation :number.', ['number' => $number]),
            'complaint', $complaintId);
    }

    /**
     * Canaux du joueur, un réglage par type, avec la disponibilité de chaque canal.
     *
     * @return list<array{type: string, in_app: bool, email: bool, sms: bool, email_available: bool, sms_available: bool}>
     */
    public function preferences(User $player): array
    {
        $saved = NotificationPreference::where('user_id', $player->id)->get()->keyBy(fn (NotificationPreference $p) => $p->type->value);

        return array_map(function (NotificationType $type) use ($player, $saved) {
            $row = $saved->get($type->value);

            return [
                'type' => $type->value,
                'in_app' => true,
                'email' => $row?->email ?? $type->defaultEmail(),
                'sms' => $row?->sms ?? $type->defaultSms(),
                'email_available' => $this->emailAvailable($player),
                'sms_available' => $this->smsAvailable($player, $type),
            ];
        }, NotificationType::cases());
    }

    /**
     * @param  list<array{type: string, email?: bool, sms?: bool}>  $changes
     *
     * @throws ApiException notification_channel_unavailable
     */
    public function updatePreferences(User $player, array $changes): void
    {
        foreach ($changes as $change) {
            if (($change['sms'] ?? false) === true && ! NotificationType::from($change['type'])->smsAllowed()) {
                throw new ApiException('notification_channel_unavailable', __('Le SMS n\'est pas proposé pour cette notification.'), 422, [
                    'type' => $change['type'],
                ]);
            }
        }

        DB::transaction(function () use ($player, $changes) {
            foreach ($changes as $change) {
                $type = NotificationType::from($change['type']);
                $current = NotificationPreference::where('user_id', $player->id)->where('type', $type)->first();
                NotificationPreference::updateOrCreate(['user_id' => $player->id, 'type' => $type], [
                    'email' => $change['email'] ?? $current?->email ?? $type->defaultEmail(),
                    'sms' => $change['sms'] ?? $current?->sms ?? $type->defaultSms(),
                ]);
            }
        });
    }

    /** Adresse confirmée (V2-C02) et envoi d'e-mails actif. */
    public function emailAvailable(User $player): bool
    {
        return (bool) config('notifications.email_enabled') && $player->email !== null && $player->email_verified_at !== null;
    }

    /** SMS branché (V2-C01), proposé pour ce type, et numéro vérifié. */
    public function smsAvailable(User $player, NotificationType $type): bool
    {
        // phone_verified_at arrive avec V2-C01 (#150) : tant que la colonne n'existe pas, aucun numéro n'est vérifié.
        return (bool) config('notifications.sms_enabled') && $type->smsAllowed()
            && ($player->getAttributes()['phone_verified_at'] ?? null) !== null;
    }

    /** Montant lisible, sans l'extension intl : « 2 050,00 HTG ». */
    public static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', ' ').' '.$currency;
    }

    private function send(User $player, NotificationType $type, string $title, string $body, ?string $linkType, ?string $linkId): void
    {
        try {
            // Transaction imbriquée = point de sauvegarde : une erreur ici n'interrompt pas la transaction appelante
            // (sous PostgreSQL, une requête en échec bloquerait toute la suite du règlement ou du paiement).
            $notification = DB::transaction(fn () => PlayerNotification::create([
                'user_id' => $player->id,
                'type' => $type,
                'title' => $title,
                'body' => mb_substr($body, 0, 500),
                'link_type' => $linkType,
                'link_id' => $linkId,
            ]));

            if ($this->wants($player, $type, 'email') && $this->emailAvailable($player)) {
                // En file, après la validation de la transaction appelante : rien ne part si elle est annulée.
                $player->notify(new PlayerNotificationMail($notification->id));
            }
        } catch (Throwable $e) {
            Log::error('notifications.send_failed', ['user_id' => $player->id, 'type' => $type->value, 'error' => $e->getMessage()]);
        }
    }

    private function wants(User $player, NotificationType $type, string $channel): bool
    {
        $row = NotificationPreference::where('user_id', $player->id)->where('type', $type)->first();

        return $channel === 'email' ? ($row?->email ?? $type->defaultEmail()) : ($row?->sms ?? $type->defaultSms());
    }
}
