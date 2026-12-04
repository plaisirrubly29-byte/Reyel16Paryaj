<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Resources\PosSettingVersionResource;
use App\Modules\PointOfSale\Models\PosSettingVersion;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Support\Http\Pagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Paramètres des points de vente (V2-H08) : consultation (pos.view), modification (pos.manage, Super Admin seulement,
 * depuis V2-H05), avec motif. La consultation par l'Admin PDV et le caissier arrive avec leurs espaces (V2-H06).
 */
class PosSettingsController extends Controller
{
    public function show(PosSettings $settings): JsonResponse
    {
        return response()->json(['data' => $this->present($settings)]);
    }

    public function versions(Request $request): AnonymousResourceCollection
    {
        $versions = PosSettingVersion::query()
            ->with('author:id,name')
            ->orderByDesc('version')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();

        return PosSettingVersionResource::collection($versions);
    }

    public function update(Request $request, PosSettings $settings): JsonResponse
    {
        $data = $request->validate([
            ...PosSettings::rules(),
            'base_version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        // Clés envoyées telles quelles : une clé inconnue (pdv_id, role…) est refusée par le service, jamais ignorée.
        $settings->update($request->user(), (array) $request->input('values'), $data['reason'], (int) $data['base_version']);

        return response()->json(['data' => $this->present($settings)]);
    }

    /** @return array<string, mixed> */
    private function present(PosSettings $settings): array
    {
        $current = $settings->current();

        return [
            'version' => $current?->version ?? 0,
            'updated_at' => $current?->created_at->toIso8601String(),
            'updated_by' => $current === null ? null : ['id' => (string) $current->created_by, 'name' => $current->author?->name],
            'items' => $settings->items(),
        ];
    }
}
