<?php

namespace App\Modules\Complaints\Http\Resources;

use App\Models\User;
use App\Modules\Complaints\Enums\ComplaintActorType;
use App\Modules\Complaints\Models\Complaint;
use App\Modules\Complaints\Models\ComplaintAttachment;
use App\Modules\Complaints\Models\ComplaintEvent;
use App\Modules\Complaints\Models\ComplaintMessage;
use Illuminate\Http\Request;

/**
 * Fiche complète pour l'équipe (schéma AdminComplaintDetail) : notes internes, tout l'historique, identité des
 * administrateurs et motifs internes.
 *
 * @mixin Complaint
 */
class AdminComplaintDetailResource extends AdminComplaintResource
{
    /** Relations à charger avant de rendre la ressource. */
    public const RELATIONS = ['user', 'assignee', 'openingAttachments', 'messages.attachments', 'messages.author', 'events.actor'];

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'description' => $this->description,
            'attachments' => $this->openingAttachments->map(fn (ComplaintAttachment $a) => ComplaintDetailResource::attachment($a))->values(),
            'messages' => $this->messages->map(fn (ComplaintMessage $m) => [
                'id' => (string) $m->id,
                'visibility' => $m->visibility->value,
                'author' => $this->person($m->author_type, $m->author),
                'body' => $m->body,
                'attachments' => $m->attachments->map(fn (ComplaintAttachment $a) => ComplaintDetailResource::attachment($a))->values(),
                'created_at' => $m->created_at->toIso8601String(),
            ])->values(),
            'history' => $this->events->map(fn (ComplaintEvent $e) => [
                'id' => (string) $e->id,
                'type' => $e->type->value,
                'from_status' => $e->from_status?->value,
                'to_status' => $e->to_status?->value,
                'reason' => $e->reason,
                'actor' => $this->person($e->actor_type, $e->actor),
                'created_at' => $e->created_at->toIso8601String(),
            ])->values(),
        ];
    }

    /** @return array{type: string, id: string|null, name: string} */
    private function person(ComplaintActorType $type, ?User $user): array
    {
        return [
            'type' => $type->value,
            'id' => $user === null ? null : (string) $user->id,
            'name' => match (true) {
                $type === ComplaintActorType::System => ComplaintDetailResource::SYSTEM_NAME,
                $user !== null => (string) $user->name,
                default => ComplaintDetailResource::STAFF_NAME,
            },
        ];
    }
}
