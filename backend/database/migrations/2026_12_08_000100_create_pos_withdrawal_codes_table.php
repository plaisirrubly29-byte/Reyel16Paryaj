<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Module PointOfSale (V2-H12, D-22, spec § 2.5) : code de retrait en point de vente.
| Le retrait lui-même est une transaction du circuit de retrait des joueurs (payment_transactions, A4) : montant, devise,
| joueur et état se lisent sur elle, jamais recopiés ici. Cette table ne garde que ce qui est propre au guichet : le PDV
| choisi, l'empreinte du code (HMAC-SHA256 avec POS_CODE_KEY, G4 : jamais le code en clair), son expiration, puis les
| détails du paiement (caisse, caissier, opération du guichet, 4 derniers caractères de la pièce : jamais le numéro
| complet). Aucune suppression en cascade.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_withdrawal_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_transaction_id')->unique()->constrained('payment_transactions')->restrictOnDelete();
            $table->foreignId('outlet_id')->constrained('pos_outlets')->restrictOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestamp('expires_at');
            // Paiement au guichet (V2-H12, 2e partie b) : tous remplis ensemble, ou aucun.
            $table->foreignId('paid_register_id')->nullable()->constrained('pos_registers')->restrictOnDelete();
            $table->foreignId('paid_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('counter_operation_id')->nullable()->unique()->constrained('pos_counter_operations')->restrictOnDelete();
            $table->string('id_last4', 4)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['outlet_id', 'expires_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE pos_withdrawal_codes
                    ADD CONSTRAINT pos_withdrawal_codes_hash_format CHECK (code_hash ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT pos_withdrawal_codes_last4_format CHECK (id_last4 IS NULL OR id_last4 ~ '^[0-9A-Z]{4}$'),
                    ADD CONSTRAINT pos_withdrawal_codes_paid_together CHECK (
                        (paid_at IS NULL AND paid_register_id IS NULL AND paid_by IS NULL AND counter_operation_id IS NULL AND id_last4 IS NULL)
                        OR (paid_at IS NOT NULL AND paid_register_id IS NOT NULL AND paid_by IS NOT NULL AND counter_operation_id IS NOT NULL AND id_last4 IS NOT NULL)
                    )
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_withdrawal_codes');
    }
};
