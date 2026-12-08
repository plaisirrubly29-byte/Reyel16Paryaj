<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H02, D-22) — points de vente, caisses, caissiers et attribution des caissiers aux caisses.
| Un PDV a un seul Admin PDV (une seule colonne) ; un Admin PDV peut en gérer plusieurs. Un caissier appartient à un
| seul PDV (user_id unique). Les transferts de caissier sont tracés dans l'Audit Log, déjà en ajout seul.
| Les tables d'argent (tiroir, tickets, retraits) arrivent avec leurs propres tâches.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_outlets', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();             // « PDV-0001 »
            $table->string('name', 100);
            $table->string('address', 255)->nullable();
            $table->string('status', 10)->default('inactive'); // inactive, active, suspended, closed (créé inactif, PV-3)
            $table->char('currency', 3)->default('HTG');       // HTG uniquement (PV-7)
            $table->foreignId('admin_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('house_user_id')->nullable()->unique()->constrained('users')->restrictOnDelete(); // compte technique (V2-H05)
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('admin_user_id');
        });

        Schema::create('pos_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->string('code', 20);                             // « C1 », unique dans son PDV
            $table->string('name', 100);
            $table->string('status', 10)->default('inactive');      // inactive, active
            $table->string('print_profile', 12)->default('desktop_80'); // desktop_80, h10_58, a4
            $table->timestamps();

            $table->unique(['outlet_id', 'code']);
        });

        Schema::create('pos_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete(); // un caissier, un seul PDV
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->string('status', 10)->default('active');        // active, disabled
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('outlet_id');
        });

        Schema::create('pos_register_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('register_id')->constrained('pos_registers')->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['register_id', 'user_id']);
            $table->index('user_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                ALTER TABLE pos_outlets ADD CONSTRAINT pos_outlets_currency_htg CHECK (currency = 'HTG');
                ALTER TABLE pos_outlets ADD CONSTRAINT pos_outlets_status_valid
                    CHECK (status IN ('inactive', 'active', 'suspended', 'closed'));
                ALTER TABLE pos_registers ADD CONSTRAINT pos_registers_status_valid CHECK (status IN ('inactive', 'active'));
                ALTER TABLE pos_registers ADD CONSTRAINT pos_registers_print_profile_valid
                    CHECK (print_profile IN ('desktop_80', 'h10_58', 'a4'));
                ALTER TABLE pos_staff ADD CONSTRAINT pos_staff_status_valid CHECK (status IN ('active', 'disabled'));
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_register_assignments');
        Schema::dropIfExists('pos_staff');
        Schema::dropIfExists('pos_registers');
        Schema::dropIfExists('pos_outlets');
    }
};
