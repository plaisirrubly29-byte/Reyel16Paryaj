<?php

namespace App\Modules\PointOfSale\Models;

use App\Modules\PointOfSale\Enums\PrintProfile;
use App\Modules\PointOfSale\Enums\RegisterStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Caisse d'un point de vente (spec § 4) : un seul PDV, un profil d'impression choisi par l'Admin PDV.
 *
 * @property int $id
 * @property int $outlet_id
 * @property string $code
 * @property string $name
 * @property RegisterStatus $status
 * @property PrintProfile $print_profile
 */
class PosRegister extends Model
{
    protected $fillable = ['outlet_id', 'code', 'name', 'status', 'print_profile'];

    protected $attributes = [
        'status' => 'inactive',
        'print_profile' => 'desktop_80',
    ];

    protected function casts(): array
    {
        return [
            'status' => RegisterStatus::class,
            'print_profile' => PrintProfile::class,
        ];
    }

    /** @return BelongsTo<PosOutlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    /** @return HasMany<PosRegisterAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(PosRegisterAssignment::class, 'register_id');
    }

    /** Blocages posés par le Super Admin, levés compris (V2-H07). @return HasMany<PosRegisterBlock, $this> */
    public function blocks(): HasMany
    {
        return $this->hasMany(PosRegisterBlock::class, 'register_id');
    }

    /**
     * Demandes de validation de retrait faites à cette caisse (V2-H12, spec § 2.4). L'adresse
     * …/registers/{register}/withdrawal-approvals/{approval} n'est pas liée par elle : le client peut changer de caisse
     * (PosWithdrawalApprovalController::show contrôle PDV, caisse et lecture du code).
     *
     * @return HasMany<PosWithdrawalApproval, $this>
     */
    public function approvals(): HasMany
    {
        return $this->hasMany(PosWithdrawalApproval::class, 'register_id');
    }
}
