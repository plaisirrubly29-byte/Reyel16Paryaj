<?php

namespace App\Modules\Complaints\Http\Resources;

use App\Modules\Complaints\Models\Complaint;
use Illuminate\Http\Request;

/**
 * Réclamation dans la file de l'équipe (schéma AdminComplaint) : joueur, administrateur attribué, attente du joueur.
 * Relations à charger : user, assignee.
 *
 * @mixin Complaint
 */
class AdminComplaintResource extends ComplaintResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'user' => ['id' => (string) $this->user_id, 'name' => (string) $this->user->name],
            'assignee' => $this->assignee === null ? null : ['id' => (string) $this->assignee->id, 'name' => (string) $this->assignee->name],
            'awaiting_staff' => $this->awaiting_staff_since !== null,
            'waiting_since' => $this->awaiting_staff_since?->toIso8601String(),
        ];
    }
}
