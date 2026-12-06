<?php

namespace App\Modules\Notifications\Http\Resources;

use App\Modules\Notifications\Models\PlayerNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PlayerNotification */
class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'type' => $this->type->value,
            'title' => $this->title,
            'body' => $this->body,
            'link' => $this->link_type === null ? null : ['type' => $this->link_type, 'id' => $this->link_id],
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
