<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Support\PhoneNumber;
use App\Modules\PointOfSale\Enums\StaffStatus;
use App\Modules\PointOfSale\Http\Resources\AdminPosAccountResource;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosAccountService;
use App\Support\Http\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Comptes des points de vente, côté Super Admin (V2-H05-2, spec § 1.2) : consultation (pos.view), création d'un Admin
 * PDV ou d'un caissier, transfert et statut d'un caissier (pos.manage, motif). Seuls les comptes PDV passent ici : tout
 * autre compte répond 404.
 */
class AdminPosAccountController extends Controller
{
    private const TYPES = [AccountType::PosAdmin->value, AccountType::Cashier->value];

    public function __construct(private readonly PosAccountService $accounts) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(self::TYPES)],
            'outlet_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $accounts = User::query()
            ->whereIn('account_type', isset($filters['type']) ? [$filters['type']] : self::TYPES)
            ->when($filters['outlet_id'] ?? null, fn (Builder $q, $id) => $q->where(fn (Builder $w) => $w
                ->whereIn('id', PosStaff::select('user_id')->where('outlet_id', $id))
                ->orWhereIn('id', PosOutlet::select('admin_user_id')->whereKey($id))))
            ->when($filters['q'] ?? null, fn (Builder $q, $v) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower(addcslashes($v, '%_\\')).'%']))
            ->orderBy('name')
            ->paginate(Pagination::perPage($request))
            ->withQueryString();

        $this->attachOutlets($accounts->getCollection());

        return AdminPosAccountResource::collection($accounts);
    }

    public function show(User $account): AdminPosAccountResource
    {
        return $this->resource($this->posAccount($account));
    }

    public function store(Request $request): JsonResponse
    {
        // Normalisés avant la validation : l'unicité se vérifie sur la valeur enregistrée (sinon « A@x.com » passerait
        // la règle unique et la base le refuserait).
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => PhoneNumber::normalize($request->input('phone'))]);
        }
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $data = $request->validate([
            'type' => ['required', Rule::in(self::TYPES)],
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^[0-9]{8}$/', 'unique:users,phone'],
            // Obligatoire (J1) : le lien pour choisir le mot de passe part par email.
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'outlet_id' => [
                Rule::requiredIf($request->input('type') === AccountType::Cashier->value),
                Rule::prohibitedIf($request->input('type') === AccountType::PosAdmin->value),
                'nullable', 'integer', Rule::exists('pos_outlets', 'id'),
            ],
        ], [
            'phone.regex' => __('Le numéro de téléphone doit comporter 8 chiffres (numéro haïtien local, sans l\'indicatif 509).'),
            'outlet_id.prohibited' => __('Un Admin PDV est rattaché à ses PDV par sa nomination, pas à la création.'),
        ]);

        $outlet = isset($data['outlet_id']) ? PosOutlet::findOrFail($data['outlet_id']) : null;
        $user = $this->accounts->create($request->user(), AccountType::from($data['type']), $data['name'], $data['phone'], $data['email'], $outlet);

        return $this->resource($user)->additional(['meta' => ['setup_link_sent' => true]])->response()->setStatusCode(201);
    }

    public function transfer(Request $request, User $account): AdminPosAccountResource
    {
        $data = $request->validate([
            'outlet_id' => ['required', 'integer', Rule::exists('pos_outlets', 'id')],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->accounts->transfer($request->user(), $this->posAccount($account), PosOutlet::findOrFail($data['outlet_id']), $data['reason']);

        return $this->resource($account->refresh());
    }

    public function status(Request $request, User $account): AdminPosAccountResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(StaffStatus::class)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->accounts->setStatus($request->user(), $this->posAccount($account), StaffStatus::from($data['status']), $data['reason']);

        return $this->resource($account->refresh());
    }

    /** Un compte qui n'est pas un compte PDV n'existe pas pour ces routes. */
    private function posAccount(User $account): User
    {
        abort_unless(in_array($account->account_type->value, self::TYPES, true), 404);

        return $account;
    }

    private function resource(User $user): AdminPosAccountResource
    {
        $this->attachOutlets(collect([$user]));

        return new AdminPosAccountResource($user);
    }

    /** @param Collection<int, User> $users */
    private function attachOutlets(Collection $users): void
    {
        $ids = $users->pluck('id');
        $staff = PosStaff::with('outlet')->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $outlets = PosOutlet::whereIn('admin_user_id', $ids)->orderBy('code')->get()->groupBy('admin_user_id');

        $users->each(function (User $user) use ($staff, $outlets) {
            $user->setRelation('posStaff', $staff->get($user->id));
            $user->setRelation('posOutlets', $outlets->get($user->id, collect()));
        });
    }
}
