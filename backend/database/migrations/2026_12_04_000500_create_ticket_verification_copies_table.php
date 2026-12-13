<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module Admin : copies de vérification d'un ticket, imprimées par le Super Admin (tickets.print_copy). Une ligne par
| impression : numéro de copie propre au ticket, format, motif, auteur. Document non encaissable : rien ici ne sert à
| payer un gain. En ajout seul ; la fonction *_append_only est reconnue par scripts/db/restrict-app-role.sql.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_verification_copies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bet_ticket_id')->constrained('bet_tickets')->restrictOnDelete();
            $table->unsignedInteger('copy_number'); // 1, 2, 3… pour ce ticket
            $table->string('format', 8); // a4, 80mm, 58mm
            $table->string('reason', 500);
            $table->foreignId('printed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['bet_ticket_id', 'copy_number']);
        });

        // OR REPLACE : migrate:fresh supprime les tables (et donc les déclencheurs) mais pas les fonctions.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE ticket_verification_copies
                    ADD CONSTRAINT ticket_verification_copies_format_check CHECK (format IN ('a4', '80mm', '58mm'));

                CREATE OR REPLACE FUNCTION ticket_verification_copies_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'ticket_verification_copies est en ajout seul (append-only)';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER ticket_verification_copies_no_update_delete
                    BEFORE UPDATE OR DELETE ON ticket_verification_copies
                    FOR EACH ROW EXECUTE FUNCTION ticket_verification_copies_append_only();

                CREATE TRIGGER ticket_verification_copies_no_truncate
                    BEFORE TRUNCATE ON ticket_verification_copies
                    FOR EACH STATEMENT EXECUTE FUNCTION ticket_verification_copies_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS ticket_verification_copies_no_truncate ON ticket_verification_copies;
                DROP TRIGGER IF EXISTS ticket_verification_copies_no_update_delete ON ticket_verification_copies;
                DROP FUNCTION IF EXISTS ticket_verification_copies_append_only();
            SQL);
        }

        Schema::dropIfExists('ticket_verification_copies');
    }
};
