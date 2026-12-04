<?php

namespace App\Modules\PointOfSale\Services;

use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterBlock;
use App\Support\Http\ApiException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Lecture des blocages d'une caisse (V2-H07, spec § 6) et vérification « non bloquée » de la règle d'autorisation
 * (§ 5.1, conditions 2 et 5), appelée par V2-H10 dans la transaction de chaque opération (§ 6.4).
 *
 * Verrou : la vérification verrouille la ligne de la caisse, comme la pose d'un blocage (PosBlockService). Une
 * opération et un blocage simultanés passent donc l'un après l'autre : validée avant, l'opération reste valide ;
 * encore en cours, elle voit le blocage et elle est refusée. Ordre des verrous dans tout le module : PDV, puis caisse.
 */
class PosBlocks
{
    /**
     * @throws ApiException register_blocked | operation_blocked
     * @throws LogicException appel hors transaction
     */
    public function assertOperationAllowed(PosRegister $register, PosOperation $operation): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La vérification des blocages se fait dans la transaction de l\'opération (§ 6.4).');
        }

        PosRegister::whereKey($register->id)->lockForUpdate()->firstOrFail();

        if (! $operation->isFinancial()) {
            return; // La consultation n'est jamais bloquée (L3).
        }

        $blocks = PosRegisterBlock::active()->where('register_id', $register->id)
            ->where(fn ($q) => $q->whereNull('operation')->orWhere('operation', $operation->value))
            ->pluck('operation');

        if ($blocks->contains(null)) {
            throw new ApiException('register_blocked', __('Cette caisse est bloquée par le Super Admin.'), 409);
        }

        if ($blocks->isNotEmpty()) {
            throw new ApiException('operation_blocked', __('Cette opération est bloquée sur cette caisse par le Super Admin.'), 409);
        }
    }

    /** @return Collection<int, PosRegisterBlock> */
    public function active(PosRegister $register): Collection
    {
        return PosRegisterBlock::active()->where('register_id', $register->id)->orderBy('id')->get();
    }

    /**
     * Résumé pour l'affichage (« mes caisses ») : le frontend grise les boutons, le backend revérifie toujours.
     *
     * @param  iterable<PosRegisterBlock>  $activeBlocks
     * @return array{register: bool, operations: list<string>}
     */
    public static function summary(iterable $activeBlocks): array
    {
        $register = false;
        $operations = [];

        foreach ($activeBlocks as $block) {
            if ($block->operation === null) {
                $register = true;
            } else {
                $operations[] = $block->operation->value;
            }
        }

        sort($operations);

        return ['register' => $register, 'operations' => $operations];
    }
}
