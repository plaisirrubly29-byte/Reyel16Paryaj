<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H06, D-22, spec § 5, choix K1) : permissions d'opération d'un caissier sur une caisse, une
| ligne par opération autorisée (individuelles et extensibles, pas de profils figés). Retirer une permission supprime
| sa ligne ; l'historique est dans l'Audit Log (pos.assignment_changed, en ajout seul).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_assignment_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assignment_id')->constrained('pos_register_assignments')->restrictOnDelete();
            $table->string('operation', 12); // App\Modules\PointOfSale\Enums\PosOperation
            $table->foreignId('granted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['assignment_id', 'operation']);
            $table->index('operation');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE pos_assignment_permissions ADD CONSTRAINT pos_assignment_permissions_operation_valid
                CHECK (operation IN ('deposit', 'withdrawal', 'bet', 'payout', 'cancel', 'view'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_assignment_permissions');
    }
};
