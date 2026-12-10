<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H08, D-22) : paramètres des points de vente fixés par le Super Admin (spec § 2.4 et § 5.2),
| versionnés comme setting_versions. Chaque modification crée une version complète, en ajout seul, avec son auteur et
| son motif. Une valeur null = « non fixé » : le module applique alors le comportement prudent de la spec.
| La fonction *_append_only est reconnue par scripts/db/restrict-app-role.sql (SELECT et INSERT seulement en Production).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_setting_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('version')->unique(); // deux modifications simultanées ne prennent pas le même numéro
            $table->json('values'); // instantané complet des paramètres, null = non fixé
            $table->json('changes'); // { clé: { from, to } } par rapport à la version précédente
            $table->string('reason', 500);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        // OR REPLACE : migrate:fresh supprime les tables (et donc les déclencheurs) mais pas les fonctions.
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION pos_setting_versions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'pos_setting_versions est en ajout seul (append-only)';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER pos_setting_versions_no_update_delete
                    BEFORE UPDATE OR DELETE ON pos_setting_versions
                    FOR EACH ROW EXECUTE FUNCTION pos_setting_versions_append_only();

                CREATE TRIGGER pos_setting_versions_no_truncate
                    BEFORE TRUNCATE ON pos_setting_versions
                    FOR EACH STATEMENT EXECUTE FUNCTION pos_setting_versions_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS pos_setting_versions_no_truncate ON pos_setting_versions;
                DROP TRIGGER IF EXISTS pos_setting_versions_no_update_delete ON pos_setting_versions;
                DROP FUNCTION IF EXISTS pos_setting_versions_append_only();
            SQL);
        }

        Schema::dropIfExists('pos_setting_versions');
    }
};
