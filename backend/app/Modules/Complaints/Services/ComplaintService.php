<?php

namespace App\Modules\Complaints\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Betting\Models\BetTicket;
use App\Modules\Complaints\Enums\ComplaintActorType;
use App\Modules\Complaints\Enums\ComplaintCategory;
use App\Modules\Complaints\Enums\ComplaintEventType;
use App\Modules\Complaints\Enums\ComplaintLinkType;
use App\Modules\Complaints\Enums\ComplaintMessageVisibility;
use App\Modules\Complaints\Enums\ComplaintStatus;
use App\Modules\Complaints\Events\StaffRepliedToComplaint;
use App\Modules\Complaints\Models\Complaint;
use App\Modules\Complaints\Models\ComplaintAttachment;
use App\Modules\Complaints\Models\ComplaintEvent;
use App\Modules\Complaints\Models\ComplaintMessage;
use App\Modules\Wallet\Enums\LedgerEntryType;
use App\Modules\Wallet\Models\LedgerEntry;
use App\Support\Http\ApiException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Réclamations (V2-G04). Joueur : ouverture numérotée, messages, réouverture. Équipe : réponse ou note interne,
 * changement de statut avec motif, attribution, lecture auditée des pièces. Système : fermeture automatique.
 * Seul chemin qui change le statut d'une réclamation.
 *
 * - Numéro REC-AAAA-NNNNNN : séquence par année, tenue dans complaint_counters sous verrou (aucun doublon quand
 *   deux joueurs ouvrent une réclamation au même moment).
 * - Lien facultatif vers un ticket ou une écriture du portefeuille **du joueur** ; sinon complaint_link_invalid, sans
 *   révéler si l'objet existe. Sa référence lisible est figée à l'ouverture.
 * - Pièces jointes chiffrées par l'application (Crypt, clé APP_KEY) avant écriture sur le disque privé
 *   « complaints » ; la base garde le chemin, le nom nettoyé, le type, la taille et l'empreinte SHA-256 d'origine.
 * - Historique (complaint_events) en ajout seul ; le joueur n'y voit ni l'attribution ni les notes internes.
 * - Chaque action de l'équipe est aussi au journal d'audit (complaint.*), avec son auteur.
 */
