<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Http\Resources\NotificationResource;
use App\Modules\Notifications\Models\PlayerNotification;
use App\Modules\Notifications\Services\PlayerNotifier;
use App\Support\Http\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** Messagerie du joueur connecté et choix de ses canaux (V2-E04). Seulement ses propres notifications. */
class NotificationController extends Controller
{
    public function __construct(private readonly PlayerNotifier $notifier) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        // Paramètre d'URL : « true » et « false » acceptés (la règle boolean de Laravel refuse ces deux textes).
        $data = $request->validate(['unread' => ['nullable', 'in:true,false,1,0']]);
        $userId = $request->user()->id;

        $notifications = PlayerNotification::where('user_id', $userId)
            ->when(filter_var($data['unread'] ?? false, FILTER_VALIDATE_BOOL), fn ($q) => $q->whereNull('read_at'))
            ->orderByDesc('id')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();

        return NotificationResource::collection($notifications)->additional([
            'meta' => ['unread_count' => $this->unread($userId)],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['count' => $this->unread($request->user()->id)]]);
    }

    public function read(Request $request, string $notification): NotificationResource
    {
        $found = PlayerNotification::where('user_id', $request->user()->id)->findOrFail($notification);
        if ($found->read_at === null) {
            $found->update(['read_at' => now()]);
        }

        return new NotificationResource($found);
    }

    public function readAll(Request $request): JsonResponse
    {
        $marked = PlayerNotification::where('user_id', $request->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $marked]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->notifier->preferences($request->user())]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preferences' => ['required', 'array', 'min:1', 'max:'.count(NotificationType::cases())],
            'preferences.*.type' => ['required', 'distinct', Rule::enum(NotificationType::class)],
            'preferences.*.email' => ['sometimes', 'boolean'],
            'preferences.*.sms' => ['sometimes', 'boolean'],
        ]);

        $changes = array_map(fn (array $p) => array_filter([
            'type' => $p['type'],
            'email' => isset($p['email']) ? (bool) $p['email'] : null,
            'sms' => isset($p['sms']) ? (bool) $p['sms'] : null,
        ], fn ($v) => $v !== null), $data['preferences']);

        $this->notifier->updatePreferences($request->user(), array_values($changes));

        return response()->json(['data' => $this->notifier->preferences($request->user())]);
    }

    private function unread(int $userId): int
    {
        return PlayerNotification::where('user_id', $userId)->whereNull('read_at')->count();
    }
}
