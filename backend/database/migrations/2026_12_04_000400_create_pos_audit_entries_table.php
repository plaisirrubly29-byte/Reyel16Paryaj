<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H04, D-22, choix I1) : rattachement des entrées de l'Audit Log central à un point de vente.
| Le journal reste unique (audit_logs, spec § 10) ; cette table dit seulement à quel PDV et à quelle caisse se rapporte
| une entrée, pour que l'Admin PDV ne lise que ses PDV, sans filtrer le JSON des métadonnées. En ajout seul, comme
| audit_logs : la fonction *_append_only est reconnue par scripts/db/restrict-app-role.sql (SELECT et INSERT seulement).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_audit_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_log_id')->unique()->constrained('audit_logs')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->foreignId('register_id')->nullable()->constrained('pos_registers')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable(); // copie de audit_logs.actor_id, pour le filtre « caissier »
            $table->string('action', 100);                       // copie de audit_logs.action, pour le filtre « type »
            $table->string('reference', 64)->nullable();        // référence de transaction (opérations, à partir de V2-H11)
            $table->boolean('visible_to_outlet_admin');          // false : réservé au Super Admin (spec § 10.3)
            $table->timestamp('created_at')->useCurrent();

            $table->index(['outlet_id', 'created_at']);
            $table->index(['outlet_id', 'register_id']);
            $table->index(['outlet_id', 'actor_id']);
            $table->index(['outlet_id', 'reference']);
        });

        // OR REPLACE : migrate:fresh supprime les tables (et donc les déclencheurs) mais pas les fonctions.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION pos_audit_entries_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'pos_audit_entries est en ajout seul (append-only)';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_audit_entries_no_update_delete
                    BEFORE UPDATE OR DELETE ON pos_audit_entries
                    FOR EACH ROW EXECUTE FUNCTION pos_audit_entries_append_only();

                CREATE TRIGGER pos_audit_entries_no_truncate
                    BEFORE TRUNCATE ON pos_audit_entries
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_audit_entries_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_audit_entries_no_truncate ON pos_audit_entries;
                DROP TRIGGER IF EXISTS pos_audit_entries_no_update_delete ON pos_audit_entries;
                DROP FUNCTION IF EXISTS pos_audit_entries_append_only();
            SQL);
        }

        Schema::dropIfExists('pos_audit_entries');
    }
};
