<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H12, spec § 2.4 et § 2.5, décidé le 10/12) : validation d'un retrait au guichet par l'Admin du
| PDV, au-delà du seuil fixé par le Super Admin. Une ligne par demande : en attente, puis validée ou refusée une seule
| fois (décision, auteur, motif). Une ligne n'est jamais supprimée et une décision ne change plus. Une seule demande en
| attente par code. Le montant est figé à la demande : c'est lui que l'Admin a vu.
|
| Rattachée au PDV, pas à une personne : un nouvel Admin du PDV reçoit les demandes en attente (spec § 1, remplacement).
| La fonction de garde ne s'appelle pas *_append_only : la décision est une mise à jour (même règle que les blocages).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_withdrawal_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('withdrawal_code_id')->constrained('pos_withdrawal_codes')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 10)->default('pending'); // pending, approved, refused
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['outlet_id', 'status']);
            $table->index('withdrawal_code_id');
        });

        DB::statement("CREATE UNIQUE INDEX pos_withdrawal_approvals_one_pending
            ON pos_withdrawal_approvals (withdrawal_code_id) WHERE status = 'pending'");

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pos_withdrawal_approvals ADD CONSTRAINT pos_withdrawal_approvals_status_valid
                    CHECK (status IN ('pending', 'approved', 'refused'));
                ALTER TABLE pos_withdrawal_approvals ADD CONSTRAINT pos_withdrawal_approvals_amount_positive
                    CHECK (amount_minor > 0);
                ALTER TABLE pos_withdrawal_approvals ADD CONSTRAINT pos_withdrawal_approvals_currency_iso
                    CHECK (currency ~ '^[A-Z]{3}$');
                ALTER TABLE pos_withdrawal_approvals ADD CONSTRAINT pos_withdrawal_approvals_decision_complete
                    CHECK ((status = 'pending' AND decided_by IS NULL AND decided_at IS NULL AND decision_reason IS NULL)
                        OR (status <> 'pending' AND decided_by IS NOT NULL AND decided_at IS NOT NULL AND decision_reason IS NOT NULL));
                -- Personne ne décide de sa propre demande (contrôlé aussi par le service).
                ALTER TABLE pos_withdrawal_approvals ADD CONSTRAINT pos_withdrawal_approvals_not_own
                    CHECK (decided_by IS NULL OR decided_by <> requested_by);

                CREATE OR REPLACE FUNCTION pos_withdrawal_approvals_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' AND OLD.status = 'pending' AND NEW.status <> 'pending'
                        AND NEW.withdrawal_code_id = OLD.withdrawal_code_id
                        AND NEW.outlet_id = OLD.outlet_id
                        AND NEW.register_id = OLD.register_id
                        AND NEW.requested_by = OLD.requested_by
                        AND NEW.amount_minor = OLD.amount_minor
                        AND NEW.currency = OLD.currency
                        AND NEW.created_at = OLD.created_at THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'pos_withdrawal_approvals : une demande se décide une seule fois et ne se supprime jamais';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_withdrawal_approvals_guard_update_delete
                    BEFORE UPDATE OR DELETE ON pos_withdrawal_approvals
                    FOR EACH ROW EXECUTE FUNCTION pos_withdrawal_approvals_guard();

                CREATE TRIGGER pos_withdrawal_approvals_guard_truncate
                    BEFORE TRUNCATE ON pos_withdrawal_approvals
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_withdrawal_approvals_guard();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_withdrawal_approvals_guard_truncate ON pos_withdrawal_approvals;
                DROP TRIGGER IF EXISTS pos_withdrawal_approvals_guard_update_delete ON pos_withdrawal_approvals;
                DROP FUNCTION IF EXISTS pos_withdrawal_approvals_guard();
            SQL);
        }

        Schema::dropIfExists('pos_withdrawal_approvals');
    }
};
