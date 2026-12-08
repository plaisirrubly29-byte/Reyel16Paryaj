<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\PointOfSale\Models\PosSettingVersion;
use App\Support\Http\ApiException;
use App\Support\Money;
use App\Support\TransactionLock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paramètres des points de vente fixés par le Super Admin (V2-H08, spec § 2.4 et § 5.2), versionnés.
 *
 * Même principe que les paramètres de la plateforme (PlatformSettings) : modifier = créer une version complète, avec
 * motif, auditée (pos.settings_updated). Différences voulues :
 * - une valeur peut être « non fixée » (null) : chaque tâche applique alors le comportement prudent de la spec ;
 * - les valeurs sont lues ici, à chaque usage, jamais copiées dans config() (pas de valeur périmée dans un worker).
 *
 * Une nouvelle valeur ne vaut que pour les opérations et sessions suivantes : une opération enregistre ce qu'elle a
 * utilisé (règle des tâches V2-H09 à V2-H18).
 */
class PosSettings
{
    /** Le module ne fonctionne qu'en HTG (spec § 2.3). */
    public const CURRENCY = 'HTG';

    /**
     * Paramètres : clé => définition. L'ordre est celui de l'écran. default null = non fixé.
     *
     * @var array<string, array{label: string, type: 'money'|'integer', nullable: bool, default: int|null, min: int, max: int, unset?: string}>
     */
    public const DEFINITIONS = [
        'bearer_max_stake_minor' => ['label' => 'Mise maximale d\'un ticket sans compte', 'type' => 'money', 'nullable' => true, 'default' => null,
            'min' => 0, 'max' => 10_000_000_000, 'unset' => 'Aucun ticket sans compte ne peut être vendu.'],
        'bearer_id_threshold_minor' => ['label' => 'Gain au porteur au-delà duquel une pièce d\'identité est exigée', 'type' => 'money', 'nullable' => true, 'default' => null,
            'min' => 0, 'max' => 10_000_000_000, 'unset' => 'Pièce d\'identité exigée pour tout paiement de gain au porteur.'],
        'withdrawal_approval_threshold_minor' => ['label' => 'Retrait au-delà duquel l\'Admin PDV doit valider', 'type' => 'money', 'nullable' => true, 'default' => null,
            'min' => 0, 'max' => 10_000_000_000, 'unset' => 'Tout retrait au guichet doit être validé par l\'Admin PDV.'],
        'close_tolerance_minor' => ['label' => 'Tolérance d\'écart à la fermeture de session', 'type' => 'money', 'nullable' => false, 'default' => 0,
            'min' => 0, 'max' => 10_000_000_000],
        'claim_period_days' => ['label' => 'Délai pour réclamer un gain (jours)', 'type' => 'integer', 'nullable' => true, 'default' => null,
            'min' => 1, 'max' => 3650, 'unset' => 'Les tickets gagnants n\'expirent pas.'],
        'withdrawal_code_ttl_hours' => ['label' => 'Durée de validité d\'un code de retrait (heures)', 'type' => 'integer', 'nullable' => false, 'default' => 24,
            'min' => 1, 'max' => 168],
        'cancel_level1_minutes' => ['label' => 'Délai d\'annulation par le caissier (minutes)', 'type' => 'integer', 'nullable' => false, 'default' => 10,
            'min' => 1, 'max' => 60],
        'cancel_alert_threshold' => ['label' => 'Annulations par caissier et par jour avant alerte', 'type' => 'integer', 'nullable' => false, 'default' => 5,
            'min' => 1, 'max' => 1000],
        // Spec § 14.3 (POS et ordinateurs partagés), décidé le 08/12 : 15 minutes par défaut, de 5 à 60.
        'idle_logout_minutes' => ['label' => 'Déconnexion d\'un compte de caisse après inactivité (minutes)', 'type' => 'integer', 'nullable' => false, 'default' => 15,
            'min' => 5, 'max' => 60],
    ];

    public function current(): ?PosSettingVersion
    {
        return PosSettingVersion::query()->with('author:id,name')->orderByDesc('version')->first();
    }

    /**
     * Valeurs en vigueur : la dernière version par-dessus les valeurs par défaut (une clé ajoutée plus tard prend
     * sa valeur par défaut).
     *
     * @return array<string, int|null>
     */
    public function values(): array
    {
        $stored = PosSettingVersion::query()->orderByDesc('version')->value('values');

        return array_merge(self::defaults(), $this->cast(array_intersect_key(is_array($stored) ? $stored : [], self::DEFINITIONS)));
    }

    /** Valeur en vigueur d'un paramètre ; null = non fixé. */
    public function value(string $key): ?int
    {
        if (! array_key_exists($key, self::DEFINITIONS)) {
            throw new \InvalidArgumentException("Paramètre de point de vente inconnu : {$key}.");
        }

        return $this->values()[$key];
    }

