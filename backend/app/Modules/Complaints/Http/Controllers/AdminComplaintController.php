<?php

namespace App\Modules\Complaints\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Complaints\Enums\ComplaintCategory;
use App\Modules\Complaints\Enums\ComplaintLinkType;
use App\Modules\Complaints\Enums\ComplaintMessageVisibility;
use App\Modules\Complaints\Enums\ComplaintStatus;
use App\Modules\Complaints\Http\Resources\AdminComplaintDetailResource;
use App\Modules\Complaints\Http\Resources\AdminComplaintResource;
use App\Modules\Complaints\Models\Complaint;
use App\Modules\Complaints\Models\ComplaintAttachment;
use App\Modules\Complaints\Services\ComplaintService;
use App\Support\Http\ApiException;
use App\Support\Http\Pagination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Réclamations, côté équipe (V2-G04) : file, fiche, réponse ou note interne, statut, attribution, pièces jointes.
 * Lecture : complaints.view (Finance en lecture seule) ; traitement : complaints.manage.
 */
class AdminComplaintController extends Controller
{
    use ValidatesAttachments;

    public function __construct(private readonly ComplaintService $complaints) {}

    /**
     * Sans filtre de statut : réclamations ouvertes, plus anciennes d'abord. Statut resolved ou closed : plus récentes
     * d'abord.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(ComplaintStatus::class)],
            'category' => ['nullable', Rule::enum(ComplaintCategory::class)],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'assigned_to' => ['nullable', 'string', 'regex:/^(me|none|[1-9]\d{0,17})$/'],
            'older_than_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'q' => ['nullable', 'string', 'max:40'],
        ]);

        $status = isset($data['status']) ? ComplaintStatus::from($data['status']) : null;
        $query = Complaint::query()
            ->with(['user', 'assignee'])
            ->when($status, fn (Builder $q, ComplaintStatus $s) => $q->where('status', $s))
            ->when($status === null, fn (Builder $q) => $q->whereIn('status', [ComplaintStatus::New, ComplaintStatus::InProgress, ComplaintStatus::Investigation]))
            ->when($data['category'] ?? null, fn (Builder $q, string $c) => $q->where('category', $c))
            ->when($data['user_id'] ?? null, fn (Builder $q, int $id) => $q->where('user_id', $id))
            ->when($data['assigned_to'] ?? null, fn (Builder $q, string $a) => match ($a) {
                'me' => $q->where('assigned_to', $request->user()->id),
                'none' => $q->whereNull('assigned_to'),
                default => $q->where('assigned_to', (int) $a),
            })
            ->when($data['older_than_hours'] ?? null, fn (Builder $q, int $hours) => $q
                ->where('awaiting_staff_since', '<=', now()->subHours($hours)))
            ->when(trim((string) ($data['q'] ?? '')), fn (Builder $q, string $search) => $this->search($q, $search));

        $status !== null && ! $status->isOpen()
            ? $query->orderByDesc('id')
            : $query->orderBy('created_at')->orderBy('id');

        return AdminComplaintResource::collection($query->paginate(Pagination::perPage($request))->withQueryString());
    }

    public function show(Complaint $complaint): AdminComplaintDetailResource
    {
        return $this->detail($complaint);
    }

    public function storeMessage(Request $request, Complaint $complaint): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:5000'],
            'visibility' => ['required', Rule::enum(ComplaintMessageVisibility::class)],
            ...$this->attachmentRules(),
        ]);

        $updated = $this->complaints->addStaffMessage($request->user(), $complaint, $data['body'],
            ComplaintMessageVisibility::from($data['visibility']), $this->uploads($request));

        return $this->detail($updated)->response()->setStatusCode(201);
    }

    public function updateStatus(Request $request, Complaint $complaint): AdminComplaintDetailResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(ComplaintStatus::class)->except([ComplaintStatus::New])],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        return $this->detail($this->complaints->changeStatus($request->user(), $complaint,
            ComplaintStatus::from($data['status']), $data['reason']));
    }

    /** @throws ApiException complaint_assignee_invalid */
    public function updateAssignee(Request $request, Complaint $complaint): AdminComplaintDetailResource
    {
        $data = $request->validate(['assignee_id' => ['present', 'nullable', 'string', 'max:20']]);

        $assignee = null;
        if ($data['assignee_id'] !== null) {
            $assignee = preg_match('/^[1-9]\d{0,17}$/', $data['assignee_id']) === 1 ? User::find((int) $data['assignee_id']) : null;
            if ($assignee === null) {
                throw new ApiException('complaint_assignee_invalid', __('Cet administrateur ne peut pas traiter les réclamations.'), 422);
            }
        }

        return $this->detail($this->complaints->assign($request->user(), $complaint, $assignee));
    }

    /** Pièce déchiffrée (y compris celles des notes internes) ; chaque ouverture est auditée. */
    public function attachment(Request $request, Complaint $complaint, string $attachment): Response
    {
        $file = ComplaintAttachment::where('complaint_id', $complaint->id)->findOrFail($attachment);

        return response($this->complaints->readAttachmentAsStaff($request->user(), $file), 200,
            $this->attachmentHeaders($file->mime_type, $file->filename));
    }

    /**
     * Numéro de réclamation (REC-…, même partiel) ou référence exacte du ticket lié.
     *
     * @param  Builder<Complaint>  $query
     */
    private function search(Builder $query, string $search): void
    {
        $search = Str::upper($search);
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        $query->where(fn (Builder $q) => $q
            ->where('number', 'like', $like)
            ->orWhere(fn (Builder $q) => $q->where('link_type', ComplaintLinkType::Bet)->where('link_label', $search)));
    }

    private function detail(Complaint $complaint): AdminComplaintDetailResource
    {
        return new AdminComplaintDetailResource($complaint->fresh(AdminComplaintDetailResource::RELATIONS));
    }
}
