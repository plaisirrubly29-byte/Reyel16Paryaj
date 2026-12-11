<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H10, D-22, spec § 5.1, § 9 et § 13, choix N1 à N4) : journal des opérations au guichet, une
| ligne par opération réussie, écrite seulement par PosOperationGate. Référence unique imprimée sur les reçus ; clé
| d'idempotence unique par caissier (une double soumission ne compte qu'une fois). En ajout seul : une annulation
| ajoutera une opération de compensation (§ 5.2), jamais une modification. Les refus sont dans l'Audit Log
| (pos.operation_refused). Fonction *_append_only, reconnue par scripts/db/restrict-app-role.sql.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_counter_operations', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 24)->unique();          // POS-AAAAMMJJ-XXXXXXXXXX
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->foreignId('session_id')->constrained('pos_cash_sessions')->restrictOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->restrictOnDelete();
            $table->string('acting_as', 10);                    // cashier : caissier, ou Admin PDV attribué à la caisse
            $table->string('type', 12);                         // App\Modules\PointOfSale\Enums\PosOperation (hors view)
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('idempotency_key', 64);
            $table->char('request_fingerprint', 64);            // sha256 de la requête : même clé, autre requête = refus
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['cashier_id', 'idempotency_key']);
            $table->index(['outlet_id', 'created_at']);
            $table->index(['register_id', 'created_at']);
            $table->index('session_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pos_counter_operations ADD CONSTRAINT pos_counter_operations_type_valid
                    CHECK (type IN ('deposit', 'withdrawal', 'bet', 'payout', 'cancel'));
                ALTER TABLE pos_counter_operations ADD CONSTRAINT pos_counter_operations_amount_positive CHECK (amount_minor > 0);
                ALTER TABLE pos_counter_operations ADD CONSTRAINT pos_counter_operations_currency_iso CHECK (currency ~ '^[A-Z]{3}$');

                CREATE OR REPLACE FUNCTION pos_counter_operations_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'pos_counter_operations est en ajout seul (append-only)';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_counter_operations_no_update_delete
                    BEFORE UPDATE OR DELETE ON pos_counter_operations
                    FOR EACH ROW EXECUTE FUNCTION pos_counter_operations_append_only();

                CREATE TRIGGER pos_counter_operations_no_truncate
                    BEFORE TRUNCATE ON pos_counter_operations
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_counter_operations_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_counter_operations_no_truncate ON pos_counter_operations;
                DROP TRIGGER IF EXISTS pos_counter_operations_no_update_delete ON pos_counter_operations;
                DROP FUNCTION IF EXISTS pos_counter_operations_append_only();
            SQL);
        }

        Schema::dropIfExists('pos_counter_operations');
    }
};