class ComplaintService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Libellé lisible d'une écriture du portefeuille, pour le lien d'une réclamation. */
    private const LEDGER_LABELS = [
        'simulated_credit' => 'Crédit',
        'deposit' => 'Dépôt',
        'withdrawal' => 'Retrait',
        'stake' => 'Mise',
        'payout' => 'Gain',
        'refund' => 'Remboursement',
        'reversal' => 'Correction',
    ];

    /**
     * @param  array{category: string, subject: string, description: string, bet_id?: string|null, ledger_entry_id?: string|null}  $data
     * @param  list<UploadedFile>  $files
     *
     * @throws ApiException not_a_player, complaint_link_invalid
     */
    public function open(User $player, array $data, array $files): Complaint
    {
        $this->assertPlayer($player);
        [$linkType, $linkId, $linkLabel] = $this->resolveLink($player, $data['bet_id'] ?? null, $data['ledger_entry_id'] ?? null);

        return $this->withFiles(function (array &$written) use ($player, $data, $files, $linkType, $linkId, $linkLabel) {
            $now = now();
            $complaint = Complaint::create([
                'number' => $this->nextNumber($now->year),
                'user_id' => $player->id,
                'category' => ComplaintCategory::from($data['category']),
                'subject' => trim($data['subject']),
                'description' => trim($data['description']),
                'status' => ComplaintStatus::New,
                'link_type' => $linkType,
                'link_id' => $linkId,
                'link_label' => $linkLabel,
                'awaiting_staff_since' => $now,
                'last_activity_at' => $now,
            ]);

            $this->storeAttachments($complaint, null, $files, $written);
            $this->recordEvent($complaint, ComplaintEventType::Created, ComplaintActorType::Player, $player,
                to: ComplaintStatus::New);

            return $complaint;
        });
    }

    /**
     * Message du joueur, avec ou sans pièces. Une réclamation resolved reste resolved (la rouvrir : reopen()).
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws ApiException complaint_closed
     */
    public function addPlayerMessage(User $player, Complaint $complaint, string $body, array $files): Complaint
    {
        return $this->withFiles(function (array &$written) use ($player, $complaint, $body, $files) {
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ComplaintStatus::Closed) {
                throw new ApiException('complaint_closed', __('Cette réclamation est fermée : rouvrez-la pour écrire.'), 409);
            }

            $message = ComplaintMessage::create([
                'complaint_id' => $locked->id,
                'author_type' => ComplaintActorType::Player,
                'author_id' => $player->id,
                'visibility' => ComplaintMessageVisibility::Player,
                'body' => trim($body),
            ]);
            $this->storeAttachments($locked, $message, $files, $written);

            $locked->update([
                'awaiting_staff_since' => $locked->awaiting_staff_since ?? now(),
                'last_activity_at' => now(),
            ]);

            return $locked;
        });
    }

    /**
     * Réouverture par le joueur, avec motif : resolved ou closed → in_progress, dans le délai de réouverture.
     *
     * @throws ApiException complaint_not_reopenable, complaint_reopen_expired
     */
    public function reopen(User $player, Complaint $complaint, string $reason): Complaint
    {
        return DB::transaction(function () use ($player, $complaint, $reason) {
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            if ($locked->status->isOpen()) {
                throw new ApiException('complaint_not_reopenable', __('Seule une réclamation résolue ou fermée peut être rouverte.'), 409, [
                    'status' => $locked->status->value,
                ]);
            }
            if ($locked->reopenWindowExpired()) {
                throw new ApiException('complaint_reopen_expired', __('Le délai de réouverture est passé : ouvrez une nouvelle réclamation.'), 422, [
                    'reopen_window_days' => (int) config('complaints.reopen_window_days'),
                ]);
            }

            $from = $locked->status;
            $now = now();
            $locked->update([
                'status' => ComplaintStatus::InProgress,
                'resolved_at' => null,
                'closed_at' => null,
                'awaiting_staff_since' => $now,
                'last_activity_at' => $now,
            ]);
            $this->recordEvent($locked, ComplaintEventType::Reopened, ComplaintActorType::Player, $player,
                from: $from, to: ComplaintStatus::InProgress, reason: trim($reason));

            return $locked;
        });
    }

    /** Contenu déchiffré d'une pièce jointe. Le contrôle d'accès est fait par l'appelant. */
    public function readAttachment(ComplaintAttachment $attachment): string
    {
        return Crypt::decryptString((string) $this->disk()->get($attachment->path));
    }

    /** Pièce déchiffrée pour un administrateur complaints.view ; chaque ouverture est auditée. */
    public function readAttachmentAsStaff(User $actor, ComplaintAttachment $attachment): string
    {
        if (! $actor->hasPermission('complaints.view')) {
            throw new AuthorizationException;
        }

        $contents = $this->readAttachment($attachment);
        $this->audit->record(AuditAction::ComplaintAttachmentViewed, $attachment->complaint, actor: $actor, metadata: [
            'attachment_id' => (string) $attachment->id,
            'user_id' => (string) $attachment->complaint->user_id,
        ]);

        return $contents;
    }

    /**
     * Réponse visible du joueur (visibility player) ou note interne (internal). Une première réponse fait passer une
     * réclamation new en in_progress ; une réponse visible clôt l'attente du joueur (awaiting_staff_since).
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws ApiException complaint_closed
     */
    public function addStaffMessage(User $actor, Complaint $complaint, string $body, ComplaintMessageVisibility $visibility, array $files): Complaint
    {
        $this->assertStaff($actor, 'complaints.manage');

        $result = $this->withFiles(function (array &$written) use ($actor, $complaint, $body, $visibility, $files) {
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === ComplaintStatus::Closed) {
                throw new ApiException('complaint_closed', __('Cette réclamation est fermée : rouvrez-la pour écrire.'), 409);
            }

            $message = ComplaintMessage::create([
                'complaint_id' => $locked->id,
                'author_type' => ComplaintActorType::Staff,
                'author_id' => $actor->id,
                'visibility' => $visibility,
                'body' => trim($body),
            ]);
            $this->storeAttachments($locked, $message, $files, $written);

            $reply = $visibility === ComplaintMessageVisibility::Player;
            $this->recordEvent($locked, $reply ? ComplaintEventType::Replied : ComplaintEventType::NoteAdded,
                ComplaintActorType::Staff, $actor, metadata: ['message_id' => (string) $message->id]);

            $changes = ['last_activity_at' => now()];
            if ($reply) {
                $changes['awaiting_staff_since'] = null;
                if ($locked->status === ComplaintStatus::New) {
                    $changes['status'] = ComplaintStatus::InProgress;
                    $this->recordEvent($locked, ComplaintEventType::StatusChanged, ComplaintActorType::Staff, $actor,
                        from: ComplaintStatus::New, to: ComplaintStatus::InProgress);
                }
            }
            $locked->update($changes);

            $this->audit->record($reply ? AuditAction::ComplaintReplied : AuditAction::ComplaintNoteAdded, $locked, actor: $actor,
                after: ['message_id' => (string) $message->id, 'attachments' => count($files), 'status' => $locked->status->value],
                metadata: ['number' => $locked->number, 'user_id' => (string) $locked->user_id]);

            return ['complaint' => $locked, 'message' => $message];
        });

        if ($result['message']->visibility === ComplaintMessageVisibility::Player) {
            // Point d'accroche de la notification au joueur (V2-E04, #182) : aucun envoi tant qu'elle n'existe pas.
            StaffRepliedToComplaint::dispatch($result['complaint'], $result['message']);
        }

        return $result['complaint'];
    }

    /**
     * Changement de statut par l'équipe, motif obligatoire. Le motif d'un passage en resolved est montré au joueur.
     *
     * @throws ApiException complaint_invalid_transition
     */
    public function changeStatus(User $actor, Complaint $complaint, ComplaintStatus $target, string $reason): Complaint
    {
        $this->assertStaff($actor, 'complaints.manage');

        return DB::transaction(function () use ($actor, $complaint, $target, $reason) {
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            if (! $from->canTransitionTo($target)) {
                throw new ApiException('complaint_invalid_transition', __('Ce changement de statut n\'est pas autorisé.'), 409, [
                    'from' => $from->value,
                    'to' => $target->value,
                    'allowed' => array_map(fn (ComplaintStatus $s) => $s->value, $from->allowedTargets()),
                ]);
            }

            $reason = trim($reason);
            $now = now();
            // Résolue ou fermée : le joueur n'attend plus de réponse (s'il réécrit, l'attente reprend).
            $locked->update(match ($target) {
                ComplaintStatus::Resolved => ['status' => $target, 'resolution' => $reason, 'resolved_at' => $now, 'closed_at' => null,
                    'awaiting_staff_since' => null],
                // La date de résolution est gardée : le délai de réouverture part d'elle.
                ComplaintStatus::Closed => ['status' => $target, 'closed_at' => $now, 'awaiting_staff_since' => null],
                // Réouverture par l'équipe depuis resolved ou closed : remise à zéro des dates de fin.
                default => ['status' => $target, 'resolved_at' => $from->isOpen() ? $locked->resolved_at : null,
                    'closed_at' => $from->isOpen() ? $locked->closed_at : null],
            } + ['last_activity_at' => $now]);

            $this->recordEvent($locked, ComplaintEventType::StatusChanged, ComplaintActorType::Staff, $actor,
                from: $from, to: $target, reason: $reason);
            $this->audit->record(AuditAction::ComplaintStatusChanged, $locked,
                before: ['status' => $from->value], after: ['status' => $target->value],
                reason: $reason, actor: $actor,
                metadata: ['number' => $locked->number, 'user_id' => (string) $locked->user_id]);

            return $locked;
        });
    }

    /**
     * Attribution à un administrateur qui a complaints.manage, ou libération (null).
     *
     * @throws ApiException complaint_assignee_invalid
     */
    public function assign(User $actor, Complaint $complaint, ?User $assignee): Complaint
    {
        $this->assertStaff($actor, 'complaints.manage');
        if ($assignee !== null && (! $assignee->isAdmin() || ! $assignee->hasPermission('complaints.manage'))) {
            throw new ApiException('complaint_assignee_invalid', __('Cet administrateur ne peut pas traiter les réclamations.'), 422);
        }

        return DB::transaction(function () use ($actor, $complaint, $assignee) {
            $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            $before = $locked->assigned_to;
            $locked->update(['assigned_to' => $assignee?->id]);

            $this->recordEvent($locked, ComplaintEventType::Assigned, ComplaintActorType::Staff, $actor,
                metadata: ['from' => $before === null ? null : (string) $before, 'to' => $assignee === null ? null : (string) $assignee->id]);
            $this->audit->record(AuditAction::ComplaintAssigned, $locked, actor: $actor,
                before: ['assigned_to' => $before === null ? null : (string) $before],
                after: ['assigned_to' => $assignee === null ? null : (string) $assignee->id],
                metadata: ['number' => $locked->number]);

            return $locked;
        });
    }

    /**
     * Réclamations resolved depuis complaints.auto_close_days sans réouverture : passées en closed par le système.
     *
     * @return int nombre de réclamations fermées
     */
    public function closeStaleResolved(): int
    {
        $days = (int) config('complaints.auto_close_days');
        $reason = __('Fermeture automatique : aucune réouverture :days jours après la résolution.', ['days' => $days]);
        $closed = 0;

        // Par identifiant (eachById) : les lignes fermées sortent du filtre sans décaler les pages suivantes.
        Complaint::where('status', ComplaintStatus::Resolved)
            ->where('resolved_at', '<=', now()->subDays($days))
            ->eachById(function (Complaint $complaint) use ($reason, &$closed) {
                DB::transaction(function () use ($complaint, $reason, &$closed) {
                    // Relue sous verrou : le joueur a pu la rouvrir entre-temps.
                    $locked = Complaint::whereKey($complaint->id)->lockForUpdate()->first();
                    if ($locked === null || $locked->status !== ComplaintStatus::Resolved) {
                        return;
                    }

                    $locked->update(['status' => ComplaintStatus::Closed, 'closed_at' => now()]);
                    $this->recordEvent($locked, ComplaintEventType::StatusChanged, ComplaintActorType::System, null,
                        from: ComplaintStatus::Resolved, to: ComplaintStatus::Closed, reason: $reason);
                    $this->audit->record(AuditAction::ComplaintStatusChanged, $locked,
                        before: ['status' => ComplaintStatus::Resolved->value], after: ['status' => ComplaintStatus::Closed->value],
                        reason: $reason, actor: null, metadata: ['number' => $locked->number, 'automatic' => true]);
                    $closed++;
                });
            });

        return $closed;
    }

    private function assertStaff(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new AuthorizationException;
        }
    }

    /** @throws ApiException not_a_player */
    private function assertPlayer(User $user): void
    {
        if ($user->isAdmin()) {
            throw new ApiException('not_a_player', __('Les réclamations sont ouvertes par les comptes joueurs.'), 422);
        }
    }

    /**
     * @return array{0: ComplaintLinkType|null, 1: int|null, 2: string|null}
     *
     * @throws ApiException complaint_link_invalid
     */
    private function resolveLink(User $player, ?string $betId, ?string $ledgerEntryId): array
    {
        if ($betId === null && $ledgerEntryId === null) {
            return [null, null, null];
        }

        $id = $this->numericId($betId ?? $ledgerEntryId);

        if ($betId !== null) {
            $ticket = $id === null ? null : BetTicket::whereKey($id)->where('user_id', $player->id)->first();
            if ($ticket !== null) {
                return [ComplaintLinkType::Bet, $ticket->id, $ticket->reference];
            }
        } else {
            $entry = $id === null ? null : LedgerEntry::whereKey($id)
                ->whereHas('wallet', fn ($q) => $q->where('user_id', $player->id))
                ->first();
            if ($entry !== null) {
                return [ComplaintLinkType::LedgerEntry, $entry->id, $this->ledgerLabel($entry)];
            }
        }

        // Même réponse pour un objet inconnu ou celui d'un autre joueur : rien n'est révélé.
        throw new ApiException('complaint_link_invalid', __('Ce ticket ou cette transaction ne fait pas partie de votre compte.'), 422);
    }

    private function numericId(string $value): ?int
    {
        return preg_match('/^[1-9]\d{0,17}$/', $value) === 1 ? (int) $value : null;
    }

    private function ledgerLabel(LedgerEntry $entry): string
    {
        $type = $entry->type instanceof LedgerEntryType ? $entry->type->value : (string) $entry->type;

        return (self::LEDGER_LABELS[$type] ?? 'Écriture').' du '.$entry->created_at->format('d/m/Y');
    }

    /** Numéro suivant de l'année, sous verrou de la ligne du compteur (appelé dans une transaction). */
    private function nextNumber(int $year): string
    {
        DB::table('complaint_counters')->insertOrIgnore(['year' => $year, 'last_number' => 0]);
        $last = (int) DB::table('complaint_counters')->where('year', $year)->lockForUpdate()->value('last_number');
        DB::table('complaint_counters')->where('year', $year)->update(['last_number' => $last + 1]);

        return sprintf('REC-%04d-%06d', $year, $last + 1);
    }

    /**
     * @param  list<UploadedFile>  $files
     * @param  list<string>  $written
     */
    private function storeAttachments(Complaint $complaint, ?ComplaintMessage $message, array $files, array &$written): void
    {
        foreach ($files as $upload) {
            $contents = (string) file_get_contents($upload->getRealPath());
            $path = "{$complaint->user_id}/{$complaint->id}/".Str::uuid();
            $this->disk()->put($path, Crypt::encryptString($contents));
            $written[] = $path;

            ComplaintAttachment::create([
                'complaint_id' => $complaint->id,
                'complaint_message_id' => $message?->id,
                'path' => $path,
                'filename' => $this->cleanFilename($upload->getClientOriginalName()),
                'mime_type' => (string) $upload->getMimeType(),
                'size_bytes' => strlen($contents),
                'sha256' => hash('sha256', $contents),
            ]);
        }
    }

    /** Nom affiché seulement : sans chemin, sans caractères de contrôle ni guillemets, 150 caractères au plus. */
    private function cleanFilename(string $name): string
    {
        $name = (string) preg_replace('/[^\pL\pN._ -]+/u', '_', basename(str_replace('\\', '/', $name)));
        $name = trim($name, ' ._');

        return Str::limit($name === '' ? 'piece-jointe' : $name, 150, '');
    }

    private function recordEvent(
        Complaint $complaint,
        ComplaintEventType $type,
        ComplaintActorType $actorType,
        ?User $actor,
        ?ComplaintStatus $from = null,
        ?ComplaintStatus $to = null,
        ?string $reason = null,
        ?array $metadata = null,
    ): ComplaintEvent {
        return ComplaintEvent::create([
            'complaint_id' => $complaint->id,
            'type' => $type,
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'actor_type' => $actorType,
            'actor_id' => $actor?->id,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Transaction qui écrit des fichiers chiffrés : si elle est annulée, aucun fichier ne reste sans réclamation.
     *
     * @template T
     *
     * @param  callable(list<string>&): T  $callback
     * @return T
     */
    private function withFiles(callable $callback): mixed
    {
        $written = [];

        try {
            return DB::transaction(function () use ($callback, &$written) {
                return $callback($written);
            });
        } catch (Throwable $e) {
            foreach ($written as $path) {
                $this->disk()->delete($path);
            }

            throw $e;
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('complaints.disk'));
    }
}
