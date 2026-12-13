<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Notifications\Enums\NotificationType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Canaux choisis par le joueur pour un type de notification. Sans ligne : valeurs par défaut de NotificationType.
 *
 * @property int $user_id
 * @property NotificationType $type
 * @property bool $email
 * @property bool $sms
 */
#[Fillable(['user_id', 'type', 'email', 'sms'])]
class NotificationPreference extends Model
{
    protected function casts(): array
    {
        return ['type' => NotificationType::class, 'email' => 'boolean', 'sms' => 'boolean'];
    }
}
