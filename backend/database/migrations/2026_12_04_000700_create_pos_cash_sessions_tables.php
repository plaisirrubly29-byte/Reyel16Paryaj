<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H09, D-22, spec § 2.2 et § 8, G5, A3, choix M1 à M8).
|
| pos_cash_sessions : session de caisse d'un caissier. Une seule session ouverte par caisse et par caissier (M1, index
| uniques partiels). Fonds d'ouverture déclaré et comparé au comptage de la fermeture précédente (M2) ; comptage à
| l'aveugle à la fermeture, solde théorique, écart et tolérance figés (M3, M4). Fermée, elle ne change plus : la
| fonction de garde n'est pas *_append_only, car la fermeture est une mise à jour (voir pos_register_blocks).
|
| pos_cash_movements : registre des espèces de la caisse, en ajout seul (A3, M7) ; fonction *_append_only, reconnue par
| scripts/db/restrict-app-role.sql. Le solde théorique d'une session est la somme de ses mouvements. Aucune écriture
| dans le ledger des joueurs.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->char('currency', 3);
            $table->string('status', 10);                                   // open, closed
            $table->bigInteger('opening_float_minor');                      // déclaré par le caissier
            $table->bigInteger('previous_counted_minor')->nullable();       // comptage de la fermeture précédente de la caisse
            $table->bigInteger('opening_difference_minor')->nullable();     // fonds déclaré − comptage précédent
            $table->boolean('opening_alert')->default(false);
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->bigInteger('counted_minor')->nullable();
            $table->bigInteger('expected_minor')->nullable();               // solde théorique au moment de la fermeture
            $table->bigInteger('difference_minor')->nullable();             // compté − théorique
            $table->bigInteger('tolerance_minor')->nullable();              // tolérance en vigueur à la fermeture
            $table->boolean('close_alert')->default(false);
            $table->boolean('forced')->default(false);                      // fermée par l'Admin PDV ou le Super Admin (M5)
            $table->string('close_reason', 500)->nullable();

            $table->index(['outlet_id', 'opened_at']);
            $table->index(['register_id', 'closed_at']);
            $table->index(['cashier_id', 'opened_at']);
        });

        DB::statement("CREATE UNIQUE INDEX pos_cash_sessions_one_open_per_register ON pos_cash_sessions (register_id) WHERE status = 'open'");
        DB::statement("CREATE UNIQUE INDEX pos_cash_sessions_one_open_per_cashier ON pos_cash_sessions (cashier_id) WHERE status = 'open'");

        Schema::create('pos_cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_id')->constrained('pos_cash_sessions')->restrictOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->string('type', 16);                     // App\Modules\PointOfSale\Enums\CashMovementType
            $table->bigInteger('amount_minor');             // > 0 entrée dans le tiroir, < 0 sortie
            $table->char('currency', 3);
            $table->string('reference', 64)->nullable();    // opération à l'origine du mouvement (V2-H11 et suivantes)
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index('session_id');
            $table->index(['register_id', 'created_at']);
            $table->index('reference');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pos_cash_sessions ADD CONSTRAINT pos_cash_sessions_status_valid CHECK (status IN ('open', 'closed'));
                ALTER TABLE pos_cash_sessions ADD CONSTRAINT pos_cash_sessions_currency_iso CHECK (currency ~ '^[A-Z]{3}$');
                ALTER TABLE pos_cash_sessions ADD CONSTRAINT pos_cash_sessions_amounts_positive
                    CHECK (opening_float_minor >= 0 AND (counted_minor IS NULL OR counted_minor >= 0));
                ALTER TABLE pos_cash_sessions ADD CONSTRAINT pos_cash_sessions_close_complete
                    CHECK ((status = 'open' AND closed_at IS NULL AND closed_by IS NULL AND counted_minor IS NULL
                            AND expected_minor IS NULL AND difference_minor IS NULL AND tolerance_minor IS NULL)
                        OR (status = 'closed' AND closed_at IS NOT NULL AND closed_by IS NOT NULL AND counted_minor IS NOT NULL
                            AND expected_minor IS NOT NULL AND difference_minor IS NOT NULL AND tolerance_minor IS NOT NULL));

                ALTER TABLE pos_cash_movements ADD CONSTRAINT pos_cash_movements_currency_iso CHECK (currency ~ '^[A-Z]{3}$');
                ALTER TABLE pos_cash_movements ADD CONSTRAINT pos_cash_movements_sign_matches_type CHECK (
                    (type IN ('opening_float', 'deposit', 'bet') AND amount_minor > 0)
                    OR (type IN ('withdrawal', 'bearer_payout', 'cancel_refund') AND amount_minor < 0));

                CREATE OR REPLACE FUNCTION pos_cash_sessions_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' AND OLD.status = 'open' AND NEW.status = 'closed'
                        AND NEW.outlet_id = OLD.outlet_id AND NEW.register_id = OLD.register_id
                        AND NEW.cashier_id = OLD.cashier_id AND NEW.currency = OLD.currency
                        AND NEW.opening_float_minor = OLD.opening_float_minor
                        AND NEW.previous_counted_minor IS NOT DISTINCT FROM OLD.previous_counted_minor
                        AND NEW.opening_difference_minor IS NOT DISTINCT FROM OLD.opening_difference_minor
                        AND NEW.opening_alert = OLD.opening_alert
                        AND NEW.opened_at = OLD.opened_at THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'pos_cash_sessions : une session se ferme une seule fois et ne change plus';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_cash_sessions_guard_update_delete
                    BEFORE UPDATE OR DELETE ON pos_cash_sessions
                    FOR EACH ROW EXECUTE FUNCTION pos_cash_sessions_guard();

                CREATE TRIGGER pos_cash_sessions_guard_truncate
                    BEFORE TRUNCATE ON pos_cash_sessions
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_cash_sessions_guard();

                CREATE OR REPLACE FUNCTION pos_cash_movements_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'pos_cash_movements est en ajout seul (append-only)';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_cash_movements_no_update_delete
                    BEFORE UPDATE OR DELETE ON pos_cash_movements
                    FOR EACH ROW EXECUTE FUNCTION pos_cash_movements_append_only();

                CREATE TRIGGER pos_cash_movements_no_truncate
                    BEFORE TRUNCATE ON pos_cash_movements
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_cash_movements_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_cash_movements_no_truncate ON pos_cash_movements;
                DROP TRIGGER IF EXISTS pos_cash_movements_no_update_delete ON pos_cash_movements;
                DROP FUNCTION IF EXISTS pos_cash_movements_append_only();
                DROP TRIGGER IF EXISTS pos_cash_sessions_guard_truncate ON pos_cash_sessions;
                DROP TRIGGER IF EXISTS pos_cash_sessions_guard_update_delete ON pos_cash_sessions;
                DROP FUNCTION IF EXISTS pos_cash_sessions_guard();
            SQL);
        }

        Schema::dropIfExists('pos_cash_movements');
        Schema::dropIfExists('pos_cash_sessions');
    }
};
