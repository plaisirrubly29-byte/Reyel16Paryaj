<?php

namespace App\Modules\Notifications\Mail;

use App\Models\User;
use App\Modules\Notifications\Models\PlayerNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail d'une notification de la messagerie (V2-E04). En file d'attente, après la validation de la transaction qui
 * l'a produite ; relit la notification au moment de l'envoi (rien ne part si elle n'existe plus).
 */
class PlayerNotificationMail extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $notificationId)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return PlayerNotification::whereKey($this->notificationId)->exists() ? ['mail'] : [];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $notification = PlayerNotification::findOrFail($this->notificationId);

        return (new MailMessage)
            ->subject($notification->title)
            ->greeting(__('Bonjour :name,', ['name' => $notifiable->name]))
            ->line($notification->body)
            ->action(__('Voir ma messagerie'), rtrim((string) config('app.frontend_url'), '/').'/messages')
            ->line(__('Vous recevez cet e-mail parce que les notifications par e-mail sont activées dans votre compte.'));
    }
}
