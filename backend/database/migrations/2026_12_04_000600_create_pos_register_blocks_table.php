<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H07, D-22, spec § 6, choix L1) : blocages d'une caisse par le Super Admin. Une ligne par
| blocage : operation vide = caisse entière (opérations financières seulement, L3), sinon une opération. La levée
| remplit lifted_* une seule fois ; une ligne n'est jamais supprimée et un blocage levé ne change plus (historique
| complet, § 6.3). Un seul blocage actif par caisse et par opération (L4).
|
| La fonction de garde ne s'appelle pas *_append_only : la levée est une mise à jour, et scripts/db/restrict-app-role.sql
| retirerait UPDATE au rôle de l'application. DELETE et TRUNCATE restent interdits par le déclencheur.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_register_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->string('operation', 12)->nullable(); // null = caisse entière ; sinon App\Modules\PointOfSale\Enums\PosOperation
            $table->string('reason', 500);
            $table->foreignId('blocked_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('blocked_at')->useCurrent();
            $table->foreignId('lifted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('lifted_at')->nullable();
            $table->string('lift_reason', 500)->nullable();

            $table->index(['register_id', 'lifted_at']);
        });

        DB::statement("CREATE UNIQUE INDEX pos_register_blocks_one_active
            ON pos_register_blocks (register_id, COALESCE(operation, '')) WHERE lifted_at IS NULL");

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pos_register_blocks ADD CONSTRAINT pos_register_blocks_operation_valid
                    CHECK (operation IS NULL OR operation IN ('deposit', 'withdrawal', 'bet', 'payout', 'cancel'));
                ALTER TABLE pos_register_blocks ADD CONSTRAINT pos_register_blocks_lift_complete
                    CHECK ((lifted_at IS NULL AND lifted_by IS NULL AND lift_reason IS NULL)
                        OR (lifted_at IS NOT NULL AND lifted_by IS NOT NULL AND lift_reason IS NOT NULL));

                CREATE OR REPLACE FUNCTION pos_register_blocks_guard() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'UPDATE' AND OLD.lifted_at IS NULL AND NEW.lifted_at IS NOT NULL
                        AND NEW.register_id = OLD.register_id
                        AND NEW.operation IS NOT DISTINCT FROM OLD.operation
                        AND NEW.reason = OLD.reason
                        AND NEW.blocked_by = OLD.blocked_by
                        AND NEW.blocked_at = OLD.blocked_at THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'pos_register_blocks : un blocage se lève une seule fois et ne se supprime jamais';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_register_blocks_guard_update_delete
                    BEFORE UPDATE OR DELETE ON pos_register_blocks
                    FOR EACH ROW EXECUTE FUNCTION pos_register_blocks_guard();

                CREATE TRIGGER pos_register_blocks_guard_truncate
                    BEFORE TRUNCATE ON pos_register_blocks
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_register_blocks_guard();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_register_blocks_guard_truncate ON pos_register_blocks;
                DROP TRIGGER IF EXISTS pos_register_blocks_guard_update_delete ON pos_register_blocks;
                DROP FUNCTION IF EXISTS pos_register_blocks_guard();
            SQL);
        }

        Schema::dropIfExists('pos_register_blocks');
    }
};