    /** Montant en vigueur (paramètre de type money) ; null = non fixé. */
    public function money(string $key): ?Money
    {
        if ((self::DEFINITIONS[$key]['type'] ?? null) !== 'money') {
            throw new \InvalidArgumentException("Le paramètre {$key} n'est pas un montant.");
        }

        $minor = $this->value($key);

        return $minor === null ? null : Money::ofMinor($minor, self::CURRENCY);
    }

    /** @return list<array<string, mixed>> paramètres en vigueur, avec leur valeur par défaut */
    public function items(): array
    {
        $values = $this->values();

        return array_map(fn (string $key, array $definition) => [
            'key' => $key,
            'label' => $definition['label'],
            'type' => $definition['type'],
            'nullable' => $definition['nullable'],
            'unset_behaviour' => $definition['unset'] ?? null,
            'currency' => $definition['type'] === 'money' ? self::CURRENCY : null,
            'min' => $definition['min'],
            'max' => $definition['max'],
            'value' => $values[$key],
            'default' => $definition['default'],
        ], array_keys(self::DEFINITIONS), self::DEFINITIONS);
    }

    /**
     * Règles de la requête : values.<clé>, toutes facultatives. Entiers stricts (un texte « 100 » est refusé) ;
     * null accepté seulement pour un paramètre qui peut rester non fixé.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        $rules = ['values' => ['required', 'array']];
        foreach (self::DEFINITIONS as $key => $definition) {
            $rules["values.{$key}"] = ['sometimes', $definition['nullable'] ? 'nullable' : 'required', 'integer:strict', "min:{$definition['min']}", "max:{$definition['max']}"];
        }

        return $rules;
    }

    /** @return array<string, int|null> */
    public static function defaults(): array
    {
        return array_map(fn (array $definition) => $definition['default'], self::DEFINITIONS);
    }

    /**
     * Crée la version suivante. $baseVersion : version affichée au Super Admin (0 si aucune) ; une version enregistrée
     * entre-temps est refusée (409) plutôt qu'écrasée.
     *
     * @param  array<string, int|null>  $values  clés de DEFINITIONS (les autres sont refusées)
     *
     * @throws ApiException settings_changed, no_change
     * @throws ValidationException paramètre inconnu
     */
    public function update(User $actor, array $values, string $reason, int $baseVersion): PosSettingVersion
    {
        $unknown = array_diff(array_keys($values), array_keys(self::DEFINITIONS));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['values' => __('Paramètre inconnu : :keys.', ['keys' => implode(', ', $unknown)])]);
        }

        try {
            return DB::transaction(function () use ($actor, $values, $reason, $baseVersion) {
                // Pas de FOR UPDATE : table en ajout seul, le compte de l'application n'y a pas le droit UPDATE en
                // Production. Verrou applicatif à la place, comme PlatformSettings.
                TransactionLock::acquire('pos_setting_versions');
                $latest = PosSettingVersion::query()->orderByDesc('version')->first();
                $currentVersion = $latest?->version ?? 0;

                if ($currentVersion !== $baseVersion) {
                    throw new ApiException('settings_changed', __('Les paramètres ont été modifiés entre-temps : rechargez la page.'), 409, [
                        'version' => $currentVersion,
                    ]);
                }

                $before = array_merge(self::defaults(), $this->cast(array_intersect_key($latest->values ?? [], self::DEFINITIONS)));
                $after = array_merge($before, $this->cast($values));

                $changes = [];
                foreach ($after as $key => $value) {
                    if ($value !== $before[$key]) {
                        $changes[$key] = ['from' => $before[$key], 'to' => $value];
                    }
                }

                if ($changes === []) {
                    throw new ApiException('no_change', __('Aucune valeur n\'a changé.'), 422);
                }

                $version = PosSettingVersion::create([
                    'version' => $currentVersion + 1,
                    'values' => $after,
                    'changes' => $changes,
                    'reason' => $reason,
                    'created_by' => $actor->id,
                ]);

                app(AuditLogger::class)->record(AuditAction::PosSettingsUpdated, $version,
                    before: array_map(fn (array $change) => $change['from'], $changes),
                    after: array_map(fn (array $change) => $change['to'], $changes),
                    reason: $reason,
                    actor: $actor,
                    metadata: ['version' => $version->version],
                );

                return $version;
            });
        } catch (QueryException $e) {
            // Première version créée en même temps par deux Super Admins (pas de ligne à verrouiller) : index unique.
            if (PosSettingVersion::query()->where('version', $baseVersion + 1)->exists()) {
                throw new ApiException('settings_changed', __('Les paramètres ont été modifiés entre-temps : rechargez la page.'), 409, [
                    'version' => $baseVersion + 1,
                ]);
            }

            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int|null>
     */
    private function cast(array $values): array
    {
        return array_map(fn ($value) => $value === null ? null : (int) $value, $values);
    }
}
