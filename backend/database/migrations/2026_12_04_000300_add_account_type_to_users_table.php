<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Nature du compte (G6, V2-H03, D-22) : joueur par défaut, agent (V2-G01), comptes des points de vente (pos_admin,
| cashier, pos_house). Les comptes existants deviennent « player », valeur par défaut : sur PostgreSQL 16, l'ajout
| d'une colonne avec une valeur par défaut constante ne réécrit pas la table.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('account_type', 10)->default('player');
            $table->index('account_type');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE users ADD CONSTRAINT users_account_type_check CHECK (account_type IN ('player', 'agent', 'pos_admin', 'cashier', 'pos_house'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_account_type_check');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['account_type']);
            $table->dropColumn('account_type');
        });
    }
};
